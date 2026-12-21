<?php

namespace Seiger\sSeo\Support;

use InvalidArgumentException;

/**
 * Prepare only the global Configure editor's fields before any configuration I/O.
 *
 * Input is a POST body, not a query/body merge. Values are validated without
 * object callbacks or scalar coercion. Partial updates preserve omitted fields;
 * unknown keys never become writable server configuration.
 *
 * @since 1.4.0
 */
final class ConfigureSettings
{
    /**
     * Validate the complete submission and return canonical configuration values.
     *
     * The CSRF field belongs to middleware and is not a setting. At least one
     * editor field is required. Enum/boolean spellings match native values and
     * HTML forms; lists remain comma-separated text at the request boundary.
     *
     * @param array<array-key,mixed> $payload Uncoerced POST body.
     * @return array<string,string|int|list<string>> Validated partial updates.
     * @throws InvalidArgumentException On any unknown key or invalid value.
     * @since 1.4.0
     */
    public static function validate(array $payload): array
    {
        $updates = [];
        foreach ($payload as $key => $value) {
            if ($key === '_token') { continue; }
            $updates[$key] = match ($key) {
                'meta_tags_mode' => in_array($value, ['replace', 'fill'], true) ? $value : self::invalid(),
                'manage_www' => in_array($value, [0, 1, 2, '0', '1', '2'], true) ? (int)$value : self::invalid(),
                'redirects_enabled', 'generate_sitemap' => in_array($value, [false, true, 0, 1, '0', '1'], true)
                    ? (int)$value : self::invalid(),
                'paginates_get' => self::name($value, 128),
                'noindex_get' => self::names($value, 128),
                'product_attribute_aliases' => self::names($value, 255),
                default => self::invalid(),
            };
        }
        if ($updates === []) { self::invalid(); }
        return $updates;
    }

    /**
     * Require an exact portable key without PHP query-name normalization or tag syntax.
     *
     * @param mixed $value One query key or product attribute alias, never coerced.
     * @param int $length Maximum ASCII byte length for this field.
     * @return string Literal key, retaining case and numeric-looking spellings.
     * @since 1.4.0
     */
    private static function name(mixed $value, int $length): string
    {
        if (!is_string($value) || strlen($value) > $length || !preg_match('/\A[A-Za-z0-9_-]+\z/', $value)) {
            self::invalid();
        }
        return $value;
    }

    /**
     * Normalize a bounded HTML comma-list without accepting arrays or hidden malformed items.
     *
     * ASCII spaces around items and empty separators are accepted; controls,
     * invalid UTF-8, unsupported identifiers and excessive input reject the whole
     * submission. Empty text clears the list. Deduplication retains first order.
     *
     * @param mixed $value Submitted comma-separated string.
     * @param int $length Maximum length of one key.
     * @return list<string> Unique validated names, including a literal numeric key 0.
     * @since 1.4.0
     */
    private static function names(mixed $value, int $length): array
    {
        if (!is_string($value) || strlen($value) > 32768 || preg_match('//u', $value) !== 1
            || preg_match('/[\x00-\x1f\x7f]/', $value)) { self::invalid(); }
        $parts = explode(',', $value);
        if (count($parts) > 128) { self::invalid(); }
        $result = [];
        foreach ($parts as $part) {
            $part = trim($part, ' ');
            if ($part !== '') { $result[$part] = self::name($part, $length); }
        }
        return array_values($result);
    }

    /** Fail without reflecting submitted data or invoking user-defined coercion. @since 1.4.0 */
    private static function invalid(): never { throw new InvalidArgumentException('Invalid global Configure submission.'); }
}
