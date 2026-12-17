<?php namespace Seiger\sSeo\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Store redirect rules and build the manager list's ordering clauses.
 *
 * Sort parameters can come directly from the request, so the scope validates
 * identifiers before interpolating them into database-specific SQL expressions.
 */
class sRedirect extends Model
{
    use HasFactory;

    private const SORT_COLUMNS = ['old_url', 'new_url', 'type', 'site_key'];

    protected $fillable = ['site_key', 'old_url', 'new_url', 'type'];

    /**
     * Apply human-friendly (natural) sorting to a query builder.
     *
     * This method ensures strings with numeric suffixes are sorted as humans expect
     * (e.g., test1, test2, test10) instead of lexicographically (e.g., test1, test10, test2).
     *
     * Supports PostgreSQL, MySQL, MariaDB, and SQLite. Only the manager table's
     * sortable fields are accepted; unknown or non-string fields use old_url.
     * Directions are limited to ASC/DESC, with ASC as the fallback.
     *
     * @param \Illuminate\Database\Eloquent\Builder<static> $builder Query to order without executing it.
     * @param mixed $column Untrusted sort field, including malformed request input.
     * @param mixed $direction Case-insensitive direction; only desc selects DESC.
     * @return \Illuminate\Database\Eloquent\Builder<static> The same query for further chaining.
     */
    public function scopeOrderByNatural($builder, mixed $column, mixed $direction = 'asc')
    {
        $column = is_string($column) && in_array($column, self::SORT_COLUMNS, true) ? $column : 'old_url';
        $direction = is_string($direction) && strtolower($direction) === 'desc' ? 'DESC' : 'ASC';
        $driver = DB::getDriverName();

        if ($driver === 'pgsql') {
            return $builder->orderByRaw("
                regexp_replace(CAST($column AS TEXT), '[0-9]+$', '') $direction,
                COALESCE(CAST((regexp_match(CAST($column AS TEXT), '[0-9]+$'))[1] AS INTEGER), 0) $direction
            ");
        }

        if (in_array($driver, ['mysql', 'mariadb'])) {
            return $builder->orderByRaw("
                REGEXP_REPLACE(CAST($column AS CHAR), '[0-9]+$', '') $direction,
                CAST(REGEXP_SUBSTR(CAST($column AS CHAR), '[0-9]+$') AS UNSIGNED) $direction
            ");
        }

        if ($driver === 'sqlite') {
            return $builder->orderByRaw("
                regexp_replace(CAST($column AS TEXT), '[0-9]+$', '') COLLATE NOCASE $direction,
                CAST(substr(CAST($column AS TEXT), regexp_instr(CAST($column AS TEXT), '[0-9]+$')) AS INTEGER) $direction
            ");
        }

        return $builder->orderBy($column, $direction);
    }

    /**
     * Scope a query to only include redirects for the current site.
     *
     * This method filters redirects based on the current site's `site_key`,
     * ensuring that each site only manages its own redirects.
     *
     * @return \Illuminate\Database\Eloquent\Builder
     */
    public static function forCurrentSite()
    {
        return self::where('site_key', evo()->getConfig('site_key', 'default'));
    }
}
