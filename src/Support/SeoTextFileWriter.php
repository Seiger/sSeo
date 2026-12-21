<?php

namespace Seiger\sSeo\Support;

use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Keep robots/llms content, path and exception contracts on the shared publisher.
 *
 * The inherited transport validates UTF-8 text and trusted local roots, then
 * performs checked per-file publication. Manager edits additionally compare a
 * captured state version under the target/fallback locks before replacement.
 * Sitemap filenames remain unavailable.
 *
 * @since 1.4.0
 */
class SeoTextFileWriter extends AtomicSeoFileWriter
{
    /** Recognize only the exact editor-state token shape, without scalar coercion. @since 1.4.0 */
    public static function isVersion(mixed $version): bool
    {
        return is_string($version) && preg_match('/\Asseo-text-v1:[0-9a-f]{64}\z/', $version) === 1;
    }

    /**
     * Capture display bytes and their version together, without creating a lock/directory.
     *
     * Target existence and the selected source path/bytes distinguish absent,
     * empty, root-fallback and sample states. A view must display these captured
     * bytes rather than reopening the file after calculating its version.
     *
     * @param mixed $root Trusted target root.
     * @param string $filename robots.txt or llms.txt.
     * @param mixed $siteKey Optional stored site segment.
     * @param mixed $baseRoot Trusted CMS base used for root/sample fallback.
     * @return array{target:string,path:string,content:string,version:string}
     * @since 1.4.0
     */
    public function snapshot(mixed $root, string $filename, mixed $siteKey = null, mixed $baseRoot = null): array
    {
        $target = $this->destination($root, $filename, $siteKey);
        $exists = is_file($target);
        $path = $exists ? $target : '';
        if ($path === '' && $siteKey !== null && $baseRoot !== null) {
            $fallback = $this->destination($baseRoot, $filename);
            if (is_file($fallback)) { $path = $fallback; }
        }
        $source = $path;
        if ($source === '' && $filename === 'robots.txt') {
            $sampleRoot = $this->canonicalRoot($baseRoot ?? $root);
            $sample = rtrim($sampleRoot, '/\\') . DIRECTORY_SEPARATOR . 'sample-robots.txt';
            clearstatcache(true, $sample);
            if (is_link($sample) || (file_exists($sample) && !is_file($sample))) { throw new InvalidArgumentException('Invalid robots sample path.'); }
            if (is_file($sample)) { $source = $sample; }
        }
        try {
            $content = $source === '' ? '' : $this->io('file_get_contents', $source);
            if (!is_string($content)) { throw new RuntimeException('Cannot read SEO text snapshot.'); }
        } catch (Throwable $exception) { throw $this->writeFailure($exception); }
        $identity = PHP_OS_FAMILY === 'Windows' ? strtolower($target) : $target;
        $version = 'sseo-text-v1:' . hash('sha256', serialize([$identity, $exists, $source, $content]));
        return compact('target', 'path', 'content', 'version');
    }

    /**
     * Compare the captured editor state and replace under the same stable target lock.
     *
     * Missing site targets acquire the root fallback lock first, then their own
     * lock; existing targets need only their own lock. No path acquires the root
     * lock while already holding a site lock. Cooperating root writers therefore
     * cannot change fallback bytes between comparison and first site publication.
     * Unconditional write() remains available to trusted PHP integrations.
     *
     * @param mixed $expected Exact token returned by snapshot(), never a force flag.
     * @throws SeoTextConflictException If the submitted version no longer matches.
     * @since 1.4.0
     */
    public function writeIfVersion(mixed $root, string $filename, mixed $content, mixed $expected, mixed $siteKey = null, mixed $directoryMode = null, mixed $baseRoot = null): void
    {
        if (!self::accepts($content)) { throw new InvalidArgumentException('Invalid SEO file content.'); }
        if (!self::isVersion($expected)) { throw new SeoTextConflictException('Missing or invalid SEO text version.'); }
        $target = $this->destination($root, $filename, $siteKey);
        $publish = function () use ($root, $filename, $content, $expected, $siteKey, $directoryMode, $baseRoot): void {
            $this->withFileLock($root, $filename, $siteKey, $directoryMode,
                function (string $path) use ($root, $filename, $content, $expected, $siteKey, $baseRoot): void {
                    $current = $this->snapshot($root, $filename, $siteKey, $baseRoot);
                    if ($current['version'] !== $expected) { throw new SeoTextConflictException('SEO text changed since the editor was opened.'); }
                    $this->replaceLocked($path, $content);
                });
        };
        if ($siteKey !== null && $baseRoot !== null && !is_file($target)) {
            $this->withFileLock($baseRoot, $filename, null, $directoryMode, static function () use ($publish): void { $publish(); });
        } else { $publish(); }
    }

    /** @return list<string> The two existing public text editors only. @since 1.4.0 */
    protected function filenames(): array { return ['robots.txt', 'llms.txt']; }

    /**
     * Retain the existing manager catch/flash contract for native write failures.
     *
     * @param Throwable $cause Original publication diagnostic.
     * @return RuntimeException Text-specific exception retaining its cause.
     * @since 1.4.0
     */
    protected function writeFailure(Throwable $cause): RuntimeException
    {
        if ($cause instanceof SeoTextWriteException) { return $cause; }
        return new SeoTextWriteException('Cannot save SEO text file.', 0, $cause);
    }
}
