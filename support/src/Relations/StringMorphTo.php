<?php

declare(strict_types=1);

namespace Nvl\Support\Relations;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Concerns\HasVersion4Uuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\Relations\Relation;
use Nvl\Support\Owners\OwnerIdentifier;

/**
 * Polymorphic belongs-to relation for varchar/text morph IDs that protects PostgreSQL UUID and integer parents.
 *
 * Skips non-Eloquent/external morph types cleanly, filters invalid UUID or integer keys before eager-load
 * `WHERE id IN (...)` queries (preventing PostgreSQL 22P02 crashes), and casts parent keys to text in
 * existence queries (preventing PostgreSQL 42883 `character varying = uuid` errors).
 *
 * @template TRelatedModel of Model
 * @template TDeclaringModel of Model
 *
 * @extends MorphTo<TRelatedModel, TDeclaringModel>
 *
 * @api
 */
class StringMorphTo extends MorphTo
{
    /**
     * Construct a StringMorphTo relation safely for both eager loading and lazy loading.
     *
     * @template TParent of Model
     *
     * @param  TParent  $parent
     * @return self<Model, TParent>
     */
    public static function forModel(
        Model $parent,
        string $foreignKey,
        string $morphType,
        string $relationName,
        ?string $ownerKey = null,
    ): self {
        $type = $parent->getAttribute($morphType);

        if (is_string($type) && $type !== '') {
            $class = Relation::getMorphedModel($type) ?? $type;
            if (class_exists($class) && is_subclass_of($class, Model::class)) {
                /** @var Model $instance */
                $instance = new $class;
                $resolvedOwnerKey = $ownerKey ?? $instance->getKeyName();

                return new self(
                    $instance->newQuery(),
                    $parent,
                    $foreignKey,
                    $resolvedOwnerKey,
                    $morphType,
                    $relationName,
                );
            }
        }

        /** @var Builder<Model> $emptyQuery */
        $emptyQuery = $parent->newQuery()->setEagerLoads([]);

        return new self(
            $emptyQuery,
            $parent,
            $foreignKey,
            $ownerKey,
            $morphType,
            $relationName,
        );
    }

    public function addConstraints(): void
    {
        if (! self::$constraints) {
            return;
        }

        $type = $this->child->getAttribute($this->morphType);
        $key = OwnerIdentifier::normalize($this->child->getAttribute($this->foreignKey));

        if (! is_string($type) || $type === '' || $key === null || ! $this->isResolvableModelType($type)) {
            $this->query->whereRaw('1 = 0');

            return;
        }

        $instance = $this->createModelByType($type);
        if (! $this->isCompatibleKey($instance, $key)) {
            $this->query->whereRaw('1 = 0');

            return;
        }

        $ownerKey = $this->ownerKey ?? $instance->getKeyName();
        $this->query->where($instance->qualifyColumn($ownerKey), '=', $key);
    }

    /**
     * Build a dictionary normalizing UUID foreign keys so case differences still match parents.
     *
     * @param  Collection<int, TDeclaringModel>  $models
     */
    protected function buildDictionary(Collection $models): void
    {
        foreach ($models as $model) {
            $type = $model->{$this->morphType};
            if (! is_string($type) || $type === '') {
                continue;
            }

            $key = OwnerIdentifier::normalize($model->{$this->foreignKey});
            if ($key === null || $key === '') {
                continue;
            }

            $bucket = $this->dictionary[$type] ?? [];
            if (! is_array($bucket)) {
                $bucket = [];
            }

            $entries = $bucket[$key] ?? [];
            if (! is_array($entries)) {
                $entries = [];
            }

            $entries[] = $model;
            $bucket[$key] = $entries;
            $this->dictionary[$type] = $bucket;
        }
    }

    /**
     * @param  string  $type
     * @return Collection<int, TRelatedModel>
     */
    protected function getResultsByType($type)
    {
        if (! $this->isResolvableModelType($type)) {
            return $this->related->newCollection();
        }

        $instance = $this->createModelByType($type);
        if ($this->gatherKeysByType($type, $instance->getKeyType()) === []) {
            return $instance->newCollection();
        }

        return parent::getResultsByType($type);
    }

    /**
     * Gather only syntactically valid keys for the target model's key type before issuing WHERE IN.
     *
     * @param  string  $type
     * @param  string  $keyType
     * @return list<int|string>
     */
    protected function gatherKeysByType($type, $keyType): array
    {
        if (! $this->isResolvableModelType($type)) {
            return [];
        }

        $instance = $this->createModelByType($type);
        $rawDictionary = $this->dictionary[$type] ?? null;
        if (! is_array($rawDictionary)) {
            return [];
        }

        $keys = [];
        foreach (array_keys($rawDictionary) as $rawKey) {
            $normalized = OwnerIdentifier::normalize($rawKey);
            if ($normalized !== null && $this->isCompatibleKey($instance, $normalized)) {
                $keys[] = $keyType === 'int' ? (int) $normalized : $normalized;
            }
        }

        return array_values(array_unique($keys));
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
        $ownerKey = $this->ownerKey ?? $query->getModel()->getKeyName();
        $parentColumn = $query->qualifyColumn($ownerKey);
        $childColumn = $parentQuery->qualifyColumn($this->foreignKey);

        return TextColumnComparison::whereParentKeyMatchesText(
            $query->select($columns),
            $parentColumn,
            $childColumn,
        );
    }

    /**
     * Determine whether a stored morph type resolves to a concrete Eloquent Model class.
     */
    private function isResolvableModelType(string $type): bool
    {
        $class = Relation::getMorphedModel($type) ?? $type;

        return class_exists($class) && is_subclass_of($class, Model::class);
    }

    /**
     * Determine whether a normalized scalar key is syntactically valid for the target model's primary key type.
     */
    private function isCompatibleKey(Model $model, string $key): bool
    {
        if ($model->getKeyType() === 'int') {
            return filter_var($key, FILTER_VALIDATE_INT) !== false;
        }

        if ($this->modelUsesUuidKey($model)) {
            return OwnerIdentifier::isUuid($key);
        }

        return $key !== '';
    }

    /**
     * Detect whether an Eloquent model uses native Laravel UUID primary keys.
     */
    private function modelUsesUuidKey(Model $model): bool
    {
        $traits = class_uses_recursive($model);

        return isset($traits[HasUuids::class])
            || isset($traits[HasVersion4Uuids::class]);
    }
}
