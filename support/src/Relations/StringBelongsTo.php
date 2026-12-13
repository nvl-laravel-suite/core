<?php

declare(strict_types=1);

namespace Nvl\Support\Relations;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * BelongsTo relation for varchar/text foreign keys pointing at PostgreSQL UUID or integer owner keys.
 *
 * Used by models whose polymorphic `StringMorphTo` relations are queried via `whereHasMorph()`,
 * where Laravel delegates existence checks to `Model::newBelongsTo()`.
 *
 * @template TRelatedModel of Model
 * @template TDeclaringModel of Model
 *
 * @extends BelongsTo<TRelatedModel, TDeclaringModel>
 *
 * @api
 */
class StringBelongsTo extends BelongsTo
{
    /**
     * Cast the related parent key to text on PostgreSQL so varchar foreign keys never trigger 42883.
     *
     * @param  Builder<TRelatedModel>  $query
     * @param  Builder<TDeclaringModel>  $parentQuery
     * @param  array<int, string>|string  $columns
     * @return Builder<TRelatedModel>
     */
    public function getRelationExistenceQuery(Builder $query, Builder $parentQuery, $columns = ['*'])
    {
        if ($parentQuery->getQuery()->from === $query->getQuery()->from) {
            return $this->getRelationExistenceQueryForSelfRelation($query, $parentQuery, $columns);
        }

        $query->select($columns);

        TextColumnComparison::whereParentKeyMatchesText(
            $query,
            $query->qualifyColumn($this->ownerKey),
            $this->getQualifiedForeignKeyName(),
        );

        return $query;
    }
}
