<?php

declare(strict_types=1);

use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Auth\User as AuthenticatableUser;
use Nvl\Support\Ownership\Contracts\OwnershipGate;
use Nvl\Support\Ownership\Contracts\SoftOwnable;
use Nvl\Support\Ownership\Exceptions\OwnershipViolation;
use Nvl\Support\Ownership\SoftOwnership;

it('validates single-owner and multi-owner SoftOwnable records cleanly without DB queries', function (): void {
    $customer = new class extends AuthenticatableUser
    {
        protected $table = 'users';

        protected $guarded = [];
    };
    $customer->id = 10;
    $customer->exists = true;

    $vendor = new class extends AuthenticatableUser
    {
        protected $table = 'users';

        protected $guarded = [];
    };
    $vendor->id = 20;
    $vendor->exists = true;

    $stranger = new class extends AuthenticatableUser
    {
        protected $table = 'users';

        protected $guarded = [];
    };
    $stranger->id = 99;
    $stranger->exists = true;

    $order = new class extends Model implements SoftOwnable
    {
        /** @var list<Model> */
        public array $owners = [];

        public function softOwner(): array
        {
            return $this->owners;
        }
    };
    $order->owners = [$customer, $vendor];

    $scalarOwned = new class extends Model implements SoftOwnable
    {
        public function softOwner(): int
        {
            return 10;
        }
    };

    $unowned = new class extends Model {};

    $ownership = app(SoftOwnership::class);

    expect($ownership->owns($customer, $order))->toBeTrue()
        ->and($ownership->owns($vendor, $order))->toBeTrue()
        ->and($ownership->owns($stranger, $order))->toBeFalse()
        ->and($ownership->owns($customer, $scalarOwned))->toBeTrue()
        ->and($ownership->owns($vendor, $scalarOwned))->toBeFalse()
        ->and($ownership->owns($customer, $unowned))->toBeFalse()
        ->and($ownership->authorize($customer, $order))->toBe($order)
        ->and($ownership->authorize($vendor, $order, 'fulfill'))->toBe($order)
        ->and($ownership->filter($customer, [$order, $scalarOwned, $unowned]))->toBe([$order, $scalarOwned]);

    expect(fn () => $ownership->authorize($stranger, $order))
        ->toThrow(OwnershipViolation::class);

    expect(fn () => $ownership->authorizeMany($customer, [$order, $unowned]))
        ->toThrow(OwnershipViolation::class);
});

it('supports custom per-model soft ownership resolvers for vendor teams and roles', function (): void {
    $vendorStaff = new class extends AuthenticatableUser
    {
        public int $vendor_id = 7;

        public string $role = 'staff';
    };
    $vendorStaff->id = 5;

    $otherVendorStaff = new class extends AuthenticatableUser
    {
        public int $vendor_id = 8;

        public string $role = 'staff';
    };
    $otherVendorStaff->id = 6;

    $admin = new class extends AuthenticatableUser
    {
        public int $vendor_id = 0;

        public string $role = 'admin';
    };
    $admin->id = 1;

    $product = new class extends Model
    {
        public int $vendor_id = 7;
    };

    $ownership = new SoftOwnership;
    $ownership->resolveUsing($product::class, static function (Model $record, Authenticatable $actor, string $ability): bool {
        $role = $actor->role ?? null;
        if ($role === 'admin') {
            return true;
        }

        $actorVendor = $actor->vendor_id ?? null;
        $recordVendor = $record->vendor_id ?? null;

        return $ability === 'view' ? true : ($actorVendor !== null && $actorVendor === $recordVendor);
    });

    expect($ownership->allows($vendorStaff, $product, 'update'))->toBeTrue()
        ->and($ownership->allows($otherVendorStaff, $product, 'update'))->toBeFalse()
        ->and($ownership->allows($otherVendorStaff, $product, 'view'))->toBeTrue()
        ->and($ownership->allows($admin, $product, 'update'))->toBeTrue();
});

it('delegates to registered Laravel Policies and custom OwnershipGate implementations', function (): void {
    $actor = new class extends AuthenticatableUser {};
    $actor->id = 42;

    $record = new class extends Model {};

    $policy = new class
    {
        public function view(Authenticatable $user, Model $model): bool
        {
            return (string) $user->getAuthIdentifier() === '42';
        }

        public function delete(Authenticatable $user, Model $model): bool
        {
            return false;
        }
    };

    app(Gate::class)->policy($record::class, $policy::class);

    $ownership = app(SoftOwnership::class);

    expect($ownership->allows($actor, $record, 'view'))->toBeTrue()
        ->and($ownership->allows($actor, $record, 'delete'))->toBeFalse();

    $customGate = new class implements OwnershipGate
    {
        public function allows(Authenticatable $actor, Model $record, string $ability = 'view'): bool
        {
            return $ability === 'export';
        }
    };

    expect($ownership->authorize($actor, $record, 'export', $customGate))->toBe($record)
        ->and(fn () => $ownership->authorize($actor, $record, 'view', $customGate))
        ->toThrow(OwnershipViolation::class);
});

it('rejects empty string or null scalar owner identifiers', function (): void {
    $emptyActor = new class extends AuthenticatableUser
    {
        public function getAuthIdentifier(): mixed
        {
            return '';
        }
    };

    $nullActor = new class extends AuthenticatableUser
    {
        public function getAuthIdentifier(): mixed
        {
            return null;
        }
    };

    $emptyOwnerRecord = new class extends Model implements SoftOwnable
    {
        public function softOwner(): string
        {
            return '';
        }
    };

    $validOwnerRecord = new class extends Model implements SoftOwnable
    {
        public function softOwner(): string
        {
            return '42';
        }
    };

    $ownership = new SoftOwnership;

    expect($ownership->owns($emptyActor, $emptyOwnerRecord))->toBeFalse()
        ->and($ownership->owns($nullActor, $emptyOwnerRecord))->toBeFalse()
        ->and($ownership->owns($emptyActor, $validOwnerRecord))->toBeFalse()
        ->and($ownership->owns($nullActor, $validOwnerRecord))->toBeFalse();
});

it('prefers exact class resolvers over parent class resolvers regardless of registration order', function (): void {
    $actor = new class extends AuthenticatableUser {};
    $actor->id = 7;

    $parent = new AuthenticatableUser;
    $child = new class extends AuthenticatableUser {};

    $ownership = new SoftOwnership;
    // Register parent resolver BEFORE child resolver.
    $ownership->resolveUsing(AuthenticatableUser::class, static fn (): bool => false);
    $ownership->resolveUsing($child::class, static fn (): bool => true);

    expect($ownership->allows($actor, $parent, 'view'))->toBeFalse()
        ->and($ownership->allows($actor, $child, 'view'))->toBeTrue();
});
