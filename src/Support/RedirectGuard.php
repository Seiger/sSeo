<?php namespace Seiger\sSeo\Support;

use EvolutionCMS\Core;
use Illuminate\Http\Request;
use Illuminate\Routing\RouteCollectionInterface;
use Illuminate\Support\Str;

/**
 * Decide whether a front-end request may be canonicalized with a 301 redirect.
 *
 * Only safe navigations (GET/HEAD) are redirected: a 301 turns POST/PUT/PATCH/DELETE
 * into a body-less GET, which breaks forms, webhooks and JSON-RPC endpoints (e.g. MCP).
 * Requests under API-like path prefixes are never redirected either. Resolve
 * case changes using the CMS alias map without dispatching or binding routes.
 */
class RedirectGuard
{
    public const REDIRECTABLE_METHODS = ['GET', 'HEAD'];

    /**
     * Files the CMS may answer itself (a sitemap, a beacon script served by a package route, a generated
     * image): their URL is final, so the friendly URL suffix is never appended to it.
     */
    public const FILE_EXTENSIONS = [
        'xml', 'txt', 'json', 'webmanifest',
        'js', 'mjs', 'css', 'map',
        'png', 'jpg', 'jpeg', 'gif', 'webp', 'avif', 'svg', 'ico',
        'woff', 'woff2', 'ttf', 'otf', 'eot',
        'pdf', 'csv', 'zip', 'gz', 'mp3', 'mp4', 'webm',
    ];

    /**
     * @param string $method HTTP method of the current request
     * @param string $requestUri Raw REQUEST_URI (path + optional query)
     * @param string $baseUrl Site base URL path, e.g. "/" or "/shop/"
     * @param array<int, mixed> $skipPrefixes Path prefixes excluded from redirects, e.g. ["api", "mcp"]
     */
    public static function shouldSkip(string $method, string $requestUri, string $baseUrl, array $skipPrefixes): bool
    {
        $method = strtoupper(trim($method));
        if ($method !== '' && !in_array($method, self::REDIRECTABLE_METHODS, true)) {
            return true;
        }

        return self::matchesPrefix(self::relativePath($requestUri, $baseUrl), $skipPrefixes);
    }

    /**
     * Match complete segments relative to the installation directory.
     *
     * @param array<int, mixed> $prefixes
     * @since 1.4.0
     */
    private static function matchesPrefix(string $requestPath, array $prefixes): bool
    {
        foreach (self::normalizePrefixes($prefixes) as $prefix) {
            if ($requestPath === $prefix || str_starts_with($requestPath, $prefix . '/')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Keep custom-route path/query intact while still allowing protocol and WWW redirects.
     *
     * OnLoadSettings precedes binding the CMS request. Check both hosts when
     * redirecting, without dispatch, middleware, request binding or mutation of the
     * registered Route instances. Fallback routes remain owned by the CMS parser.
     *
     * @param string $method Request method used for route selection.
     * @param string $requestUri Raw path/query to preserve, without URL reconstruction.
     * @param string $baseUrl Installation path stripped only as an exact raw prefix.
     * @param list<array{string, string}> $origins Trusted original/canonical scheme and authority pairs.
     * @param array<int, mixed> $prefixes Additional site-relative paths to preserve.
     * @param RouteCollectionInterface|null $routes Currently registered routes, including cached collections.
     * @return bool Whether path and query must remain byte-for-byte unchanged.
     * @since 1.4.0
     */
    public static function preserveUri(
        string $method,
        string $requestUri,
        string $baseUrl,
        array $origins,
        array $prefixes,
        ?RouteCollectionInterface $routes
    ): bool {
        $relative = self::relativePath($requestUri, $baseUrl);
        if (self::matchesPrefix(rawurldecode($relative), ['payment-callback', ...$prefixes])) {
            return true;
        }

        $path = explode('?', $requestUri, 2)[0];
        if ($path === '' || !str_starts_with($path, '/')) {
            return false;
        }
        $base = '/' . trim($baseUrl, '/');
        if ($base !== '/') {
            if ($path === $base) {
                $path = '/';
            } elseif (str_starts_with($path, $base . '/')) {
                $path = substr($path, strlen($base));
            }
        }
        $candidates = $routes?->get(strtoupper(trim($method))) ?? [];
        foreach ($origins as [$scheme, $host]) {
            $request = new Request(server: [
                'REQUEST_METHOD' => strtoupper(trim($method)),
                'REQUEST_URI' => $path,
                'HTTP_HOST' => $host,
                'HTTPS' => $scheme === 'https' ? 'on' : 'off',
            ]);
            foreach ($candidates as $route) {
                if ($route->isFallback) {
                    continue;
                }
                // Route::matches lazily compiles; do that on a clone, never shared state.
                $candidate = clone $route;
                if ($candidate->matches($request)) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * Correct a mistyped alias only when the CMS can identify a public destination.
     *
     * Use exact keys from the complete path map. A case-insensitive SQL lookup
     * can return a mixed-case alias for both spellings. Never infer a missing
     * source from a partial map or change the shared URL processor's virtualDir.
     * Only a plausible destination costs one published document lookup.
     *
     * @param Core $core CMS instance during OnLoadSettings.
     * @param string $path Normalized path including the friendly suffix, without a query.
     * @param string $baseUrl Installation directory, including its original case.
     * @param string $suffix Configured friendly URL suffix.
     * @return string|null Candidate for the caller's route check, or null to retain the case.
     * @since 1.4.1
     */
    public static function lowercaseDocumentPath(Core $core, string $path, string $baseUrl, string $suffix): ?string
    {
        if (!$core->getConfig('friendly_alias_urls', true) || $core->getConfig('full_aliaslisting', false)
            || $core->getConfig('aliaslistingfolder', false) || str_contains($path, '%')) {
            return null;
        }
        $base = rtrim($baseUrl, '/') . '/';
        if ($core->getConfig('check_sLang', false)) {
            // sLang may have already removed the locale from the CMS lookup key.
            $localized = rtrim((string)$core->getConfig('base_url', $base), '/') . '/';
            if (!str_starts_with($localized, $base)) {
                return null;
            }
            $base = $localized;
        }
        if (!str_starts_with($path, $base)) {
            return null;
        }
        $alias = substr($path, strlen($base));
        $prefix = (string)$core->getConfig('friendly_url_prefix', '');
        if (!str_starts_with($alias, $prefix) || !str_ends_with($alias, $suffix)) {
            return null;
        }
        $alias = substr($alias, strlen($prefix), $suffix === '' ? null : -strlen($suffix));
        $lower = Str::lower($alias);
        if ($alias === $lower || str_contains($lower, 'index.php') || str_contains($alias, '\\')) {
            return null;
        }

        $listing = $core->documentListing;
        $id = $listing[$lower] ?? null;
        if (!is_int($id) || $id <= 0 || (array_key_exists($alias, $listing) && $listing[$alias] !== $id)) {
            return null;
        }
        try {
            $document = $core->getDocument($id, 'id,alias,privateweb', 1, 0);
        } catch (\PDOException) {
            // An optional correction must not block dispatch when the lookup fails.
            return null;
        }
        if (($document['id'] ?? null) !== $id || ($document['privateweb'] ?? true)
            || ($document['alias'] ?? null) !== basename($lower)) {
            return null;
        }

        return $base . $prefix . $lower . $suffix;
    }

    /**
     * Remove tracking keys from a document query without decoding or rebuilding
     * other fields, including repeated keys, tokens and nested URLs.
     *
     * @since 1.4.0
     */
    public static function withoutTracking(string $query): string
    {
        $fields = explode('&', $query);
        foreach ($fields as $i => $field) {
            $key = urldecode(explode('=', $field, 2)[0]);
            if (in_array(strtolower(explode('[', $key, 2)[0]), ['srsltid', 'srsltiid'], true)) {
                unset($fields[$i]);
            }
        }

        return implode('&', $fields);
    }

    /**
     * Whether the friendly URL suffix belongs on this path: not on the domain root, a language root,
     * a path that already ends with it, or a file.
     *
     * @param string $path Request path without the query string, e.g. "/catalog/item"
     * @param string $suffix The friendly_url_suffix setting, e.g. "/" or ".html"
     * @param string $langIndex The current language root ("/en/"), or "" without sLang
     */
    public static function needsSuffix(string $path, string $suffix, string $langIndex = ''): bool
    {
        if ($path === '/' || $path === '' || trim($suffix) === '' || ($langIndex !== '' && $path === $langIndex)) {
            return false;
        }

        return !str_ends_with($path, $suffix)
            && !in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), self::FILE_EXTENSIONS, true);
    }

    /**
     * Request path relative to the site base URL, without surrounding slashes.
     */
    public static function relativePath(string $requestUri, string $baseUrl): string
    {
        // Not parse_url(): it reads "//api/x" as a host, and REQUEST_URI is always a path.
        $path = explode('#', explode('?', $requestUri, 2)[0], 2)[0];
        $path = (string)preg_replace('#/{2,}#', '/', $path);
        $base = '/' . trim($baseUrl, '/') . '/';

        if ($base !== '//' && str_starts_with($path . '/', $base)) {
            $path = substr($path, strlen($base) - 1);
        }

        return trim($path, '/');
    }

    /**
     * Collapse repeated slashes in the path of a REQUEST_URI, leaving the query string as sent.
     */
    public static function collapseSlashes(string $requestUri): string
    {
        $parts = explode('?', $requestUri, 2);
        $parts[0] = (string)preg_replace('#/{2,}#', '/', $parts[0]);

        return implode('?', $parts);
    }

    /**
     * @param array<int, mixed> $prefixes
     * @return string[]
     */
    public static function normalizePrefixes(array $prefixes): array
    {
        $normalized = [];
        foreach ($prefixes as $prefix) {
            if (!is_scalar($prefix)) {
                continue;
            }

            $prefix = trim((string)$prefix, " \t\n\r\0\x0B/");
            if ($prefix !== '') {
                $normalized[] = $prefix;
            }
        }

        return array_values(array_unique($normalized));
    }
}
