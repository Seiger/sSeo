<?php

namespace Seiger\sSeo\Support;

use Illuminate\Http\Request;
use InvalidArgumentException;

/**
 * Keep resource-SEO form navigation inside the current origin's manager directory.
 *
 * Referer and session previous URL are candidates, never authority. The output is
 * always origin-relative, including fallback, so Host cannot enter Location.
 *
 * @since 1.4.0
 */
final class ManagerReturnTarget
{
    /**
     * Preserve a safe manager reference or fall back to its configured directory.
     *
     * Match back() precedence without running its request-root URL generator.
     * Absolute candidates additionally require the current effective origin to
     * match registered domains under the existing proxy/WWW trust policy. Missing
     * registrations still permit a root-relative candidate or the safe fallback.
     *
     * @param Request $request Session-bearing manager POST, without starting a session here.
     * @param mixed $managerUrl Core EVO_MANAGER_URL; only its validated directory is emitted.
     * @param array $registrations Operator-owned TrustedOrigin registrations.
     * @param int $www Existing package WWW matching policy.
     * @return string Origin-relative manager destination, never decoded as HTML.
     * @throws InvalidArgumentException If Core does not provide a safe manager directory.
     * @since 1.4.0
     */
    public static function resolve(Request $request, mixed $managerUrl, array $registrations, int $www = 0): string
    {
        $root = self::managerPath($managerUrl);
        $candidate = $request->headers->get('referer');
        if (!$candidate && $request->hasSession()) {
            $candidate = $request->session()->previousUrl();
        }
        if (!is_string($candidate) || RedirectTarget::normalize($candidate) !== $candidate) {
            return $root;
        }
        $relative = $candidate;
        if (!str_starts_with($candidate, '/')) {
            if (!preg_match('~\Ahttps?://[^/?#]+~i', $candidate, $prefix)) {
                return $root;
            }
            $origin = TrustedOrigin::normalize($prefix[0]);
            $trusted = TrustedOrigin::resolve($request->server->all(), $registrations, $www);
            if ($trusted === null || $origin !== $trusted['request_scheme'] . '://' . $trusted['request_authority']) {
                return $root;
            }
            $relative = substr($candidate, strlen($prefix[0]));
        }
        $path = parse_url($relative, PHP_URL_PATH);
        if (!self::safePath($path)
            || ($path !== rtrim($root, '/') && !str_starts_with($path, $root))) {
            return $root;
        }
        return $relative;
    }

    /**
     * Extract a bounded manager directory without trusting the configured URL host.
     *
     * @param mixed $url Core constant or an injected configuration fixture.
     * @return string Validated non-root directory with leading/trailing slash.
     * @throws InvalidArgumentException For malformed configuration, before the SEO write.
     * @since 1.4.0
     */
    private static function managerPath(mixed $url): string
    {
        $parts = is_string($url) && !preg_match('/[\x00-\x20\x7f\\\\]/', $url) ? parse_url($url) : false;
        $path = is_array($parts) ? ($parts['path'] ?? null) : null;
        $absolute = is_string($url) && preg_match('~\Ahttps?://[^/?#]+~i', $url, $prefix);
        if ($parts === false || isset($parts['query']) || isset($parts['fragment'])
            || isset($parts['user']) || isset($parts['pass'])
            || ($absolute ? TrustedOrigin::normalize($prefix[0]) === null
                : !is_string($url) || !str_starts_with($url, '/') || str_starts_with($url, '//') || isset($parts['host']))
            || !self::safePath($path) || $path === '/' || !str_ends_with($path, '/')) {
            throw new InvalidArgumentException('A valid Core manager directory is required for SEO form returns.');
        }
        return $path;
    }

    /**
     * Refuse browser/server path reinterpretations that could escape the directory.
     *
     * @param mixed $path Raw URL path only, without query or fragment.
     * @return bool Whether literal/encoded separators, controls and dot segments are safe.
     * @since 1.4.0
     */
    private static function safePath(mixed $path): bool
    {
        if (!is_string($path) || !str_starts_with($path, '/') || str_starts_with($path, '//')
            || preg_match('//u', $path) !== 1 || preg_match('/[\x00-\x20\x7f\\\\<>"`{}|^?#]/', $path)
            || preg_match('/%(?![0-9a-f]{2})|%(?:0[0-9a-f]|1[0-9a-f]|7f|2f|5c|25|3f|23)/i', $path)) {
            return false;
        }
        foreach (explode('/', rawurldecode($path)) as $segment) {
            if ($segment === '.' || $segment === '..') {
                return false;
            }
        }
        return true;
    }
}
