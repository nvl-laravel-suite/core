<?php

declare(strict_types=1);

use Illuminate\Auth\GenericUser;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Schema;
use Nvl\Support\Auth\ActorResolver;
use Nvl\Support\Enums\SystemActor;
use Nvl\Support\Owners\OwnerIdentifier;
use Nvl\Support\Owners\OwnerIdentity;
use Nvl\Support\Providers\DoctorServiceProvider;
use Nvl\Support\Tests\Fixtures\StringMorphChild;
use Nvl\Support\Tests\Fixtures\StringMorphIntOwner;
use Nvl\Support\Tests\Fixtures\StringMorphUuidOwner;

beforeEach(function (): void {
    Schema::dropIfExists('core_string_morph_children');
    Schema::dropIfExists('core_string_morph_int_owners');
    Schema::dropIfExists('core_string_morph_uuid_owners');

    Schema::create('core_string_morph_uuid_owners', static function (Blueprint $table): void {
        $table->uuid('id')->primary();
        $table->string('name');
    });
    Schema::create('core_string_morph_int_owners', static function (Blueprint $table): void {
        $table->id();
        $table->string('name');
    });
    Schema::create('core_string_morph_children', static function (Blueprint $table): void {
        $table->uuid('id')->primary();
        $table->string('owner_type', 255);
        $table->string('owner_id', 255);
        $table->string('label');
    });
});

afterEach(function (): void {
    Schema::dropIfExists('core_string_morph_children');
    Schema::dropIfExists('core_string_morph_int_owners');
    Schema::dropIfExists('core_string_morph_uuid_owners');
});

it('normalizes canonical UUID identifiers to lowercase while preserving non-UUID strings', function (): void {
    $upper = ' 550E8400-E29B-41D4-A716-446655440000 ';

    expect(OwnerIdentifier::normalize($upper))->toBe('550e8400-e29b-41d4-a716-446655440000')
        ->and(OwnerIdentifier::normalize(42))->toBe('42')
        ->and(OwnerIdentifier::normalize('webhook:Shopify-1'))->toBe('webhook:Shopify-1')
        ->and(OwnerIdentifier::normalize(null))->toBeNull()
        ->and(OwnerIdentifier::isUuid('550e8400-e29b-41d4-a716-446655440000'))->toBeTrue()
        ->and(OwnerIdentifier::isUuid('not-a-uuid'))->toBeFalse();

    $owner = StringMorphUuidOwner::query()->create(['id' => '550E8400-E29B-41D4-A716-446655440000', 'name' => 'Upper']);
    expect(OwnerIdentity::fromModel($owner)->id)->toBe('550e8400-e29b-41d4-a716-446655440000');
});

it('supports StringMorphOne, StringMorphMany, and safe StringMorphTo across UUID, int, and external morph rows', function (): void {
    $uuidOwner = StringMorphUuidOwner::query()->create(['name' => 'UUID Owner']);
    $otherUuidOwner = StringMorphUuidOwner::query()->create(['name' => 'Other UUID Owner']);
    $intOwner = StringMorphIntOwner::query()->create(['name' => 'Int Owner']);

    $uuidChild = $uuidOwner->primaryChild()->create(['label' => 'Primary']);
    $uuidOwner->children()->create(['label' => 'Secondary']);
    $intOwner->children()->create(['label' => 'Int Child']);

    // Malformed UUID row and external non-Eloquent morph type row must not break eager loading
    $badUuidChild = StringMorphChild::query()->create([
        'owner_type' => StringMorphUuidOwner::class,
        'owner_id' => 'not-a-valid-uuid',
        'label' => 'Malformed UUID',
    ]);
    $externalChild = StringMorphChild::query()->create([
        'owner_type' => 'webhook:shopify',
        'owner_id' => 'order-99',
        'label' => 'External Actor',
    ]);

    // StringMorphOne & StringMorphMany eager load and whereHas work cleanly
    $loadedUuid = StringMorphUuidOwner::query()
        ->with(['primaryChild', 'children'])
        ->whereHas('primaryChild', static fn ($q) => $q->where('label', 'Primary'))
        ->get();

    expect($loadedUuid)->toHaveCount(1)
        ->and($loadedUuid->first()?->getKey())->toBe($uuidOwner->getKey())
        ->and($loadedUuid->first()?->primaryChild?->getKey())->toBe($uuidChild->getKey())
        ->and($loadedUuid->first()?->children)->toHaveCount(2);

    $loadedInt = StringMorphIntOwner::query()
        ->with('children')
        ->whereHas('children')
        ->get();
    expect($loadedInt)->toHaveCount(1)
        ->and($loadedInt->first()?->children)->toHaveCount(1);

    // StringMorphTo eager load safely skips external types and invalid UUIDs without crashing
    $children = StringMorphChild::query()->with('owner')->get()->keyBy('label');
    expect($children['Primary']->owner?->getKey())->toBe($uuidOwner->getKey())
        ->and($children['Int Child']->owner?->getKey())->toBe($intOwner->getKey())
        ->and($children['Malformed UUID']->owner)->toBeNull()
        ->and($children['External Actor']->owner)->toBeNull();

    // Direct lazy load resolves valid UUID owner and returns null on bad/external rows cleanly
    expect($uuidChild->fresh()->owner?->getKey())->toBe($uuidOwner->getKey())
        ->and($badUuidChild->fresh()->owner)->toBeNull()
        ->and($externalChild->fresh()->owner)->toBeNull();

    // Reverse whereHasMorph on UUID owner works without type mismatch
    $matchedChildren = StringMorphChild::query()
        ->whereHasMorph('owner', [StringMorphUuidOwner::class], static fn ($q) => $q->where('name', 'UUID Owner'))
        ->get();
    expect($matchedChildren)->toHaveCount(2);
    expect($otherUuidOwner->children()->count())->toBe(0);
});

it('resolves authenticated actors across guards without silently escalating unauthenticated requests', function (): void {
    $resolver = app(ActorResolver::class);

    // Unauthenticated returns null by default; resolveOrBackground explicitly opts into SystemActor::Background
    expect($resolver->resolve())->toBeNull()
        ->and($resolver->resolveOrBackground())->toBe(SystemActor::Background);

    $user = new GenericUser(['id' => 'user-42']);
    Auth::guard('web')->setUser($user);

    // Unconfigured 'sanctum' guard is skipped cleanly and 'web' resolves the user
    expect($resolver->resolve())->toBe($user)
        ->and($resolver->resolveOrBackground())->toBe($user)
        ->and($resolver->resolve(['missing_guard']))->toBeNull();
});

it('supports the --json shorthand option on nvl:doctor', function (): void {
    $this->app->register(DoctorServiceProvider::class);

    $this->artisan('nvl:doctor', ['--json' => true])
        ->expectsOutputToContain('"healthy"')
        ->assertSuccessful();
});
