<?php

declare(strict_types=1);

namespace Nvl\Support\Owners;

use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Concerns\HasVersion4Uuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Bounded, keyset-chunked, PostgreSQL-safe scanner and pruner for orphaned polymorphic rows.
 *
 * Soft-deleted owners are treated as existing (never pruned), and unknown morph types are
 * reported without deletion so partial environments never lose valid records.
 *
 * @api
 */
final class PolymorphicOrphanScanner
{
    /**
     * Scan up to $maxScan rows and count those whose polymorphic owner no longer exists.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return array{orphans: int, scanned: int, truncated: bool, unknown_types: list<string>}
     */
    public static function countOrphans(
        Builder $query,
        string $typeColumn,
        string $idColumn,
        int $chunkSize = 500,
        int $maxScan = 50_000,
    ): array {
        if ($chunkSize < 1 || $chunkSize > 1000) {
            throw new InvalidArgumentException('Orphan scan chunk size must be between 1 and 1000.');
        }
        if ($maxScan < 1) {
            throw new InvalidArgumentException('Orphan scan maximum row count must be positive.');
        }

        $model = $query->getModel();
        $keyName = $model->getKeyName();
        $qualifiedKey = $model->qualifyColumn($keyName);
        $lastKey = null;
        $scanned = 0;
        $orphans = 0;
        $truncated = false;
        /** @var array<string, true> $unknownTypes */
        $unknownTypes = [];
        /** @var array<string, bool> $tableExistsCache */
        $tableExistsCache = [];

        while ($scanned < $maxScan) {
            $take = min($chunkSize, $maxScan - $scanned);
            $batchQuery = (clone $query)
                ->select([$qualifiedKey, $typeColumn, $idColumn])
                ->reorder($qualifiedKey, 'asc')
                ->limit($take);

            if ($lastKey !== null) {
                $batchQuery->where($qualifiedKey, '>', $lastKey);
            }

            $rows = $batchQuery->get();
            if ($rows->isEmpty()) {
                break;
            }

            $scanned += $rows->count();
            $lastRow = $rows->last();
            $lastKey = $lastRow->getKey();

            $detected = self::detectOrphanKeysInBatch($rows, $typeColumn, $idColumn, $unknownTypes, $tableExistsCache);
            $orphans += count($detected);

            if ($rows->count() < $take) {
                break;
            }
            if ($scanned >= $maxScan) {
                $truncated = (clone $query)->where($qualifiedKey, '>', $lastKey)->exists();
                break;
            }
        }

        $unknownList = array_keys($unknownTypes);
        sort($unknownList);

        return [
            'orphans' => $orphans,
            'scanned' => $scanned,
            'truncated' => $truncated,
            'unknown_types' => $unknownList,
        ];
    }

    /**
     * Scan polymorphic rows in keyset chunks and optionally delete orphaned primary keys.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @param  Closure(list<int|string>): int  $deleteChunk
     * @return array{orphans: int, deleted: int, scanned: int, unknown_types: list<string>}
     */
    public static function pruneOrphans(
        Builder $query,
        string $typeColumn,
        string $idColumn,
        Closure $deleteChunk,
        bool $dryRun = false,
        int $chunkSize = 500,
        ?int $limit = null,
    ): array {
        if ($chunkSize < 1 || $chunkSize > 1000) {
            throw new InvalidArgumentException('Orphan prune chunk size must be between 1 and 1000.');
        }
        if ($limit !== null && $limit < 1) {
            throw new InvalidArgumentException('Orphan prune limit must be a positive integer.');
        }

        $model = $query->getModel();
        $keyName = $model->getKeyName();
        $qualifiedKey = $model->qualifyColumn($keyName);
        $lastKey = null;
        $scanned = 0;
        $orphans = 0;
        $deleted = 0;
        /** @var array<string, true> $unknownTypes */
        $unknownTypes = [];
        /** @var array<string, bool> $tableExistsCache */
        $tableExistsCache = [];

        while (true) {
            $batchQuery = (clone $query)
                ->select([$qualifiedKey, $typeColumn, $idColumn])
                ->reorder($qualifiedKey, 'asc')
                ->limit($chunkSize);

            if ($lastKey !== null) {
                $batchQuery->where($qualifiedKey, '>', $lastKey);
            }

            $rows = $batchQuery->get();
            if ($rows->isEmpty()) {
                break;
            }

            $scanned += $rows->count();
            $lastRow = $rows->last();
            $lastKey = $lastRow->getKey();

            $orphanKeys = self::detectOrphanKeysInBatch($rows, $typeColumn, $idColumn, $unknownTypes, $tableExistsCache);
            if ($orphanKeys !== []) {
                if ($limit !== null) {
                    $remaining = $limit - $orphans;
                    if ($remaining <= 0) {
                        break;
                    }
                    if (count($orphanKeys) > $remaining) {
                        $orphanKeys = array_slice($orphanKeys, 0, $remaining);
                    }
                }

                $orphans += count($orphanKeys);

                if (! $dryRun) {
                    $deleted += $deleteChunk($orphanKeys);
                }

                if ($limit !== null && $orphans >= $limit) {
                    break;
                }
            }

            if ($rows->count() < $chunkSize) {
                break;
            }
        }

        $unknownList = array_keys($unknownTypes);
        sort($unknownList);

        return [
            'orphans' => $orphans,
            'deleted' => $deleted,
            'scanned' => $scanned,
            'unknown_types' => $unknownList,
        ];
    }

    /**
     * @template TModel of Model
     *
     * @param  iterable<int, TModel>  $rows
     * @param  array<string, true>  $unknownTypes
     * @param  array<string, bool>  $tableExistsCache
     * @return list<int|string>
     */
    private static function detectOrphanKeysInBatch(
        iterable $rows,
        string $typeColumn,
        string $idColumn,
        array &$unknownTypes,
        array &$tableExistsCache,
    ): array {
        /** @var array<string, list<array{rowKey: int|string, ownerId: string}>> $grouped */
        $grouped = [];
        /** @var list<int|string> $orphanKeys */
        $orphanKeys = [];

        foreach ($rows as $row) {
            $rowKey = $row->getKey();
            if (! is_int($rowKey) && ! is_string($rowKey)) {
                continue;
            }

            $rawType = $row->getAttribute($typeColumn);
            $rawId = $row->getAttribute($idColumn);
            if (! is_string($rawType) || trim($rawType) === '') {
                $orphanKeys[] = $rowKey;

                continue;
            }

            $normalizedId = OwnerIdentifier::normalize($rawId);
            if ($normalizedId === null) {
                $orphanKeys[] = $rowKey;

                continue;
            }

            $grouped[$rawType][] = [
                'rowKey' => $rowKey,
                'ownerId' => $normalizedId,
            ];
        }

        foreach ($grouped as $morphType => $entries) {
            $class = Relation::getMorphedModel($morphType) ?? $morphType;
            if (! class_exists($class) || ! is_subclass_of($class, Model::class)) {
                $unknownTypes[$morphType] = true;

                continue;
            }

            /** @var Model $ownerInstance */
            $ownerInstance = new $class;
            $tableKey = ($ownerInstance->getConnectionName() ?? 'default').'|'.$ownerInstance->getTable();
            if (! array_key_exists($tableKey, $tableExistsCache)) {
                $tableExistsCache[$tableKey] = $ownerInstance->getConnection()
                    ->getSchemaBuilder()
                    ->hasTable($ownerInstance->getTable());
            }

            if (! $tableExistsCache[$tableKey]) {
                $unknownTypes[$morphType] = true;

                continue;
            }

            $ownerUsesUuid = self::usesUuidKey($ownerInstance);
            $ownerUsesInt = ! $ownerUsesUuid
                && $ownerInstance->getIncrementing()
                && in_array($ownerInstance->getKeyType(), ['int', 'integer'], true);

            /** @var list<int|string> $queryableIds */
            $queryableIds = [];
            /** @var array<string, true> $seenQueryable */
            $seenQueryable = [];

            foreach ($entries as $entry) {
                $ownerId = $entry['ownerId'];
                if ($ownerUsesUuid && ! Str::isUuid($ownerId)) {
                    continue;
                }
                if ($ownerUsesInt) {
                    if (! preg_match('/\A[0-9]+\z/', $ownerId)) {
                        continue;
                    }
                    $castId = (int) $ownerId;
                    if (! isset($seenQueryable[$ownerId])) {
                        $seenQueryable[$ownerId] = true;
                        $queryableIds[] = $castId;
                    }

                    continue;
                }
                if (! isset($seenQueryable[$ownerId])) {
                    $seenQueryable[$ownerId] = true;
                    $queryableIds[] = $ownerId;
                }
            }

            /** @var array<string, true> $existingIds */
            $existingIds = [];
            if ($queryableIds !== []) {
                $foundKeys = $ownerInstance->newQuery()
                    ->withoutGlobalScopes()
                    ->whereIn($ownerInstance->getKeyName(), $queryableIds)
                    ->pluck($ownerInstance->getKeyName());

                foreach ($foundKeys as $foundKey) {
                    $normalizedFound = OwnerIdentifier::normalize($foundKey);
                    if ($normalizedFound !== null) {
                        $existingIds[$normalizedFound] = true;
                    }
                }
            }

            foreach ($entries as $entry) {
                if (! isset($existingIds[$entry['ownerId']])) {
                    $orphanKeys[] = $entry['rowKey'];
                }
            }
        }

        return $orphanKeys;
    }

    private static function usesUuidKey(Model $model): bool
    {
        $traits = class_uses_recursive($model::class);

        return in_array(HasUuids::class, $traits, true)
            || in_array(HasVersion4Uuids::class, $traits, true);
    }
}
