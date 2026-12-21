<?php

namespace Seiger\sSeo\Support;

use InvalidArgumentException;

/**
 * Prepare Analytics POST fields from the server's registered-site context.
 *
 * Shape validation precedes ID parsing and any persistent effect. Partial updates
 * preserve omitted fields; malformed IDs remain a distinct form-error outcome.
 *
 * @since 1.4.0
 */
final class AnalyticsSettings
{
    /**
     * Validate every submitted field before parsing GTM/GA4 strings without coercion.
     *
     * Empty site context selects the existing unprefixed single-site fields. Only
     * the middleware-owned CSRF field is ignored. The returned input excludes it
     * and can safely refill the form without importing query or unknown values.
     * Invalid IDs block the entire save at the caller, including valid siblings.
     *
     * @param array<array-key,mixed> $payload POST body only.
     * @param list<mixed> $siteKeys Raw registered keys displayed by the multisite editor, or [].
     * @return array{updates:array<string,string>,invalid:list<string>,input:array<string,string>}
     * @throws InvalidArgumentException On malformed context, fields, types or empty submission.
     * @since 1.4.0
     */
    public static function validate(array $payload, array $siteKeys = []): array
    {
        if (!array_is_list($siteKeys)) { self::invalid(); }
        $fields = [];
        $seen = [];
        foreach ($siteKeys === [] ? [null] : $siteKeys as $site) {
            if ($siteKeys !== [] && (!is_string($site) || !preg_match('/\A[A-Za-z0-9_-]{1,255}\z/', $site)
                || isset($seen[$site]))) { self::invalid(); }
            if ($site !== null) { $seen[$site] = true; }
            foreach (['gtm_container_id' => 'gtm', 'ga4_measurement_id' => 'ga4'] as $suffix => $type) {
                $fields[($site === null ? '' : $site . '_') . $suffix] = [$type, $site];
            }
        }
        $input = [];
        foreach ($payload as $key => $value) {
            if ($key === '_token') { continue; }
            if (!is_string($key) || !isset($fields[$key]) || !is_string($value) || strlen($value) > 32768
                || preg_match('//u', $value) !== 1 || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $value)
                || substr_count($value, ',') >= 128) { self::invalid(); }
            $input[$key] = $value;
        }
        if ($input === []) { self::invalid(); }
        $updates = [];
        $invalid = [];
        foreach ($input as $key => $raw) {
            [$type, $site] = $fields[$key];
            $parsed = $type === 'gtm' ? AnalyticsIdParser::parseGtmStrict($raw) : AnalyticsIdParser::parseGa4Strict($raw);
            $updates[$key] = implode(', ', $parsed['valid']);
            foreach ($parsed['invalid'] as $token) { $invalid[] = $site === null ? $token : $site . ': ' . $token; }
        }
        return ['updates' => $updates, 'invalid' => array_values(array_unique($invalid)), 'input' => $input];
    }

    /** Refuse malformed values without exposing them in a fixed manager error. @since 1.4.0 */
    private static function invalid(): never { throw new InvalidArgumentException('Invalid Analytics submission or registered-site context.'); }
}
