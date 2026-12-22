<?php

namespace Seiger\sSeo\Support;

use Symfony\Component\HttpFoundation\Request;

/**
 * Keep automatic canonical origins registered while honoring explicit HTTP(S) canonicals.
 *
 * Request authority selects a registration but never seeds trust. Explicit SEO/TV
 * canonicals may name any valid HTTP(S) origin; generated links cannot grant origin
 * authority. No DNS, global configuration mutation or response emission occurs.
 *
 * @since 1.4.0
 */
final class CanonicalUrl
{
    /**
     * Select a site origin using the shared redirect registrations and WWW policy.
     *
     * Backend resource URL hooks may identify a different registered site. Without
     * that resource context, backend preview needs one unambiguous registration;
     * the manager Host alone cannot select another resource's site. Frontend
     * requests select a registration under existing proxy trust.
     *
     * @param Request $request Current bound request, with existing global proxy trust.
     * @param array $registrations Operator-owned origins from TrustedOrigin::configured.
     * @param int $www Existing WWW policy.
     * @param bool $backend Whether resource-owning backend URL hooks may select a site.
     * @param string $generated CMS-generated resource URL, never an explicit SEO target.
     * @return string|null Trusted site origin, or no automatic canonical.
     * @since 1.4.0
     */
    public static function ownOrigin(Request $request, array $registrations, int $www, bool $backend, string $generated): ?string
    {
        $origins = [];
        foreach ($registrations as $registration) {
            if (($origin = TrustedOrigin::normalize($registration, $www)) !== null) {
                $origins[$origin] = true;
            }
        }
        if ($backend) {
            $parts = self::reference($generated);
            $candidate = $parts !== null && $parts['origin'] !== null ? TrustedOrigin::normalize($parts['origin'], $www) : null;
            if ($candidate !== null && isset($origins[$candidate])) {
                return $candidate;
            }
            return count($origins) === 1 ? array_key_first($origins) : null;
        }
        $resolved = TrustedOrigin::resolve($request->server->all(), $registrations, $www);
        if ($resolved !== null) {
            return $resolved['origin'];
        }
        return null;
    }

    /**
     * Resolve raw path/query against a trusted origin, or honor an explicit absolute URL.
     *
     * Root-relative paths stay origin-root-relative; other relative paths use the
     * installation base. Only explicit fields may retain a different origin.
     * Fragments are omitted, authority spelling is normalized, and path/query case,
     * percent sequences, repeated query pairs and plus signs are preserved.
     *
     * @param mixed $value Raw caller URL, never HTML-decoded or string-coerced.
     * @param string|null $origin Registered site origin for automatic/relative values.
     * @param mixed $base Installation base path, not request-derived site_url.
     * @param bool $explicit Whether the source is an explicit SEO/document/TV canonical.
     * @return string|null Absolute canonical or invalid/untrusted input.
     * @since 1.4.0
     */
    public static function resolve(mixed $value, ?string $origin, mixed $base, bool $explicit): ?string
    {
        $parts = self::reference($value);
        if ($parts === null) {
            return null;
        }
        if ($explicit && $parts['origin'] !== null) {
            return $parts['origin'] . ($parts['path'] === '' ? '/' : $parts['path']) . $parts['query'];
        }
        $origin = TrustedOrigin::normalize($origin);
        $base = self::basePath($base);
        if ($origin === null || $base === null) {
            return null;
        }
        $path = $parts['path'];
        if ($parts['origin'] !== null) {
            $path = $path === '' ? '/' : $path;
        } elseif (!str_starts_with($path, '/')) {
            $path = $base . $path;
        }
        return $origin . $path . $parts['query'];
    }

    /**
     * Apply an automatic language prefix only at the installation boundary, once.
     *
     * Explicit canonicals bypass this method so intentional cross-language/domain
     * targets remain intact. Inner matching path segments and query text are untouched.
     *
     * @param string $url Validated automatic canonical on the registered origin.
     * @param string|null $origin Registered site origin.
     * @param mixed $base Installation base path.
     * @param string|null $language Selected visible language, or none.
     * @return string Canonical with at most one boundary language prefix.
     * @since 1.4.0
     */
    public static function language(string $url, ?string $origin, mixed $base, ?string $language): string
    {
        $base = self::basePath($base);
        if ($origin === null || $base === null || $language === null || !preg_match('/\A[a-z0-9]+(?:[-_][a-z0-9]+)*\z/i', $language)
            || !str_starts_with($url, $origin . '/')) {
            return $url;
        }
        [$path, $query] = array_pad(explode('?', substr($url, strlen($origin)), 2), 2, null);
        if (!str_starts_with($path, $base)) {
            return $url;
        }
        $relative = substr($path, strlen($base));
        if ($relative !== $language && !str_starts_with($relative, $language . '/')) {
            $path = $base . $language . '/' . $relative;
        }
        return $origin . $path . ($query === null ? '' : '?' . $query);
    }

    /**
     * Parse an HTTP(S) or local reference without browser-ambiguous authority repairs.
     *
     * Protocol-relative, credentials, controls, backslashes, malformed UTF-8 and
     * non-HTTP schemes are refused. Outer ordinary spaces from editor fields are trimmed.
     *
     * @param mixed $value Raw URL field.
     * @return array{origin: ?string, path: string, query: string}|null Valid lexical components.
     * @since 1.4.0
     */
    public static function reference(mixed $value): ?array
    {
        if (!is_string($value)) {
            return null;
        }
        $value = trim($value, ' ');
        if ($value === '' || preg_match('/[\x00-\x20\x7f\\\\]/', $value) || preg_match('//u', $value) !== 1 || str_starts_with($value, '//')) {
            return null;
        }
        $origin = null;
        if (preg_match('/\A[a-z][a-z0-9+.-]*:/i', $value)) {
            if (!preg_match('~\A(https?)://([^/?#]+)(.*)\z~i', $value, $matches)
                || ($origin = TrustedOrigin::normalize($matches[1] . '://' . $matches[2])) === null) {
                return null;
            }
            $value = $matches[3];
        }
        $value = explode('#', $value, 2)[0];
        if ($origin === null && $value === '') {
            return null;
        }
        [$path, $query] = array_pad(explode('?', $value, 2), 2, null);
        return ['origin' => $origin, 'path' => $path, 'query' => $query === null ? '' : '?' . $query];
    }

    /**
     * Accept a local installation prefix, without changing an ambient CMS setting.
     *
     * @param mixed $base Configured/constant base path only.
     * @return string|null Canonical leading/trailing slash prefix, or invalid config.
     * @since 1.4.0
     */
    private static function basePath(mixed $base): ?string
    {
        if (!is_string($base) || !str_starts_with($base, '/') || str_starts_with($base, '//') || preg_match('/[\x00-\x20\x7f?#\\\\]/', $base)) {
            return null;
        }
        return rtrim($base, '/') . '/';
    }
}
