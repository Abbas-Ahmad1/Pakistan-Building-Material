<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Safe LIKE patterns for user-supplied search terms (minor re-audit
 * group B). Without escaping, a cashier typing "%" or "_" matches
 * every row. The term's backslash, % and _ are escaped with a
 * backslash and every clause carries an explicit ESCAPE '\\'
 * (MySQL string literal for a single backslash), so the pattern
 * matches the typed characters literally regardless of the server
 * sql_mode. Always pair clause() with a bound contains() pattern;
 * never interpolate the raw term into SQL.
 */
class SearchHelper
{
    /** Escape LIKE wildcards in a raw term (no surrounding %). */
    public static function escapeTerm(string $term): string
    {
        return str_replace(
            ['\\', '%', '_'],
            ['\\\\', '\\%', '\\_'],
            $term
        );
    }

    /** Bound-parameter pattern for a "contains" search. */
    public static function contains(string $term): string
    {
        return '%' . self::escapeTerm($term) . '%';
    }

    /**
     * SQL fragment: `<column> LIKE <placeholder> ESCAPE '\\'`.
     * $column and $placeholder are fixed internal identifiers chosen
     * by the caller, never user input.
     */
    public static function clause(string $column, string $placeholder): string
    {
        return $column . ' LIKE ' . $placeholder . " ESCAPE '\\\\'";
    }
}
