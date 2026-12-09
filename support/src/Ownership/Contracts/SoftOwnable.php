<?php

declare(strict_types=1);

namespace Nvl\Support\Ownership\Contracts;

use Illuminate\Database\Eloquent\Model;

/**
 * Declares the soft owner (or owners) of a model for explicit record-access validation.
 *
 * @api
 */
interface SoftOwnable
{
    /**
     * Return the model's soft owner(s): an owner Model, a scalar key, a list of them, or null.
     *
     * @return Model|int|string|list<Model|int|string>|null
     */
    public function softOwner(): Model|int|string|array|null;
}
