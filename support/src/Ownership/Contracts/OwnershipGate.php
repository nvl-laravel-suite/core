<?php

declare(strict_types=1);

namespace Nvl\Support\Ownership\Contracts;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;

/**
 * Validates whether an actor is allowed to fetch or mutate a softly owned record.
 *
 * @api
 */
interface OwnershipGate
{
    /** Determine whether the actor may perform the given ability on the record. */
    public function allows(Authenticatable $actor, Model $record, string $ability = 'view'): bool;
}
