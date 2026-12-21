<?php namespace Seiger\sSeo\Support;

use InvalidArgumentException;

/**
 * Define the global template editor's writable settings independently of POST.
 *
 * GET editor IDs and POST validation share the same fields, enabled resource
 * types and configured languages. A setting prefix alone never admits a key.
 *
 * @since 1.4.0
 */
final class TemplateSettings
{
    private const FIELDS = ['title', 'description', 'keywords'];

    /**
     * Normalize configured language identifiers without accepting request locales.
     *
     * Supports ISO-style locales with hyphens/underscores and the base sentinel.
     * Nineteen characters keep every generated key within the CMS's 50-byte name.
     * Invalid configuration contributes no writable fields rather than a fallback.
     *
     * @param array $languages Server-configured sLang values, or ['base'] without sLang.
     * @return list<string> Unique language identifiers in configuration order.
     * @since 1.4.0
     */
    public static function languages(array $languages): array
    {
        $result = [];
        foreach ($languages as $language) {
            if (is_string($language)) {
                $language = trim($language);
                if (preg_match('/\A[a-zA-Z][a-zA-Z0-9_-]{0,18}\z/', $language)) {
                    $result[$language] = $language;
                }
            }
        }
        return array_values($result);
    }

    /**
     * Enumerate exactly the keys exposed by the current manager template editor.
     *
     * Articles/custom resource types are not part of this editor. Disabled commerce
     * cannot acquire product/category settings through a crafted submission.
     *
     * @param array $languages Configured languages, validated again for safe key construction.
     * @param bool $commerce Whether the owning commerce feature is enabled.
     * @return list<string> Complete allowed setting names and CodeMirror IDs.
     * @since 1.4.0
     */
    public static function keys(array $languages, bool $commerce): array
    {
        $types = $commerce ? ['document', 'prodcat', 'product'] : ['document'];
        $keys = [];
        foreach (self::languages($languages) as $language) {
            foreach ($types as $type) {
                foreach (self::FIELDS as $field) {
                    $keys[] = "sseo_meta_{$field}_{$type}_{$language}";
                }
            }
        }
        return $keys;
    }

    /** Supply the editor's existing literal defaults only for absent rows; saved empty/null values remain empty. @since 1.4.0 */
    public static function defaults(array $keys): array
    {
        $defaults = [];
        foreach ($keys as $key) {
            $defaults[$key] = str_starts_with($key, 'sseo_meta_keywords_') ? '[*pagetitle*], [*longtitle*]' : '[*pagetitle*] - [(site_name)]';
        }
        return $defaults;
    }

    /** Compare browser newlines/NUL rendering and Core de-seeding without trimming or evaluating template text. @since 1.4.0 */
    public static function comparisonValue(string $value): string
    {
        return str_replace(["\r\n", "\r", "\0"], ["\n", "\n", "\u{FFFD}"], \removeSanitizeSeed($value));
    }

    /**
     * Validate the entire submission before any persistent or cache/config effect.
     *
     * Partial updates and empty strings are valid. Only the framework CSRF field
     * is ignored; unknown settings, nonstrings, bad UTF-8 and empty updates reject
     * the complete submission. Template syntax remains literal, not evaluated.
     *
     * @param array $payload POST body, never merged with query parameters.
     * @param list<string> $keys Server-generated allowlist for this editor.
     * @return array<string, string> Submitted allowed fields only.
     * @throws InvalidArgumentException For an invalid template submission.
     * @since 1.4.0
     */
    public static function validate(array $payload, array $keys): array
    {
        $allowed = array_fill_keys($keys, true);
        $updates = [];
        foreach ($payload as $key => $value) {
            if ($key === '_token') {
                continue;
            }
            if (!is_string($key) || !isset($allowed[$key]) || !is_string($value) || preg_match('//u', $value) !== 1) {
                throw new InvalidArgumentException('Invalid global SEO template submission.');
            }
            $updates[$key] = $value;
        }
        if ($updates === []) {
            throw new InvalidArgumentException('No global SEO template fields submitted.');
        }
        return $updates;
    }
}
