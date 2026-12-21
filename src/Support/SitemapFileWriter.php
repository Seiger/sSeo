<?php

namespace Seiger\sSeo\Support;

use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Publish generated XML sets only to the configured root or one multisite directory.
 *
 * Candidate paths are matched lexically against configured/canonical anchors
 * before any candidate link can be resolved. The shared publisher then rejects
 * site/target/lock links and stages one complete replacement under a sidecar lock.
 * Registered generations compare their stamp and replace XML under that same lock.
 * XML generation, crawl URL policy and resource authorization belong to callers.
 *
 * @since 1.4.0
 */
class SitemapFileWriter extends AtomicSeoFileWriter
{
    private const STAMP_PREFIX = "sseo-generation-v1:";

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
     * This direct API admits fresh work at publication time and invalidates pending
     * handles; it cannot infer when externally prepared XML was collected. Async
     * integrations must begin() before collection and use publishGeneration().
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
        [$root, $key] = $this->locate($file);
        $this->write($root, 'sitemap.xml', $xml, $key, $this->directoryMode);
    }

    /**
     * Register a new attempt before collecting resources, under the stable file lock.
     *
     * The sidecar stamp, not wall-clock time or process lifetime, defines ordering.
     * A successful registration invalidates every earlier token. It is never rolled
     * back after query, serialization, budget or publication failures.
     *
     * @param string $file Allowed root or one-segment site sitemap path.
     * @return SitemapGeneration Immutable handle for later fenced publication.
     * @throws SitemapWriteException On coordination I/O failure; XML stays untouched.
     * @since 1.4.0
     */
    public function begin(string $file): SitemapGeneration
    {
        [$root, $key] = $this->locate($file);
        return $this->withFileLock($root, 'sitemap.xml', $key, $this->directoryMode,
            function (string $path, $lock): SitemapGeneration { return new SitemapGeneration($path, $this->rotateStamp($lock)); });
    }

    /**
     * Replace XML only when this attempt is still the latest successfully registered.
     *
     * Check and rename share the same lock, so registration cannot slip between
     * them. Superseded work returns false without staging/replacing XML. Empty or
     * damaged coordination data fails closed; a new begin() can repair it safely.
     *
     * @param SitemapGeneration $generation Handle obtained before resource collection.
     * @param string $xml Complete validated/budgeted UTF-8 XML.
     * @return bool True when published, false when superseded by another attempt.
     * @throws SitemapWriteException On coordination or file publication failure.
     * @since 1.4.0
     */
    public function publishGeneration(SitemapGeneration $generation, string $xml): bool
    {
        if (!self::accepts($xml)) { throw new InvalidArgumentException('Invalid sitemap XML text.'); }
        [$root, $key] = $this->locate($generation->file);
        return $this->withFileLock($root, 'sitemap.xml', $key, $this->directoryMode,
            function (string $path, $lock) use ($generation, $xml): bool {
                if (!$this->matchesGeneration($path, $lock, $generation)) { return false; }
                $this->replaceLocked($path, $xml);
                return true;
            });
    }

    /**
     * Publish one bounded urlset or an immutable part set under the existing root fence.
     *
     * Caller owns the document and closes it on success, failure or superseded work.
     * Direct documents rotate the stamp only after final budget validation. No live
     * file is touched until every chunk has been copied, flushed and synced. Parts
     * are written first; the index is replaced last. Failure removes only newly
     * published parts. Older complete sets remain for readers holding old indexes.
     *
     * @param string $file Configured root or one registered site sitemap.
     * @param SitemapDocument $document Serialized entries in an owned temporary file.
     * @param SitemapGeneration|null $generation Handle registered before resource reads.
     * @param string|null $publicBase Authorized HTTP(S) directory URL, required only for a multi-part set.
     * @return bool True after replacement; false for a superseded registered attempt.
     * @since 1.4.0
     */
    public function publishDocument(string $file, SitemapDocument $document, ?SitemapGeneration $generation = null, ?string $publicBase = null): bool
    {
        $document->validate();
        $names = [];
        $index = null;
        if ($document->partCount() > 1) {
            $token = $this->partToken();
            for ($part = 1; $part <= $document->partCount(); $part++) { $names[] = 'sitemap-' . $token . '-' . $part . '.xml'; }
            $index = SitemapParts::index($names, $publicBase ?? '');
        }
        [$root, $key] = $this->locate($file);
        return $this->withFileLock($root, 'sitemap.xml', $key, $this->directoryMode,
            function (string $path, $lock) use ($document, $generation, $root, $key, $names, $index): bool {
                if ($generation === null) { $this->beforeReplace($path, $lock); }
                elseif (!$this->matchesGeneration($path, $lock, $generation)) { return false; }
                $created = [];
                $published = false;
                try {
                    foreach ($names as $part => $name) {
                        $target = $this->destination($root, $name, $key);
                        if (file_exists($target) || is_link($target)) { throw new RuntimeException('Sitemap part already exists.'); }
                        $this->replaceChunksLocked($target, $document->chunks($part));
                        $created[] = $target;
                    }
                    if ($index === null) { $this->replaceChunksLocked($path, $document->chunks()); }
                    else { $this->replaceChunksLocked($path, [$index]); }
                    $published = true;
                    return true;
                } finally {
                    // Old generations are intentionally retained for readers holding an old index.
                    if (!$published) {
                        foreach ($created as $target) {
                            try {
                                if (!$this->io('unlink', $target)) { throw new RuntimeException('Cannot remove unpublished sitemap part.'); }
                            } catch (Throwable $cleanup) { error_log('sSeo unpublished sitemap cleanup failed: ' . $cleanup->getMessage()); }
                        }
                    }
                }
            });
    }

    /**
     * Select an existing public index/part under the current site's fixed layout.
     *
     * Root fallback is used only when the site has no own sitemap.xml. A missing
     * site part never falls back to another site's root part. No directory or lock
     * is created while serving; links/special files fail the shared path policy.
     *
     * @since 1.4.0
     */
    public function publicPath(string $name, mixed $siteKey = null): ?string
    {
        if (!$this->allowsFilename($name)) { return null; }
        $root = $this->basePath; $key = null;
        if ($siteKey !== null) {
            $siteIndex = $this->siteDestination($siteKey);
            if (is_file($siteIndex)) { $root = $this->storagePath; $key = $siteKey; }
        }
        $path = $this->destination($root, $name, $key);
        return is_file($path) && is_readable($path) ? $path : null;
    }

    /** Admit only immutable literal part basenames in addition to the fixed index name. @since 1.4.0 */
    protected function allowsFilename(string $filename): bool
    {
        return $filename === 'sitemap.xml' || SitemapParts::isName($filename);
    }

    /** Generate a fresh immutable namespace for this publication attempt, independently of wall-clock time. @since 1.4.0 */
    protected function partToken(): string { return bin2hex(random_bytes(16)); }

    /** Check an admitted handle against the locked fixed target and durable current stamp. @since 1.4.0 */
    private function matchesGeneration(string $path, $lock, SitemapGeneration $generation): bool
    {
        if (!$this->samePath($path, $generation->file)) { throw new InvalidArgumentException('Sitemap generation target changed.'); }
        if (!$this->generationIo('rewind', $lock)) { throw new RuntimeException('Cannot read sitemap generation state.'); }
        $state = $this->generationIo('stream_get_contents', $lock, 128);
        if (!is_string($state) || !preg_match('/\Asseo-generation-v1:([0-9a-f]{64})\n\z/', $state, $matches)) {
            throw new RuntimeException('Invalid sitemap generation state.');
        }
        return $matches[1] === $generation->stamp;
    }

    /** Treat direct prepared-XML writes as new attempts under the publication lock. @since 1.4.0 */
    protected function beforeReplace(string $path, $lock): void { $this->rotateStamp($lock); }

    /**
     * Store one fixed-size stamp on the locked inode without replacing the sidecar.
     *
     * Short writes, truncation, flush and sync are checked before admitting a token.
     * A failed registration can invalidate older tokens but never modifies XML;
     * no new generation is admitted until every operation succeeds.
     *
     * @param resource $lock Stable sidecar held exclusively by this process.
     * @return string Newly registered opaque stamp.
     * @since 1.4.0
     */
    private function rotateStamp($lock): string
    {
        $stamp = bin2hex(random_bytes(32));
        $state = self::STAMP_PREFIX . $stamp . "\n";
        if (!$this->generationIo('rewind', $lock)) { throw new RuntimeException('Cannot rewind sitemap generation state.'); }
        for ($offset = 0, $length = strlen($state); $offset < $length; $offset += $written) {
            $part = substr($state, $offset);
            $written = $this->generationIo('fwrite', $lock, $part);
            if (!is_int($written) || $written <= 0 || $written > strlen($part)) { throw new RuntimeException('Incomplete sitemap generation registration.'); }
        }
        if (!$this->generationIo('ftruncate', $lock, strlen($state)) || !$this->generationIo('fflush', $lock)
            || !$this->generationIo('fsync', $lock)) { throw new RuntimeException('Cannot persist sitemap generation registration.'); }
        return $stamp;
    }

    /**
     * Keep metadata failures injectable separately from existing XML transport seams.
     *
     * @param string $function Fixed native coordination function.
     * @param mixed ...$arguments Native arguments.
     * @return mixed Native result checked by the coordination protocol.
     * @since 1.4.0
     */
    protected function generationIo(string $function, mixed ...$arguments): mixed { return parent::io($function, ...$arguments); }

    /** Resolve a caller path to its trusted configured root and optional site key. @since 1.4.0 */
    private function locate(string $file): array
    {
        if (str_ends_with($file, '/') || str_ends_with($file, '\\')) { throw new InvalidArgumentException('Sitemap target must be a file path.'); }
        $candidate = $this->localPath($file);
        foreach ($this->anchors($this->basePath) as $anchor) {
            if ($this->samePath($candidate, rtrim($anchor, '/') . '/sitemap.xml')) { return [$this->basePath, null]; }
        }
        foreach ($this->anchors($this->storagePath) as $anchor) {
            $prefix = rtrim($anchor, '/') . '/';
            if (!$this->samePath(substr($candidate, 0, strlen($prefix)), $prefix)) { continue; }
            $relative = substr($candidate, strlen($prefix));
            if (!preg_match('~\A([^/]+)/sitemap\.xml\z~', $relative, $matches)) { continue; }
            return [$this->storagePath, self::siteKey($matches[1])];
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
