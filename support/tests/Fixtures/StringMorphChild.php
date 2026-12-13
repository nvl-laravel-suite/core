<?php

declare(strict_types=1);

namespace Nvl\Support\Tests\Fixtures;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Nvl\Support\Relations\StringBelongsTo;
use Nvl\Support\Relations\StringMorphTo;

/**
 * Polymorphic child record with varchar(255) owner_id for testing StringMorphOne, StringMorphMany, and StringMorphTo.
 */
final class StringMorphChild extends Model
{
    use HasUuids;

    protected $table = 'core_string_morph_children';

    protected $guarded = [];

    public $timestamps = false;

    /**
     * @return StringMorphTo<Model, $this>
     */
    public function owner(): StringMorphTo
    {
        return StringMorphTo::forModel($this, 'owner_id', 'owner_type', 'owner');
    }

    /**
     * @template TRelatedModel of Model
     * @template TDeclaringModel of Model
     *
     * @param  Builder<TRelatedModel>  $query
     * @param  TDeclaringModel  $child
     * @param  string  $foreignKey
     * @param  string  $ownerKey
     * @param  string  $relation
     * @return BelongsTo<TRelatedModel, TDeclaringModel>
     */
    protected function newBelongsTo(Builder $query, Model $child, $foreignKey, $ownerKey, $relation)
    {
        if ($foreignKey === 'owner_id') {
            return new StringBelongsTo($query, $child, $foreignKey, $ownerKey, $relation);
        }

        return parent::newBelongsTo($query, $child, $foreignKey, $ownerKey, $relation);
    }
}
