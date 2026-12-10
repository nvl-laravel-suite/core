<?php

declare(strict_types=1);

namespace Nvl\Support\Ownership;

use Closure;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Nvl\Support\Ownership\Contracts\OwnershipGate;
use Nvl\Support\Ownership\Contracts\SoftOwnable;
use Nvl\Support\Ownership\Exceptions\OwnershipViolation;

/**
 * Lightweight, opt-in helper for validating soft record ownership on fetch or mutation.
 *
 * Installs no global scopes, database triggers, or queue interceptors.
 *
 * @api
 */
final class SoftOwnership implements OwnershipGate
{
    /** @var array<class-string<Model>, Closure(Model, Authenticatable, string): bool> */
    private array $resolvers = [];

    /** Create the helper backed optionally by Laravel's native Gate for registered Policies. */
    public function __construct(private readonly ?Gate $gate = null) {}

    /**
     * Register a custom soft-ownership access rule for a specific model class.
     *
     * @template TModel of Model
     *
     * @param  class-string<TModel>  $modelClass
     * @param  Closure(TModel, Authenticatable, string): bool  $resolver
     */
    public function resolveUsing(string $modelClass, Closure $resolver): void
    {
        /** @var Closure(Model, Authenticatable, string): bool $resolver */
        $this->resolvers[$modelClass] = $resolver;
    }

    /** Check whether the actor directly matches any declared soft owner on the record. */
    public function owns(Authenticatable $actor, Model $record): bool
    {
        if (! $record instanceof SoftOwnable) {
            return false;
        }

        $declared = $record->softOwner();
        if ($declared === null) {
            return false;
        }

        $owners = is_array($declared) ? $declared : [$declared];

        foreach ($owners as $owner) {
            if ($this->matchesOwner($actor, $owner)) {
                return true;
            }
        }

        return false;
    }

    /** Determine whether the actor may perform the given ability on the record. */
    public function allows(Authenticatable $actor, Model $record, string $ability = 'view'): bool
    {
        if (isset($this->resolvers[$record::class])) {
            return ($this->resolvers[$record::class])($record, $actor, $ability);
        }

        foreach ($this->resolvers as $modelClass => $resolver) {
            if ($record instanceof $modelClass) {
                return $resolver($record, $actor, $ability);
            }
        }

        if ($this->gate !== null && $this->gate->getPolicyFor($record) !== null) {
            return $this->gate->forUser($actor)->allows($ability, $record);
        }

        return $this->owns($actor, $record);
    }

    /**
     * Authorize the actor for a single fetched record and return it, or fail closed.
     *
     * @template TModel of Model
     *
     * @param  TModel  $record
     * @return TModel
     */
    public function authorize(Authenticatable $actor, Model $record, string $ability = 'view', ?OwnershipGate $gate = null): Model
    {
        $checker = $gate ?? $this;

        if (! $checker->allows($actor, $record, $ability)) {
            throw new OwnershipViolation;
        }

        return $record;
    }

    /**
     * Authorize every record in a fetched batch or collection.
     *
     * @param  iterable<Model>  $records
     */
    public function authorizeMany(Authenticatable $actor, iterable $records, string $ability = 'view', ?OwnershipGate $gate = null): void
    {
        foreach ($records as $record) {
            $this->authorize($actor, $record, $ability, $gate);
        }
    }

    /**
     * Filter a fetched set of records to those the actor is allowed to access.
     *
     * @template TModel of Model
     *
     * @param  iterable<TModel>  $records
     * @return list<TModel>
     */
    public function filter(Authenticatable $actor, iterable $records, string $ability = 'view', ?OwnershipGate $gate = null): array
    {
        $checker = $gate ?? $this;
        $allowed = [];

        foreach ($records as $record) {
            if ($checker->allows($actor, $record, $ability)) {
                $allowed[] = $record;
            }
        }

        return $allowed;
    }

    /** Compare an actor against a single declared soft owner (Model or scalar identifier). */
    private function matchesOwner(Authenticatable $actor, Model|int|string $owner): bool
    {
        if ($owner instanceof Model) {
            return $actor instanceof Model && $actor->is($owner);
        }

        $actorId = $actor->getAuthIdentifier();

        if (! is_int($actorId) && ! is_string($actorId)) {
            return false;
        }

        if ($actorId === '' || $owner === '') {
            return false;
        }

        return (string) $actorId === (string) $owner;
    }
}
