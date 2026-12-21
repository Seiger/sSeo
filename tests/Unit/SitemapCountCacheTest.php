<?php

namespace Seiger\sSeo\Tests\Unit;

use Closure;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionProperty;
use Seiger\sSeo\Support\SitemapBudget;
use Seiger\sSeo\Support\SitemapFileWriter;
use Seiger\sSeo\Support\SitemapLimitExceeded;
use Seiger\sSeo\Support\SitemapReadException;
use Seiger\sSeo\Support\SitemapWriteException;
use Seiger\sSeo\Support\Sitemaper;
use Seiger\sSeo\Tests\Fixtures\Sitemap\Context;

require_once dirname(__DIR__) . '/Fixtures/SitemapContext.php';

/** Verify current root/child counts with real atomic publication, bounded reads and controlled cache races. @since 1.4.0 */
class SitemapCountCacheTest extends TestCase
{
    private string $root;
    private array $previous;
    private array $writes = [];
    private ?Closure $beforeWrite = null;

    /** Allocate owned sources and an array cache without CMS, network or application startup. @since 1.4.0 */
    protected function setUp(): void
    {
        $context = new ReflectionClass(Context::class);
        $runtime = new ReflectionProperty(Sitemaper::class, 'runtime');
        $this->previous = [Cache::getFacadeRoot(), $runtime->getValue(), $context->getStaticProperties()];
        foreach ($context->getDefaultProperties() as $key => $value) { $context->getProperty($key)->setValue(null, $value); }
        $runtime->setValue(null, []); FreshCountReader::$parsed = 0; FreshCountReader::$afterStage = null;
        $this->root = sys_get_temp_dir() . '/sseo-count-cache-' . bin2hex(random_bytes(12)); mkdir($this->root, 0700);
        Context::$directories = [$this->root];
        $store = new ArrayStore();
        $cache = $this->getMockBuilder(Repository::class)->setConstructorArgs([$store])->onlyMethods(['forever'])->getMock();
        $cache->method('forever')->willReturnCallback(function ($key, $record) use ($store) {
            if ($this->beforeWrite !== null) { $callback = $this->beforeWrite; $this->beforeWrite = null; $callback(); }
            $this->writes[] = [$key, $record]; return $store->forever($key, $record);
        });
        Cache::swap($cache);
    }

    /** Remove only owned entries and restore shared policies/cache even after failed assertions. @since 1.4.0 */
    protected function tearDown(): void
    {
        $entries = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($entries as $entry) { if ($entry->isDir() && !$entry->isLink()) { rmdir($entry->getPathname()); } else { unlink($entry->getPathname()); } }
        rmdir($this->root); Cache::swap($this->previous[0]);
        (new ReflectionProperty(Sitemaper::class, 'runtime'))->setValue(null, $this->previous[1]);
        foreach ($this->previous[2] as $key => $value) { (new ReflectionProperty(Context::class, $key))->setValue(null, $value); }
        FreshCountReader::$afterStage = null;
    }

    /** Both cache layers update a parent index after child publication, not registration or failed/superseded jobs. @since 1.4.0 */
    #[DataProvider('cacheLayers')]
    public function testPublishedChildRefreshesNestedIndex(bool $parser, bool $persistent): void
    {
        Context::$xmlReader = $parser;
        $a = $this->writer('a'); $b = $this->writer('b'); $file = $a->rootDestination();
        $a->publish($file, $this->urlset(1)); $b->publish($b->rootDestination(), $this->urlset(2));
        touch($file, 1700000000); $oldSize = filesize($file);
        $this->file('nested.xml', $this->index(['a/sitemap.xml', 'b/sitemap.xml', 'index.xml']));
        $index = $this->file('index.xml', $this->index(['nested.xml', 'a/sitemap.xml']));
        self::assertSame(3, FreshCountReader::count($index)); self::assertCount(2, $this->writes);
        $cache = $this->writes;
        $old = $a->begin($file); $new = $a->begin($file);
        self::assertFalse($a->publishGeneration($old, $this->urlset(3)));
        $a->failRename = true;
        try { $a->publishGeneration($new, $this->urlset(3)); self::fail('Expected rename failure'); }
        catch (SitemapWriteException) { self::assertSame($this->urlset(1), file_get_contents($file)); }
        self::assertSame(3, FreshCountReader::count($index)); self::assertSame($cache, $this->writes);
        $a->failRename = false; self::assertTrue($a->publishGeneration($new, $this->urlset(3)));
        touch($file, 1700000000); clearstatcache(true, $file);
        self::assertSame($oldSize, filesize($file)); self::assertSame(1700000000, filemtime($file));
        if ($persistent) { $this->clearRuntime(); }
        $parses = FreshCountReader::$parsed;
        self::assertSame(5, FreshCountReader::count($index));
        self::assertSame($parses + 3, FreshCountReader::$parsed, 'Only two indexes and the changed leaf need parsing.');
        $parses = FreshCountReader::$parsed;
        self::assertSame(5, FreshCountReader::count($index));
        self::assertSame($parses + 2, FreshCountReader::$parsed, 'Both unchanged leaf counts are reused, indexes stay live.');
        self::assertSame(3, FreshCountReader::count($file));
    }

    /** External in-place writes, gzip children and newly created/deleted/retargeted edges cannot reuse an aggregate count. @since 1.4.0 */
    #[DataProvider('parsers')]
    public function testExternalAndGzipTreeChanges(bool $parser): void
    {
        Context::$xmlReader = $parser;
        $leaf = $this->file('leaf.xml', $this->urlset(1)); touch($leaf, 1700000000);
        $this->file('part.xml.gz', gzencode($this->urlset(1)));
        $nested = $this->file('nested.xml.gz', gzencode($this->index(['leaf.xml', 'part.xml.gz', 'missing.xml'])));
        $index = $this->file('index.xml', $this->index(['nested.xml.gz']));
        self::assertSame(2, FreshCountReader::count($index));
        file_put_contents($leaf, $this->urlset(3)); touch($leaf, 1700000000);
        self::assertSame(4, FreshCountReader::count($index), 'Same inode/size/mtime still has a different XML version.');
        $this->file('missing.xml', $this->urlset(2)); self::assertSame(6, FreshCountReader::count($index));
        $this->file('part.xml.gz', gzencode($this->urlset(3))); self::assertSame(8, FreshCountReader::count($index));
        unlink($leaf); self::assertSame(5, FreshCountReader::count($index));
        file_put_contents($nested, gzencode($this->index(['missing.xml'])));
        self::assertSame(2, FreshCountReader::count($index));
    }

    /** A delayed old reader may overwrite a cache record, but its digest never matches newer bytes. @since 1.4.0 */
    #[DataProvider('cacheLayers')]
    public function testLateOldCacheWriteCannotResurrectOldCount(bool $parser, bool $persistent): void
    {
        Context::$xmlReader = $parser; $writer = $this->writer('site'); $file = $writer->rootDestination();
        $writer->publish($file, $this->urlset(1));
        $this->beforeWrite = function () use ($writer, $file): void {
            $writer->publish($file, $this->urlset(3)); self::assertSame(3, FreshCountReader::count($file));
        };
        self::assertSame(1, FreshCountReader::count($file), 'The already captured old snapshot may finish after publication.');
        self::assertSame(1, Cache::get($this->writes[0][0])['count'], 'The deterministic race deliberately leaves an old persistent record.');
        if ($persistent) { $this->clearRuntime(); }
        self::assertSame(3, FreshCountReader::count($file));
        self::assertSame(3, Cache::get($this->writes[0][0])['count']);
    }

    /** Fingerprinting and parsing use the same staged bytes across a concurrent atomic replacement. @since 1.4.0 */
    #[DataProvider('parsers')]
    public function testPublicationAfterStagingCannotPoisonVersion(bool $parser): void
    {
        Context::$xmlReader = $parser; $writer = $this->writer('site'); $file = $writer->rootDestination();
        $writer->publish($file, $this->urlset(1)); self::assertSame(1, FreshCountReader::count($file));
        FreshCountReader::$afterStage = function () use ($writer, $file): void { $writer->publish($file, $this->urlset(3)); };
        self::assertSame(1, FreshCountReader::count($file));
        self::assertSame(3, FreshCountReader::count($file));
    }

    /** Warm caches cannot bypass raw/inflated byte caps or the cooperative deadline. @since 1.4.0 */
    #[DataProvider('parsers')]
    public function testWarmCacheStillEnforcesBudgets(bool $parser): void
    {
        Context::$xmlReader = $parser; Context::$limits = ['max_bytes' => 1024, 'max_uncompressed_bytes' => 1024, 'max_time_ms' => 1];
        Context::$time = 0.0; $file = $this->file('leaf.xml', $this->urlset(1));
        self::assertSame(1, FreshCountReader::count($file)); $writes = $this->writes;
        file_put_contents($file, $this->urlset(1) . ' ');
        try { FreshCountReader::count($file); self::fail('Expected raw byte failure'); }
        catch (SitemapLimitExceeded $exception) { self::assertSame('max_bytes', $exception->limit); }
        self::assertSame($writes, $this->writes);
        file_put_contents($file, $this->urlset(1));
        $gzip = $this->file('leaf.xml.gz', gzencode($this->urlset(1))); self::assertSame(1, FreshCountReader::count($gzip));
        $writes = $this->writes; file_put_contents($gzip, gzencode($this->urlset(1) . ' '));
        try { FreshCountReader::count($gzip); self::fail('Expected inflated byte failure'); }
        catch (SitemapLimitExceeded $exception) { self::assertSame('max_uncompressed_bytes', $exception->limit); }
        self::assertSame($writes, $this->writes);
        Context::$time = 0.0; Context::$openTime = 0.002;
        try { FreshCountReader::count($file); self::fail('Expected deadline even with warm count'); }
        catch (SitemapLimitExceeded $exception) { self::assertSame('max_time_ms', $exception->limit); }
        self::assertSame($writes, $this->writes);
    }

    /** A changed good child is not cached when a later sibling is malformed; retry commits complete leaves. @since 1.4.0 */
    #[DataProvider('parsers')]
    public function testIncompleteTreeCannotCommitNewLeafCounts(bool $parser): void
    {
        Context::$xmlReader = $parser;
        $good = $this->file('good.xml', $this->urlset(1)); $bad = $this->file('bad.xml', $this->urlset(1));
        $index = $this->file('index.xml', $this->index(['good.xml', 'bad.xml']));
        self::assertSame(2, FreshCountReader::count($index)); $writes = $this->writes;
        file_put_contents($good, $this->urlset(3)); file_put_contents($bad, '<urlset><url>');
        try { FreshCountReader::count($index); self::fail('Expected incomplete traversal'); }
        catch (SitemapReadException) { self::assertSame($writes, $this->writes); }
        file_put_contents($bad, $this->urlset(2)); self::assertSame(5, FreshCountReader::count($index));
    }

    /** Invalid or legacy cache values cannot become trusted counts for current bytes. @since 1.4.0 */
    #[DataProvider('parsers')]
    public function testInvalidPersistentRecordsAreIgnored(bool $parser): void
    {
        Context::$xmlReader = $parser; $file = $this->file('leaf.xml', $this->urlset(1));
        self::assertSame(1, FreshCountReader::count($file)); [$key, $record] = $this->writes[0];
        foreach ([999, [], ['digest' => $record['digest'], 'count' => -1], ['digest' => $record['digest'], 'count' => '999'],
            ['digest' => 'wrong', 'count' => 999]] as $value) {
            Cache::getStore()->forever($key, $value); $this->clearRuntime();
            self::assertSame(1, FreshCountReader::count($file));
        }
    }

    /** @return iterable<string,array{bool,bool}> XMLReader/fallback against runtime and persistent-cache paths. @since 1.4.0 */
    public static function cacheLayers(): iterable
    {
        foreach ([true, false] as $parser) { foreach ([true, false] as $persistent) { yield "parser=$parser persistent=$persistent" => [$parser, $persistent]; } }
    }

    /** @return array<string,array{bool}> Native XMLReader and bounded fallback. @since 1.4.0 */
    public static function parsers(): array { return ['XMLReader' => [true], 'fallback' => [false]]; }

    /** Bind the real atomic writer to a private root; no global CMS constants are needed. @since 1.4.0 */
    private function writer(string $site): CachePublicationWriter
    {
        $base = $this->root . '/' . $site; mkdir($base, 0700);
        return new CachePublicationWriter($base, $this->root . '/storage');
    }

    /** Write a fixed owned fixture path. @since 1.4.0 */
    private function file(string $name, string $content): string
    {
        $file = $this->root . '/' . $name; file_put_contents($file, $content); return $file;
    }

    /** Produce different valid counts with identical byte lengths to defeat metadata-only freshness. @since 1.4.0 */
    private function urlset(int $count): string
    {
        $xml = '<urlset>' . str_repeat('<url><loc>https://example.test/</loc></url>', $count);
        return $xml . '<!--' . str_repeat(' ', 1024 - strlen($xml) - strlen('<!----></urlset>')) . '--></urlset>';
    }

    /** Produce a local index with literal loc references, never fetched page URLs. @since 1.4.0 */
    private function index(array $children): string
    {
        return '<sitemapindex>' . implode('', array_map(static fn(string $loc): string => '<sitemap><loc>' . $loc . '</loc></sitemap>', $children)) . '</sitemapindex>';
    }

    /** Model another process by discarding only the reader's runtime layer. @since 1.4.0 */
    private function clearRuntime(): void { (new ReflectionProperty(Sitemaper::class, 'runtime'))->setValue(null, []); }
}

/** Observe actual parsing and publish at a deterministic post-staging boundary. @since 1.4.0 */
class FreshCountReader extends Sitemaper
{
    public static int $parsed = 0;
    public static ?Closure $afterStage = null;
    /** Select the controlled parser without altering installed extensions. @since 1.4.0 */
    protected static function useXmlReader(): bool { return Context::$xmlReader; }
    /** Reuse the existing fake clock/open timing for budget regressions. @since 1.4.0 */
    protected static function now(): float { return Context::$time ?? parent::now(); }
    /** Charge controlled source-open time without changing the transport. @since 1.4.0 */
    protected static function openLocal(string $path)
    {
        if (Context::$time !== null) { Context::$time += Context::$openTime; }
        return parent::openLocal($path);
    }
    /** Trigger an atomic publication after staging, then hash only the owned snapshot. @since 1.4.0 */
    protected static function fingerprint($stream, SitemapBudget $budget): string
    {
        if (self::$afterStage !== null) { $callback = self::$afterStage; self::$afterStage = null; $callback(); }
        return parent::fingerprint($stream, $budget);
    }
    /** Count parser passes while preserving every production XML guard. @since 1.4.0 */
    protected static function parsedEntries($stream, SitemapBudget $budget): \Generator
    {
        self::$parsed++; yield from parent::parsedEntries($stream, $budget);
    }
}

/** Fail only rename, retaining actual staging, lock, generation and cleanup behavior. @since 1.4.0 */
class CachePublicationWriter extends SitemapFileWriter
{
    public bool $failRename = false;
    /** Keep the failed publication deterministic and local. @since 1.4.0 */
    protected function io(string $function, mixed ...$arguments): mixed
    {
        return $function === 'rename' && $this->failRename ? false : parent::io($function, ...$arguments);
    }
}
