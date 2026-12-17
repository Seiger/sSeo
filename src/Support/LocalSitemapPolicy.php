<?php namespace Seiger\sSeo\Support;

/**
 * Authorize sitemap sources as existing regular files under trusted local directories.
 *
 * No URI/wrapper, network-share, working-directory or request-origin fallback is
 * available. Canonical containment applies equally to roots and index children.
 * Filesystem ownership must prevent concurrent path replacement; this is not an
 * OS sandbox against writable hardlinks, mounts or symlink races.
 *
 * @since 1.4.0
 */
final class LocalSitemapPolicy
{
    /** @var list<string> Canonical allowed directories, with normalized separators. */
    private array $directories = [];

    /**
     * Validate the entire server-side directory list; malformed entries deny all.
     *
     * Explicit roots must exist and be absolute local directories. Trusted directory
     * symlinks resolve to their canonical root; source symlinks cannot escape it.
     *
     * @param mixed $directories List of absolute local directory paths.
     * @since 1.4.0
     */
    public function __construct(mixed $directories)
    {
        if (!is_array($directories) || !array_is_list($directories)) {
            return;
        }
        $validated = [];
        foreach ($directories as $directory) {
            if (!is_string($directory) || !self::localPath($directory) || !self::absolute($directory)) {
                return;
            }
            clearstatcache(true, $directory);
            $canonical = realpath($directory);
            if ($canonical === false || !self::localPath($canonical) || !self::absolute($canonical) || !is_dir($canonical)) {
                return;
            }
            $validated[] = rtrim(str_replace('\\', '/', $canonical), '/');
        }
        $this->directories = array_values(array_unique($validated));
        sort($this->directories, SORT_STRING);
    }

    /**
     * Resolve a source without opening its contents or accepting any URI syntax.
     *
     * Roots must be absolute. Children may be relative to their validated index,
     * including traversal only when the final canonical file remains authorized.
     * Comparisons preserve case and require a directory separator boundary.
     *
     * @param string $source Raw root path or decoded index loc.
     * @param string|null $parent Canonical authorized index path for relative locs.
     * @return string|null Canonical regular readable file, or null before content I/O.
     * @since 1.4.0
     */
    public function resolve(string $source, ?string $parent = null): ?string
    {
        if ($this->directories === [] || !self::localPath($source)) {
            return null;
        }
        if (!self::absolute($source)) {
            if ($parent === null) {
                return null;
            }
            $source = dirname($parent) . DIRECTORY_SEPARATOR . $source;
        }
        clearstatcache(true, $source);
        $canonical = realpath($source);
        if ($canonical === false || !self::localPath($canonical) || !self::absolute($canonical)
            || !is_file($canonical) || !is_readable($canonical)) {
            return null;
        }
        $normalized = str_replace('\\', '/', $canonical);
        foreach ($this->directories as $directory) {
            if (str_starts_with($normalized, $directory . '/')) {
                return $canonical;
            }
        }
        return null;
    }

    /**
     * Separate cache entries for distinct trusted-directory configurations.
     *
     * @return string Stable identity of the canonical directory set, preserving case.
     * @since 1.4.0
     */
    public function fingerprint(): string
    {
        return hash('sha256', serialize($this->directories));
    }

    /**
     * Reject wrappers, URI components and network/device paths before filesystem probes.
     *
     * Windows accepts absolute drive paths; drive-relative syntax is always denied.
     * POSIX backslashes are rejected rather than treated as alternate separators.
     * Percent sequences remain literal filenames and are never URL-decoded.
     *
     * @param string $path Untrusted local-path candidate.
     * @return bool Whether the syntax permits further local metadata checks.
     * @since 1.4.0
     */
    private static function localPath(string $path): bool
    {
        if ($path === '' || preg_match('/[\x00-\x1F\x7F]/', $path) || strpbrk($path, '?#') !== false
            || str_starts_with($path, '//') || str_starts_with($path, '\\')) {
            return false;
        }
        if (PHP_OS_FAMILY === 'Windows' && preg_match('~\A[A-Za-z]:[/\\\\]~', $path)) {
            $path = substr($path, 2);
        }
        return !str_contains($path, ':') && (PHP_OS_FAMILY === 'Windows' || !str_contains($path, '\\'));
    }

    /**
     * Recognize absolute filesystem paths without consulting the working directory.
     *
     * @param string $path Syntax-checked local path.
     * @return bool Whether this host can treat the path as absolute.
     * @since 1.4.0
     */
    private static function absolute(string $path): bool
    {
        return PHP_OS_FAMILY === 'Windows'
            ? preg_match('~\A[A-Za-z]:[/\\\\]~', $path) === 1
            : str_starts_with($path, '/');
    }
}
