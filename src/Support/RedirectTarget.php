<?php

namespace Seiger\sSeo\Support;

/**
 * Validate stored redirect destinations before persistence and frontend delivery.
 *
 * Relative references stay local; absolute HTTP(S) URLs may use any valid origin.
 * This is a lexical policy, without DNS, requests, HTML decoding or URL probing.
 * Automatic canonical redirects and explicit canonical metadata have separate rules.
 *
 * @since 1.4.0
 */
final class RedirectTarget
{
    /**
     * Return an accepted reference without rewriting its path, query or fragment.
     *
     * Only surrounding ordinary spaces are removed. Raw controls/backslashes,
     * malformed percent escapes and one-layer percent-encoded C0/DEL are refused.
     * Absolute authority uses the shared strict origin parser and the Core's ASCII
     * URL contract; Unicode domains may be supplied in their punycode spelling.
     * No base URL or current Host is needed to allow an intentional external link.
     *
     * @param mixed $value Untrusted form value or a legacy database field.
     * @return string|null Valid destination, or a rule that must not be saved/emitted.
     * @since 1.4.0
     */
    public static function normalize(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $value = trim($value, ' ');
        if ($value === '' || preg_match('//u', $value) !== 1
            || preg_match('/[\x00-\x20\x7f\\\\<>"`{}|^]/', $value)
            || preg_match('/%(?![0-9a-f]{2})|%(?:0[0-9a-f]|1[0-9a-f]|7f)/i', $value)
            || str_starts_with($value, '//')) {
            return null;
        }
        if (preg_match('/\A[a-z][a-z0-9+.-]*:/i', $value)) {
            if (!preg_match('~\A(https?)://([^/?#]+)(.*)\z~i', $value, $parts)
                || TrustedOrigin::normalize($parts[1] . '://' . $parts[2]) === null
                || filter_var($value, FILTER_VALIDATE_URL) === false) {
                return null;
            }
        } else {
            // RFC relative-path references cannot put a colon in the first segment.
            $path = preg_split('~[/?#]~', $value, 2)[0];
            if (str_contains($path, ':') || parse_url($value) === false) {
                return null;
            }
        }
        return $value;
    }
}
