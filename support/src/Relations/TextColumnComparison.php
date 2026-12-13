<?php

declare(strict_types=1);

namespace Nvl\Support\Relations;

use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Grammar;
use LogicException;

/**
 * Applies indexable and byte-exact text comparisons across PostgreSQL and SQLite.
 *
 * Emitting a plain equality predicate before any COLLATE "C" / BINARY check lets
 * PostgreSQL use standard B-tree indexes while still guaranteeing exact byte matching.
 *
 * @api
 */
final readonly class TextColumnComparison implements Expression
{
    /**
     * @param  'value'|'column'|'parent_to_text'|'indexable_column'  $mode
     */
    private function __construct(
        private string $mode,
        private string $left,
        private string $right,
        private string $driver,
    ) {}

    public function getValue(Grammar $grammar): string
    {
        $left = $grammar->wrap($this->left);

        if ($this->mode === 'value') {
            return match ($this->driver) {
                'pgsql' => "{$left} COLLATE \"C\" = CAST(? AS TEXT) COLLATE \"C\" AND OCTET_LENGTH({$left}) = OCTET_LENGTH(CAST(? AS TEXT))",
                'sqlite' => "{$left} = ? COLLATE BINARY AND LENGTH(CAST({$left} AS BLOB)) = LENGTH(CAST(? AS BLOB))",
                default => throw new LogicException("Text column comparisons require SQLite or PostgreSQL; [{$this->driver}] is unsupported."),
            };
        }

        $right = $grammar->wrap($this->right);

        if ($this->mode === 'indexable_column') {
            return match ($this->driver) {
                'pgsql' => "{$left} = CAST({$right} AS TEXT) COLLATE \"default\"",
                'sqlite' => "{$left} = CAST({$right} AS TEXT)",
                default => throw new LogicException("Text column comparisons require SQLite or PostgreSQL; [{$this->driver}] is unsupported."),
            };
        }

        if ($this->mode === 'parent_to_text') {
            return match ($this->driver) {
                'pgsql' => "CAST({$left} AS TEXT) COLLATE \"C\" = {$right} COLLATE \"C\" AND OCTET_LENGTH(CAST({$left} AS TEXT)) = OCTET_LENGTH({$right})",
                'sqlite' => "CAST({$left} AS TEXT) = {$right} COLLATE BINARY AND LENGTH(CAST(CAST({$left} AS TEXT) AS BLOB)) = LENGTH(CAST({$right} AS BLOB))",
                default => throw new LogicException("Text column comparisons require SQLite or PostgreSQL; [{$this->driver}] is unsupported."),
            };
        }

        return match ($this->driver) {
            'pgsql' => "{$left} COLLATE \"C\" = CAST({$right} AS TEXT) COLLATE \"C\" AND OCTET_LENGTH({$left}) = OCTET_LENGTH(CAST({$right} AS TEXT))",
            'sqlite' => "{$left} = CAST({$right} AS TEXT) COLLATE BINARY AND LENGTH(CAST({$left} AS BLOB)) = LENGTH(CAST(CAST({$right} AS TEXT) AS BLOB))",
            default => throw new LogicException("Text column comparisons require SQLite or PostgreSQL; [{$this->driver}] is unsupported."),
        };
    }

    /**
     * Match a text/varchar column against a bound string value with an indexable predicate first.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    public static function whereExact(Builder $query, string $column, ?string $value): Builder
    {
        if ($value === null) {
            return $query->whereNull($column);
        }

        $driver = $query->getModel()->getConnection()->getDriverName();

        // Plain equality allows PostgreSQL and SQLite B-tree indexes to narrow rows before exactness verification.
        $query->where($column, $value);

        if (in_array($driver, ['pgsql', 'sqlite'], true)) {
            $query->whereRaw(new self('value', $column, '', $driver), [$value, $value]);
        }

        return $query;
    }

    /**
     * Compare a child text/varchar morph column against a parent key column (UUID, bigint, or varchar).
     *
     * Emits an indexable plain equality with default collation before byte-exact verification.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    public static function whereColumnExact(Builder $query, string $textColumn, string $parentKeyColumn): Builder
    {
        $driver = $query->getModel()->getConnection()->getDriverName();

        return $query
            ->whereRaw(new self('indexable_column', $textColumn, $parentKeyColumn, $driver))
            ->whereRaw(new self('column', $textColumn, $parentKeyColumn, $driver));
    }

    /**
     * Compare a parent key column (UUID, bigint, or varchar) against a child text/varchar morph column.
     *
     * Used in reverse MorphTo existence queries so PostgreSQL never fails with `character varying = uuid`.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    public static function whereParentKeyMatchesText(Builder $query, string $parentKeyColumn, string $textColumn): Builder
    {
        $driver = $query->getModel()->getConnection()->getDriverName();

        return $query->whereRaw(new self('parent_to_text', $parentKeyColumn, $textColumn, $driver));
    }
}
