<?php

namespace Seiger\sSeo\Tests\Unit;

use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Filesystem\Filesystem;
use Illuminate\View\Compilers\BladeCompiler;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;
use Seiger\sSeo\Controllers\sSeoController;
use Seiger\sSeo\Support\SitemapBudget;
use Seiger\sSeo\Support\Sitemaper;
use Seiger\sSeo\Support\SitemapInput;
use Seiger\sSeo\Support\SitemapLimitExceeded;
use Seiger\sSeo\Support\SitemapReadException;
use Seiger\sSeo\Tests\Fixtures\Sitemap\Context;
use Seiger\sSeo\Tests\Fixtures\Sitemap\Probe;

require_once dirname(__DIR__) . '/Fixtures/SitemapContext.php';

/**
 * Exercise real bounded staging/parsing and cache writes on tiny local fixtures.
 *
 * All limits apply across the actual recursive reader. A fake monotonic clock
 * models elapsed I/O and consumer time without sleeps, network or CMS startup.
 *
 * @since 1.4.0
 */
class SitemapBudgetTest extends TestCase
{
    private string $root;
    private array $files = [];
    private array $writes = [];
    private array $previous;

    /**
     * Isolate static state and record complete leaf counts with validated content versions.
     *
     * @since 1.4.0
     */
    protected function setUp(): void
    {
        $reflection = new ReflectionClass(Context::class);
        $runtime = new ReflectionProperty(Sitemaper::class, 'runtime');
        $this->previous = [Cache::getFacadeRoot(), $runtime->getValue(), $reflection->getStaticProperties()];
        foreach ($reflection->getDefaultProperties() as $key => $value) { $reflection->getProperty($key)->setValue(null, $value); }
        $runtime->setValue(null, []);
        $store = new ArrayStore();
        $cache = $this->getMockBuilder(Repository::class)->setConstructorArgs([$store])->onlyMethods(['forever'])->getMock();
        $cache->method('forever')->willReturnCallback(function ($key, $value) use ($store) {
            self::assertSame(['digest', 'count'], array_keys($value));
            self::assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', $value['digest']);
            self::assertIsInt($value['count']);
            $this->writes[] = $value['count'];
            return $store->forever($key, $value);
        });
        Cache::swap($cache);
        $temporary = tempnam(sys_get_temp_dir(), 'sseo-sitemap-budget-');
        self::assertNotFalse($temporary);
        unlink($temporary);
        $this->root = $temporary;
        mkdir($this->root);
        Context::$directories = [$this->root];
    }

    /**
     * Remove only tracked fixtures and restore prior parser/config/cache state.
     *
     * @since 1.4.0
     */
    protected function tearDown(): void
    {
        foreach ($this->files as $path) { if (is_file($path)) { unlink($path); } }
        rmdir($this->root);
        Cache::swap($this->previous[0]);
        (new ReflectionProperty(Sitemaper::class, 'runtime'))->setValue(null, $this->previous[1]);
        foreach ($this->previous[2] as $key => $value) {
            (new ReflectionProperty(Context::class, $key))->setValue(null, $value);
        }
    }

    /**
     * Stop before opening a unique source beyond a root-zero depth or shared file cap.
     *
     * @param bool $xmlReader Parser selection.
     * @param string $limit Limit under test.
     * @since 1.4.0
     */
    #[DataProvider('structuralLimits')]
    public function testDepthAndFilesAbortWithoutCache(bool $xmlReader, string $limit): void
    {
        Context::$xmlReader = $xmlReader;
        $first = $this->file('first.xml', $this->urlset('first'));
        $this->file('second.xml', $this->urlset('second'));
        $index = $this->file('index.xml', $this->index(['first.xml', 'second.xml']));
        Context::$limits = [$limit => $limit === 'max_depth' ? 0 : 2];
        for ($attempt = 0; $attempt < 2; $attempt++) {
            Context::$opened = [];
            $this->limit(fn() => Probe::count($index), $limit);
            self::assertSame($limit === 'max_depth' ? [$index] : [$index, $first], Context::$opened);
            $this->assertNoCachedPrefix();
        }
    }

    /**
     * Pair each structural cap with streaming and fallback parsing.
     *
     * @return iterable<string, array{bool, string}>
     * @since 1.4.0
     */
    public static function structuralLimits(): iterable
    {
        foreach ([true, false] as $parser) {
            foreach (['max_depth', 'max_files'] as $limit) { yield (int)$parser . '-' . $limit => [$parser, $limit]; }
        }
    }

    /**
     * Enforce exact input/output boundaries for plain XML and compressed sources.
     *
     * @param bool $xmlReader Parser selection.
     * @param bool $gzip Whether the actual local source is gzip encoded.
     * @since 1.4.0
     */
    #[DataProvider('formats')]
    public function testByteLimitsAndExactBoundary(bool $xmlReader, bool $gzip): void
    {
        Context::$xmlReader = $xmlReader;
        $xml = $this->urlset(str_repeat('x', 8192));
        $stored = $gzip ? gzencode($xml) : $xml;
        $path = $this->file($gzip ? 'part.xml.gz' : 'part.xml', $stored);
        Context::$limits = ['max_bytes' => strlen($stored) - 1];
        $this->limit(fn() => Probe::count($path), 'max_bytes');
        $this->assertNoCachedPrefix();
        Context::$limits = ['max_uncompressed_bytes' => strlen($xml) - 1];
        $this->limit(fn() => Probe::count($path), 'max_uncompressed_bytes');
        $this->assertNoCachedPrefix();
        Context::$limits = ['max_bytes' => strlen($stored), 'max_uncompressed_bytes' => strlen($xml)];
        self::assertSame(1, Probe::count($path));
        self::assertSame([1], $this->writes);
        self::assertSame('urlset', Probe::detectType($path));
    }

    /**
     * Enumerate both parsers against both real on-disk encodings.
     *
     * @return iterable<string, array{bool, bool}>
     * @since 1.4.0
     */
    public static function formats(): iterable
    {
        foreach ([true, false] as $parser) {
            foreach ([true, false] as $gzip) { yield (int)$parser . '-' . (int)$gzip => [$parser, $gzip]; }
        }
    }

    /**
     * Charge index and child bytes together rather than resetting limits per file.
     *
     * @param bool $xmlReader Parser selection.
     * @since 1.4.0
     */
    #[DataProvider('parsers')]
    public function testAggregateBytesAcrossChildren(bool $xmlReader): void
    {
        Context::$xmlReader = $xmlReader;
        $child = $this->urlset('page');
        $this->file('first.xml', $child);
        $this->file('second.xml.gz', gzencode($child));
        $indexXml = $this->index(['first.xml', 'second.xml.gz']);
        $index = $this->file('index.xml', $indexXml);
        Context::$limits = ['max_uncompressed_bytes' => strlen($indexXml) + 2 * strlen($child) - 1];
        $this->limit(fn() => Probe::count($index), 'max_uncompressed_bytes');
        $this->assertNoCachedPrefix();
        Context::$limits = ['max_bytes' => strlen($indexXml) + strlen($child) + strlen(gzencode($child)) - 1];
        $this->limit(fn() => Probe::count($index), 'max_bytes');
        $this->assertNoCachedPrefix();
    }

    /**
     * Repeated/cyclic aliases consume neither another depth edge nor another file slot.
     *
     * @param bool $xmlReader Parser selection.
     * @since 1.4.0
     */
    #[DataProvider('parsers')]
    public function testCyclesAndDuplicatesDoNotConsumeExtraFiles(bool $xmlReader): void
    {
        Context::$xmlReader = $xmlReader;
        $part = $this->file('part.xml', $this->urlset('page'));
        $index = $this->file('index.xml', $this->index(['part.xml', './part.xml', 'index.xml']));
        Context::$limits = ['max_depth' => 1, 'max_files' => 2];
        self::assertSame(1, Probe::count($index));
        self::assertSame([$index, $part], Context::$opened);
        self::assertSame([1], $this->writes);
    }

    /**
     * Check a fake elapsed I/O interval for count, eachUrl and type detection alike.
     *
     * @param bool $xmlReader Parser selection.
     * @since 1.4.0
     */
    #[DataProvider('parsers')]
    public function testDeadlineAfterOpenAppliesToEveryPublicApi(bool $xmlReader): void
    {
        Context::$xmlReader = $xmlReader;
        $path = $this->file('part.xml', $this->urlset('page'));
        Context::$limits = ['max_time_ms' => 5];
        Context::$openTime = 0.020;
        foreach (['count', 'eachUrl', 'detectType'] as $method) {
            Context::$time = 0;
            $this->limit(static function () use ($path, $method) {
                $result = Probe::{$method}($path);
                return $method === 'eachUrl' ? iterator_to_array($result) : $result;
            }, 'max_time_ms');
            $this->assertNoCachedPrefix();
        }
    }

    /**
     * Report a later traversal failure to a generator consumer that already saw a URL.
     *
     * @param bool $xmlReader Parser selection.
     * @since 1.4.0
     */
    #[DataProvider('parsers')]
    public function testGeneratorReportsPartialTraversalAndPausedDeadline(bool $xmlReader): void
    {
        Context::$xmlReader = $xmlReader;
        $this->file('first.xml', $this->urlset('first'));
        $this->file('second.xml', $this->urlset('second'));
        $index = $this->file('index.xml', $this->index(['first.xml', 'second.xml']));
        Context::$limits = ['max_files' => 2];
        $iterator = Probe::eachUrl($index);
        $iterator->rewind();
        self::assertSame('first', $iterator->current());
        $this->limit(fn() => $iterator->next(), 'max_files');
        unset($iterator);
        $this->assertNoCachedPrefix();
        Context::$limits = ['max_time_ms' => 5];
        Context::$time = 0;
        $iterator = Probe::eachUrl($index);
        $iterator->rewind();
        self::assertSame('first', $iterator->current());
        Context::$time = 0.020;
        $this->limit(fn() => $iterator->next(), 'max_time_ms');
        unset($iterator);
        $this->assertNoCachedPrefix();
    }

    /**
     * Process concatenated gzip members even when the next header straddles chunks.
     *
     * @param bool $xmlReader Parser selection.
     * @since 1.4.0
     */
    #[DataProvider('parsers')]
    public function testEveryGzipMemberIsBudgetedAndParsed(bool $xmlReader): void
    {
        Context::$xmlReader = $xmlReader;
        $prefix = gzencode('<urlset>');
        $padding = 1023 - strlen($prefix) - 1;
        $prefix[3] = chr(ord($prefix[3]) | 8);
        $prefix = substr($prefix, 0, 10) . str_repeat('x', $padding) . "\0" . substr($prefix, 10);
        self::assertSame(1023, strlen($prefix));
        $suffix = '<url><loc>page</loc></url></urlset>';
        $path = $this->file('members.xml.gz', $prefix . gzencode($suffix));
        Context::$limits = ['max_uncompressed_bytes' => strlen('<urlset>' . $suffix) - 1];
        $this->limit(fn() => Probe::count($path), 'max_uncompressed_bytes');
        $this->assertNoCachedPrefix();
        Context::$limits = [];
        self::assertSame(1, Probe::count($path));
        self::assertSame(['page'], iterator_to_array(Probe::eachUrl($path)));
    }

    /**
     * Truncated gzip or trailing junk cannot be accepted/cached as its valid prefix.
     *
     * @param bool $xmlReader Parser selection.
     * @since 1.4.0
     */
    #[DataProvider('parsers')]
    public function testIncompleteGzipIsNeverCached(bool $xmlReader): void
    {
        Context::$xmlReader = $xmlReader;
        $gzip = gzencode($this->urlset('page'));
        foreach ([substr($gzip, 0, -4), $gzip . 'junk'] as $index => $data) {
            $path = $this->file('invalid' . $index . '.xml.gz', $data);
            $this->readError(fn() => Probe::count($path));
            $this->assertNoCachedPrefix();
        }
    }

    /**
     * A malformed later child prevents caching an earlier valid child's count.
     *
     * @param bool $xmlReader Parser selection.
     * @since 1.4.0
     */
    #[DataProvider('parsers')]
    public function testMalformedChildAndRetryDoNotExposeCachedPrefix(bool $xmlReader): void
    {
        Context::$xmlReader = $xmlReader;
        $this->file('good.xml', $this->urlset('good'));
        $mode = libxml_use_internal_errors();
        foreach (['<urlset><url><loc>bad</loc></url>', '<urlset><url><loc>bad</loc></urlset>',
            '<urlset><url><loc>bad</url></urlset>'] as $number => $xml) {
            $bad = $this->file('bad' . $number . '.xml', $xml);
            $index = $this->file('index' . $number . '.xml', $this->index(['good.xml', 'bad' . $number . '.xml']));
            $this->readError(fn() => Probe::count($index), 'xml');
            self::assertSame($mode, libxml_use_internal_errors());
            $this->assertNoCachedPrefix();
        }
        file_put_contents($bad, $this->urlset('fixed'));
        self::assertSame(2, Probe::count($index));
        self::assertSame([1, 1], $this->writes, 'Only complete urlset leaves are cached after the whole index succeeds.');
    }

    /**
     * Separate cache identities by limits and revalidate bytes even for cached zero counts.
     *
     * @param bool $xmlReader Parser selection.
     * @since 1.4.0
     */
    #[DataProvider('parsers')]
    public function testCacheSeparatesLimitsAndAcceptsCompleteZero(bool $xmlReader): void
    {
        Context::$xmlReader = $xmlReader;
        $this->file('part.xml', $this->urlset('page'));
        $index = $this->file('index.xml', $this->index(['part.xml']));
        self::assertSame(1, Probe::count($index));
        Context::$limits = ['max_files' => 1];
        $this->limit(fn() => Probe::count($index), 'max_files');
        self::assertSame([1], $this->writes);
        Context::$limits = [];
        Context::$opened = [];
        self::assertSame(1, Probe::count($index));
        self::assertSame([$index, $this->root . '/part.xml'], Context::$opened);
        $empty = $this->file('empty.xml', '<urlset/>');
        self::assertSame(0, Probe::count($empty));
        (new ReflectionProperty(Sitemaper::class, 'runtime'))->setValue(null, []);
        Context::$opened = [];
        self::assertSame(0, Probe::count($empty));
        self::assertSame([$empty], Context::$opened);
        self::assertSame([1, 0], $this->writes);
    }

    /**
     * Invalid config cannot silently disable caps or populate a count cache.
     *
     * @param mixed $limits Malformed server option.
     * @since 1.4.0
     */
    #[DataProvider('invalidLimits')]
    public function testInvalidLimitsFailClosed(mixed $limits): void
    {
        Context::$limits = $limits;
        $path = $this->file('part.xml', $this->urlset('page'));
        $this->readError(fn() => Probe::count($path), 'configuration');
        self::assertSame([], Context::$opened);
        $this->assertNoCachedPrefix();
    }

    /**
     * Cover disabled/coerced limits, unknown keys and numeric/nonarray payloads.
     *
     * @return iterable<string, array{mixed}>
     * @since 1.4.0
     */
    public static function invalidLimits(): iterable
    {
        foreach ([null, false, true, 1, '2000', ['unknown' => 1], ['max_files' => 0],
            ['max_bytes' => 0], ['max_uncompressed_bytes' => 0], ['max_time_ms' => 0],
            ['max_depth' => -1], ['max_files' => '64'], ['max_time_ms' => 1.5],
            ['max_bytes' => INF], ['max_files' => []], [1]] as $index => $limits) {
            yield 'limits-' . $index => [$limits];
        }
    }

    /**
     * Validate finite defaults, stable identities and overflow-safe byte accounting.
     *
     * @since 1.4.0
     */
    public function testDefaultsAndOverflowSafeAccounting(): void
    {
        $settings = require dirname(__DIR__, 2) . '/config/sSeoSettings.php';
        self::assertSame(SitemapBudget::DEFAULTS, $settings['sitemap_limits']);
        $first = new SitemapBudget([], static fn(): float => 0);
        $second = new SitemapBudget(SitemapBudget::DEFAULTS, static fn(): float => 0);
        self::assertSame($first->fingerprint(), $second->fingerprint());
        $budget = new SitemapBudget(['max_bytes' => PHP_INT_MAX, 'max_uncompressed_bytes' => PHP_INT_MAX], static fn(): float => 0);
        $budget->consumeBytes(PHP_INT_MAX);
        self::assertSame(1, $budget->readLength());
        $this->limit(fn() => $budget->consumeBytes(1), 'max_bytes');
        $budget->consumeUncompressed(PHP_INT_MAX);
        $this->limit(fn() => $budget->consumeUncompressed(1), 'max_uncompressed_bytes');
    }

    /**
     * A staging failure closes the caller's transferred source handle.
     *
     * @since 1.4.0
     */
    public function testInputClosesTransferredHandleOnFailure(): void
    {
        $source = fopen('php://temp', 'w+b');
        fwrite($source, 'abc'); rewind($source);
        $budget = new SitemapBudget(['max_bytes' => 2], static fn(): float => 0);
        $this->limit(fn() => SitemapInput::stage($source, false, $budget), 'max_bytes');
        self::assertFalse(is_resource($source));
    }

    /**
     * The dashboard adapter returns unavailable states instead of partial numeric data.
     *
     * @since 1.4.0
     */
    public function testDashboardAdapterReportsLimitAndReadFailure(): void
    {
        $path = $this->file('part.xml', $this->urlset('page'));
        $method = new ReflectionMethod(sSeoController::class, 'readSitemapCount');
        Context::$limits = ['max_bytes' => 1];
        self::assertSame(['pages' => null, 'error' => 'sitemap_limit_reached'], $method->invoke(new sSeoController(), $path));
        Context::$limits = [];
        file_put_contents($path, '<urlset>');
        self::assertSame(['pages' => null, 'error' => 'sitemap_read_failed'], $method->invoke(new sSeoController(), $path));
        self::assertSame([], $this->writes);
    }

    /**
     * Render the actual widget fragment so an incomplete count cannot look like zero/full data.
     *
     * @since 1.4.0
     */
    public function testActualDashboardWidgetDistinguishesUnavailableCounts(): void
    {
        $source = file_get_contents(dirname(__DIR__, 2) . '/views/dashboardTab.blade.php');
        $start = strpos($source, '<div class="text-3xl');
        $end = strpos($source, '<span class="text-xs text-slate-500', $start);
        self::assertNotFalse($start);
        self::assertNotFalse($end);
        $compiler = new BladeCompiler(new Filesystem(), sys_get_temp_dir());
        $compiled = $compiler->compileString(substr($source, $start, $end - $start));
        foreach ([[1234, null, '1 234'], [0, null, '0'], [999, 'sitemap_limit_reached', '—'],
            [null, 'sitemap_read_failed', '—']] as [$pages, $error, $expected]) {
            $sitemap = compact('pages', 'error');
            $level = ob_get_level();
            ob_start();
            try {
                eval('namespace Seiger\\sSeo\\Tests\\Fixtures\\SitemapDashboard; ?>' . $compiled);
                $html = (string)ob_get_contents();
            } finally {
                while (ob_get_level() > $level) { ob_end_clean(); }
            }
            self::assertStringContainsString($expected, $html);
            if ($error !== null) {
                self::assertStringContainsString('sSeo::global.' . $error, $html);
                self::assertStringNotContainsString('999', $html);
            }
        }
        foreach (['en', 'uk', 'ru'] as $locale) {
            $lexicon = require dirname(__DIR__, 2) . '/lang/' . $locale . '/global.php';
            self::assertNotEmpty($lexicon['sitemap_limit_reached']);
            self::assertNotEmpty($lexicon['sitemap_read_failed']);
        }
    }

    /**
     * Use real XMLReader and fallback parsing with identical traversal contracts.
     *
     * @return array<string, array{bool}>
     * @since 1.4.0
     */
    public static function parsers(): array { return ['XMLReader' => [true], 'fallback' => [false]]; }

    /**
     * Assert a precise limit failure without accepting an arbitrary exception.
     *
     * @param callable $operation Actual production operation.
     * @param string $expected Configured limit name.
     * @return void
     * @since 1.4.0
     */
    private function limit(callable $operation, string $expected): void
    {
        try { $operation(); self::fail('The operation exceeded a limit without failing.'); }
        catch (SitemapLimitExceeded $exception) { self::assertSame($expected, $exception->limit); }
    }

    /**
     * Assert an explicit incomplete-read error, optionally matching its fixed reason.
     *
     * @param callable $operation Actual production operation.
     * @param string|null $reason Expected fixed category, when relevant.
     * @return void
     * @since 1.4.0
     */
    private function readError(callable $operation, ?string $reason = null): void
    {
        try { $operation(); self::fail('Incomplete input was accepted.'); }
        catch (SitemapReadException $exception) {
            self::assertNotInstanceOf(SitemapLimitExceeded::class, $exception);
            if ($reason !== null) { self::assertSame($reason, $exception->reason); }
        }
    }

    /**
     * Check both cache layers and every observed source handle after an aborted traversal.
     *
     * @return void
     * @since 1.4.0
     */
    private function assertNoCachedPrefix(): void
    {
        self::assertSame([], $this->writes);
        self::assertSame([], (new ReflectionProperty(Sitemaper::class, 'runtime'))->getValue());
        foreach (Context::$streams as $stream) { self::assertFalse(is_resource($stream)); }
    }

    /**
     * Write one tracked tiny fixture inside this test's unique temporary directory.
     *
     * @param string $name Controlled local fixture basename.
     * @param string $contents Inert XML/gzip bytes.
     * @return string Absolute local path.
     * @since 1.4.0
     */
    private function file(string $name, string $contents): string
    {
        $path = $this->root . '/' . $name;
        file_put_contents($path, $contents);
        $this->files[] = $path;
        return $path;
    }

    /**
     * Build one inert url entry without any page fetch or template execution.
     *
     * @param string $loc Literal page location text.
     * @return string Minimal well-formed XML.
     * @since 1.4.0
     */
    private function urlset(string $loc): string { return '<urlset><url><loc>' . $loc . '</loc></url></urlset>'; }

    /**
     * Build child references in the allowed fixture directory.
     *
     * @param list<string> $files Controlled local child basenames.
     * @return string Minimal local sitemap index.
     * @since 1.4.0
     */
    private function index(array $files): string
    {
        return '<sitemapindex>' . implode('', array_map(static fn(string $file): string => '<sitemap><loc>' . $file
            . '</loc></sitemap>', $files)) . '</sitemapindex>';
    }
}
