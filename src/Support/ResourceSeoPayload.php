<?php

namespace Seiger\sSeo\Support;

use Closure;
use InvalidArgumentException;
use JsonException;

/**
 * Validate a complete resource SEO submission independently of database columns.
 *
 * Identity, locales and registered sites come from explicit server context. All
 * groups are prepared before persistence; omitted fields remain partial updates.
 * JSON text stays encoded to preserve object keys, empty objects and large numbers.
 *
 * @since 1.4.0
 */
final class ResourceSeoPayload
{
    public const TEXT = ['meta_title' => 255, 'meta_description' => null, 'meta_keywords' => null,
        'canonical_url' => 255, 'og_title' => 255, 'og_description' => null, 'og_image' => 255,
        'og_type' => 50, 'twitter_card' => 50];
    public const JSON = ['structured_data', 'extra_meta'];
    public const ENUMS = ['robots' => ['', 'index,follow', 'index,nofollow', 'noindex,nofollow'],
        'changefreq' => ['always', 'hourly', 'daily', 'weekly', 'monthly', 'yearly', 'never']];

    /**
     * Prepare every allowed group without executing snippets, SQL or object coercion.
     *
     * @param mixed $data Envelope containing resource identity and language groups.
     * @param array $languages Server-configured locales (schema supports four characters).
     * @param string $default Default locale whose legacy base row may be reused.
     * @param array $domains Active registered site keys plus the default sentinel.
     * @param Closure(int,string):string $fallback Resolve an omitted site from server context.
     * @return list<array<string,mixed>> Validated partial rows with pinned identity.
     * @throws InvalidArgumentException For any malformed group, field or server context.
     * @since 1.4.0
     */
    public static function validate(mixed $data, array $languages, string $default, array $domains, Closure $fallback): array
    {
        if (!is_array($data) || !self::identifier($data['resource_id'] ?? null)) { self::invalid(); }
        $type = $data['resource_type'] ?? 'document';
        if (!is_string($type) || !in_array($type, ['document', 'product', 'article'], true)) { self::invalid(); }
        $locales = [];
        foreach ($languages as $language) {
            if (!is_string($language)) { self::invalid(); }
            $language = trim($language);
            if (!preg_match('/\A[a-zA-Z][a-zA-Z0-9_-]{0,3}\z/', $language)) { self::invalid(); }
            $locales[$language] = true;
        }
        if ($locales === [] || !isset($locales[$default])) { self::invalid(); }
        $locales['base'] = true;
        $sites = [];
        foreach ($domains as $domain) { $sites[self::domain($domain)] = true; }
        if (!isset($sites['default'])) { self::invalid(); }
        $topDomain = array_key_exists('domain_key', $data) ? self::registered($data['domain_key'], $sites) : null;
        $result = [];
        $used = [];
        $fallbackDomain = null;
        foreach ($data as $language => $group) {
            if (in_array($language, ['resource_id', 'resource_type', 'domain_key'], true)) { continue; }
            if (!is_string($language) || !isset($locales[$language]) || !is_array($group)) { self::invalid(); }
            $locale = $language === 'base' ? $default : $language;
            if (isset($used[$locale])) { self::invalid(); }
            $used[$locale] = true;
            $domain = array_key_exists('domain_key', $group) ? self::registered($group['domain_key'], $sites) : $topDomain;
            if ($topDomain !== null && $domain !== $topDomain) { self::invalid(); }
            $fields = [];
            foreach ($group as $field => $value) {
                // These identities are always overwritten by the enclosing server context.
                if (in_array($field, ['resource_id', 'resource_type', 'lang', 'domain_key'], true)) { continue; }
                if (array_key_exists($field, self::TEXT)) {
                    if (!self::text($value) || (self::TEXT[$field] !== null && mb_strlen($value, 'UTF-8') > self::TEXT[$field])
                        || (self::TEXT[$field] === null && strlen($value) > 16777215)) { self::invalid(); }
                    $fields[$field] = $value;
                } elseif (isset(self::ENUMS[$field])) {
                    if (!is_string($value) || !in_array($value, self::ENUMS[$field], true)) { self::invalid(); }
                    $fields[$field] = $value;
                } elseif (in_array($field, self::JSON, true)) {
                    $fields[$field] = self::json($value);
                } elseif ($field === 'exclude_from_sitemap') {
                    if (!in_array($value, [true, false, 0, 1, '0', '1'], true)) { self::invalid(); }
                    $fields[$field] = (int)(bool)$value;
                } elseif ($field === 'priority') {
                    if (is_int($value)) { $value = (string)$value; }
                    elseif (is_float($value) && is_finite($value)) { $value = json_encode($value, JSON_PRESERVE_ZERO_FRACTION); }
                    if (!is_string($value) || !preg_match('/\A(?:0(?:\.[0-9]0*)?|1(?:\.0+)?)\z/', $value)) { self::invalid(); }
                    [$whole, $fraction] = array_pad(explode('.', $value, 2), 2, '0');
                    $fields[$field] = $whole . '.' . $fraction[0];
                } elseif ($field === 'last_modified') {
                    $fields[$field] = self::date($value);
                } else { self::invalid(); }
            }
            if ($fields === []) { continue; }
            // All languages in the envelope belong to the same resource tree.
            $domain ??= $fallbackDomain ??= self::registered($fallback((int)$data['resource_id'], $type), $sites);
            $result[] = $fields + ['resource_id' => (int)$data['resource_id'], 'resource_type' => $type,
                'lang' => $locale, 'domain_key' => $domain];
        }
        return $result;
    }

    /** Validate canonical positive identifiers without float/boolean/overflow coercion. @since 1.4.0 */
    private static function identifier(mixed $id): bool
    {
        return (is_int($id) || (is_string($id) && preg_match('/\A[1-9][0-9]*\z/', $id)))
            && filter_var($id, FILTER_VALIDATE_INT) !== false && (int)$id > 0;
    }

    /** Preserve literal UTF-8 strings without NUL or non-text ASCII controls. @since 1.4.0 */
    private static function text(mixed $value): bool
    {
        return is_string($value) && preg_match('//u', $value) === 1 && !preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $value);
    }

    /** Validate one schema-sized portable key without converting a hostname into a site. @since 1.4.0 */
    public static function domain(mixed $value): string
    {
        try { return AtomicSeoFileWriter::siteKey($value); }
        catch (InvalidArgumentException) { self::invalid(); }
    }

    /** Require membership, not merely a syntactically plausible unregistered key. @since 1.4.0 */
    private static function registered(mixed $value, array $sites): string
    {
        $key = self::domain($value);
        if (!isset($sites[$key])) { self::invalid(); }
        return $key;
    }

    /**
     * Validate object/list JSON without decoding/re-encoding caller text or invoking objects.
     *
     * @param mixed $value JSON text or native arrays containing JSON primitives.
     * @return string Exact valid JSON text, or encoded native array; blank clears to [].
     * @throws InvalidArgumentException For malformed, scalar, deep or non-JSON input.
     * @since 1.4.0
     */
    private static function json(mixed $value): string
    {
        if (is_array($value)) {
            self::jsonArray($value, 0);
            try { return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION, 64); }
            catch (JsonException) { self::invalid(); }
        }
        if (!is_string($value)) { self::invalid(); }
        if (trim($value) === '') { return '[]'; }
        $start = ltrim($value, " \r\n\t")[0] ?? '';
        if (!in_array($start, ['{', '['], true) || !json_validate($value, 64)) { self::invalid(); }
        return $value;
    }

    /** Reject resources/objects/cycles/depth overflow before JSON encoding can call custom code. @since 1.4.0 */
    private static function jsonArray(array $value, int $depth): void
    {
        if ($depth >= 64) { self::invalid(); }
        foreach ($value as $entry) {
            if (is_array($entry)) { self::jsonArray($entry, $depth + 1); }
            elseif (!(is_null($entry) || is_string($entry) || is_int($entry) || is_bool($entry)
                || (is_float($entry) && is_finite($entry)))) { self::invalid(); }
        }
    }

    /** Accept an exact nullable database timestamp, without permissive date repair. @since 1.4.0 */
    private static function date(mixed $value): ?string
    {
        if ($value === null || $value === '') { return null; }
        if (!is_string($value) || !preg_match('/\A([0-9]{4})-([0-9]{2})-([0-9]{2}) ([0-9]{2}):([0-9]{2}):([0-9]{2})\z/', $value, $m)
            || (int)$m[1] === 0 || !checkdate((int)$m[2], (int)$m[3], (int)$m[1])
            || (int)$m[4] > 23 || (int)$m[5] > 59 || (int)$m[6] > 59) { self::invalid(); }
        return $value;
    }

    /** Keep validation diagnostics fixed and independent of submitted content. @since 1.4.0 */
    private static function invalid(): never { throw new InvalidArgumentException('Invalid resource SEO payload.'); }
}
