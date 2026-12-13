<?php

declare(strict_types=1);

namespace Nvl\Support\Relations;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Nvl\Support\Owners\OwnerIdentifier;

/**
 * Polymorphic one-to-many relation for varchar/text morph IDs compatible with UUID, integer, and string parents.
 *
 * Uses indexable plain equality alongside exact text comparison on PostgreSQL and SQLite,
 * and normalizes UUID identifiers to canonical lowercase.
 *
 * @template TRelatedModel of Model
 * @template TDeclaringModel of Model
 *
 * @extends MorphMany<TRelatedModel, TDeclaringModel>
 *
 * @api
 */
class StringMorphMany extends MorphMany
{
    public function addConstraints(): void
    {
        if (! self::$constraints) {
            return;
        }

        $query = $this->getQuery();
        $identifier = OwnerIdentifier::normalize($this->getParentKey(), $this->identifierLabel());

        TextColumnComparison::whereExact($query, $this->morphType, $this->morphClass);
        TextColumnComparison::whereExact($query, $this->foreignKey, $identifier);
        $query->whereNotNull($this->foreignKey);
    }

    /**
     * @param  array<int, TDeclaringModel>  $models
     */
    public function addEagerConstraints(array $models): void
    {
        $label = $this->identifierLabel();
        $keys = array_values(array_filter(
            array_map(
                static fn (mixed $key): ?string => OwnerIdentifier::normalize($key, $label),
                $this->getKeys($models, $this->localKey),
            ),
            static fn (?string $key): bool => $key !== null,
        ));

        $query = $this->getQuery();
        $this->whereInEager('whereIn', $this->foreignKey, $keys, $query);
        TextColumnComparison::whereExact($query, $this->morphType, $this->morphClass);
    }

    /**
     * @param  array<int, string>|string  $columns
     * @return Builder<TRelatedModel>
     */
    public function getRelationExistenceQuery(
        Builder $query,
        Builder $parentQuery,
        $columns = ['*'],
    ): Builder {
        $query->select($columns);

        TextColumnComparison::whereColumnExact(
            $query,
            $this->getExistenceCompareKey(),
            $this->getQualifiedParentKeyName(),
        );
        TextColumnComparison::whereExact(
            $query,
            $query->qualifyColumn($this->getMorphType()),
            $this->morphClass,
        );

        return $query;
    }

    /**
     * @param  TRelatedModel  $model
     */
    protected function setForeignAttributesForCreate(Model $model): void
    {
        $model->setAttribute(
            $this->getForeignKeyName(),
            OwnerIdentifier::normalize($this->getParentKey(), $this->identifierLabel()),
        );
        $model->setAttribute($this->getMorphType(), $this->morphClass);

        foreach ($this->getQuery()->pendingAttributes as $key => $value) {
            $attributes ??= $model->getAttributes();

            if (! array_key_exists($key, $attributes)) {
                $model->setAttribute($key, $value);
            }
        }

        $this->applyInverseRelationToModel($model);
    }

    /**
     * Human-readable owner label used in identifier validation errors.
     */
    protected function identifierLabel(): string
    {
        return 'Owner';
    }
}
