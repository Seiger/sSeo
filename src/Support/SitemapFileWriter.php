<?php

namespace Seiger\sSeo\Support;

use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Publish generated XML only to the configured root or one multisite sitemap.
 *
 * Candidate paths are matched lexically against configured/canonical anchors
 * before any candidate link can be resolved. The shared publisher then rejects
 * site/target/lock links and stages one complete replacement under a sidecar lock.
 * XML generation, crawl URL policy and resource authorization belong to callers.
 *
 * @since 1.4.0
 */
class SitemapFileWriter extends AtomicSeoFileWriter
{
    /**
     * Bind operator-owned roots and the existing directory creation mode.
     *
     * @param mixed $basePath CMS EVO_BASE_PATH, never a request-derived path.
     * @param mixed $storagePath CMS EVO_STORAGE_PATH for one-segment site keys.
     * @param mixed $directoryMode Raw new_folder_permissions; invalid values use 0755.
     * @since 1.4.0
     */
    public function __construct(private mixed $basePath, private mixed $storagePath, private mixed $directoryMode = null) {}

    /**
     * Resolve the fixed root sitemap without reading content or creating entries.
     *
     * @return string Canonical trusted destination, possibly not yet existing.
     * @throws InvalidArgumentException On unsafe syntax or linked/special targets.
     * @throws DirectoryCreationException On an obstructed root.
     * @since 1.4.0
     */
    public function rootDestination(): string { return $this->destination($this->basePath, 'sitemap.xml'); }

    /**
     * Require a real stored site key before selecting its storage directory.
     *
     * @param mixed $key One portable site segment, never null/root fallback.
     * @return string Canonical fixed sitemap below the storage root.
     * @throws InvalidArgumentException On malformed keys or unsafe paths.
     * @throws DirectoryCreationException On an obstructed directory.
     * @since 1.4.0
     */
    public function siteDestination(mixed $key): string
    {
        return $this->destination($this->storagePath, 'sitemap.xml', self::siteKey($key));
    }

    /**
     * Validate the public controller's path and publish its complete generated XML.
     *
     * Arbitrary third-party paths, wrappers and storage-root sitemap.xml are not
     * targets. Configured-root aliases and their canonical spellings are accepted;
     * intermediate candidate site symlinks never become trusted roots. Revalidate
     * again in the shared write protocol after directory creation and locking.
     *
     * @param string $file Absolute root sitemap or one-segment multisite sitemap.
     * @param string $xml Complete UTF-8 text already serialized by SitemapXml.
     * @return void After a single successful replacement.
     * @throws InvalidArgumentException On a target outside the two fixed layouts.
     * @throws DirectoryCreationException On directory creation/obstruction failure.
     * @throws SitemapWriteException On checked I/O failure, retaining old XML.
     * @since 1.4.0
     */
    public function publish(string $file, string $xml): void
    {
        if (str_ends_with($file, '/') || str_ends_with($file, '\\')) {
            throw new InvalidArgumentException('Sitemap target must be a file path.');
        }
        $candidate = $this->localPath($file);
        foreach ($this->anchors($this->basePath) as $anchor) {
            if ($this->samePath($candidate, rtrim($anchor, '/') . '/sitemap.xml')) {
                $this->write($this->basePath, 'sitemap.xml', $xml, null, $this->directoryMode);
                return;
            }
        }
        foreach ($this->anchors($this->storagePath) as $anchor) {
            $prefix = rtrim($anchor, '/') . '/';
            if (!$this->samePath(substr($candidate, 0, strlen($prefix)), $prefix)) { continue; }
            $relative = substr($candidate, strlen($prefix));
            if (!preg_match('~\A([^/]+)/sitemap\.xml\z~', $relative, $matches)) { continue; }
            $key = self::siteKey($matches[1]);
            $this->write($this->storagePath, 'sitemap.xml', $xml, $key, $this->directoryMode);
            return;
        }
        throw new InvalidArgumentException('Sitemap path is outside the configured root/site layouts.');
    }

    /**
     * Compare only trusted root aliases, without resolving a candidate's parent.
     *
     * @param mixed $root Explicit CMS root.
     * @return list<string> Lexical configured root and canonical operator anchor.
     * @since 1.4.0
     */
    private function anchors(mixed $root): array
    {
        return array_unique([$this->localPath($root), $this->localPath($this->canonicalRoot($root))]);
    }

    /** Compare native absolute paths, preserving case outside Windows. @since 1.4.0 */
    private function samePath(string $left, string $right): bool
    {
        return PHP_OS_FAMILY === 'Windows' ? strcasecmp($left, $right) === 0 : $left === $right;
    }

    /** @return list<string> Generated XML cannot overwrite robots or llms. @since 1.4.0 */
    protected function filenames(): array { return ['sitemap.xml']; }

    /**
     * Expose a sitemap-specific checked error while retaining native diagnostics.
     *
     * @param Throwable $cause Original I/O/protocol failure.
     * @return RuntimeException Exception propagated through generator/event callers.
     * @since 1.4.0
     */
    protected function writeFailure(Throwable $cause): RuntimeException
    {
        return new SitemapWriteException('Cannot publish sitemap XML.', 0, $cause);
    }
}
