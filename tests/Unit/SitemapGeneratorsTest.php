<?php

namespace Seiger\sSeo\Tests\Unit;

use EvolutionCMS\Core;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Seiger\sSeo\Support\SitemapFileWriter;
use Seiger\sSeo\Support\SitemapWriteException;
use Seiger\sSeo\Tests\Fixtures\Directories\Context;

require_once dirname(__DIR__) . '/Fixtures/DirectoryContext.php';

/** Run real generator/controller bodies with inert resource queries and isolated roots. @since 1.4.0 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
class SitemapGeneratorsTest extends TestCase
{
    private string $root;

    /** Replace only namespace/model imports; no CMS, optional package or site database starts. @since 1.4.0 */
    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/sseo-sitemap-generators-' . bin2hex(random_bytes(12));
        mkdir($this->root, 0700);
        mkdir($this->root . '/public', 0700);
        define('EVO_BASE_PATH', $this->root . '/public/');
        define('EVO_STORAGE_PATH', $this->root . '/storage/');
        $source = file_get_contents(dirname(__DIR__, 2) . '/src/Controllers/sSeoController.php');
        $source = str_replace([
            'namespace Seiger\\sSeo\\Controllers;', 'use Seiger\\sMultisite\\Models\\sMultisite;',
            'use EvolutionCMS\\Models\\SiteContent;', '\\Seiger\\sMultisite\\Facades\\sMultisite::scheme',
        ], [
            'namespace Seiger\\sSeo\\Tests\\Fixtures\\Directories;',
            'use Seiger\\sSeo\\Tests\\Fixtures\\Directories\\SiteRegistry as sMultisite;',
            'use Seiger\\sSeo\\Tests\\Fixtures\\Directories\\EmptyContent as SiteContent;',
            '\\Seiger\\sSeo\\Tests\\Fixtures\\Directories\\SiteUrl::scheme',
        ], $source);
        file_put_contents($this->root . '/Controller.php', $source);
        require $this->root . '/Controller.php';
        Context::$sites = [(object)['key' => 'alpha', 'resource' => 42, 'domain' => 'example.test']];
        $this->core();
    }

    /** Remove only this child's entries, without following symlink targets. @since 1.4.0 */
    protected function tearDown(): void
    {
        $entries = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($entries as $entry) {
            if ($entry->isDir() && !$entry->isLink()) { rmdir($entry->getPathname()); }
            else { unlink($entry->getPathname()); }
        }
        rmdir($this->root);
    }

    /** Both owning generators propagate publication failures without replacing old XML. @since 1.4.0 */
    #[DataProvider('generatorCases')]
    public function testRootAndMultisiteGenerators(string $kind, bool $fail): void
    {
        $path = $kind === 'root' ? EVO_BASE_PATH . 'sitemap.xml' : EVO_STORAGE_PATH . 'alpha/sitemap.xml';
        if (!is_dir(dirname($path))) { mkdir(dirname($path), 0700, true); }
        $old = '<?xml version="1.0"?><urlset><url><loc>old</loc></url></urlset>';
        file_put_contents($path, $old);
        $controller = $this->controller($fail);
        try {
            if ($kind === 'root') { $controller->generateSitemap(); }
            else { $controller->generateMultisiteSitemap(42); }
            self::assertFalse($fail, 'Failure must propagate to the generator caller.');
        } catch (SitemapWriteException $exception) {
            self::assertTrue($fail);
            self::assertNotNull($exception->getPrevious());
        }
        if ($fail) { self::assertSame($old, file_get_contents($path)); self::assertCount(1, Context::$diagnostics); }
        else {
            $document = new \DOMDocument();
            self::assertTrue($document->loadXML(file_get_contents($path), LIBXML_NONET));
            self::assertSame('urlset', $document->documentElement->localName);
            self::assertCount(0, Context::$diagnostics);
        }
        self::assertSame([], Context::$flash);
        self::assertNull(Context::$navigation);
        self::assertSame([], glob(dirname($path) . '/.*.tmp'));
    }

    /** @return iterable<string,array{string,bool}> Root/site success and failure cases. @since 1.4.0 */
    public static function generatorCases(): iterable
    {
        foreach (['root', 'site'] as $kind) {
            foreach ([false, true] as $fail) { yield "$kind fail=$fail" => [$kind, $fail]; }
        }
    }

    /** Invalid server-side keys stop before resource-tree queries or directory creation. @since 1.4.0 */
    #[DataProvider('unsafeKeys')]
    public function testInvalidSiteStopsGeneratorBeforeResourceQueries(mixed $key): void
    {
        Context::$sites[0]->key = $key;
        $this->core(true);
        try { $this->controller()->generateMultisiteSitemap(42); self::fail('Expected invalid stored key'); }
        catch (InvalidArgumentException) { self::assertDirectoryDoesNotExist(EVO_STORAGE_PATH); }
        self::assertCount(1, Context::$diagnostics);
        self::assertSame([], Context::$flash);
    }

    /** @return array<string,array{mixed}> Stored malformed keys including missing/null values. @since 1.4.0 */
    public static function unsafeKeys(): array
    {
        return ['traversal' => ['../outside'], 'null' => [null], 'integer' => [42], 'empty' => [''], 'device' => ['NUL']];
    }

    /** The public XML API cannot publish to arbitrary integration paths. @since 1.4.0 */
    public function testPublicWriteRejectsOutsidePath(): void
    {
        $outside = $this->root . '/outside.xml';
        file_put_contents($outside, 'outside unchanged');
        try { $this->controller()->writeSitemap($outside, [['loc' => 'https://example.test/']]); self::fail('Expected path rejection'); }
        catch (InvalidArgumentException) { self::assertSame('outside unchanged', file_get_contents($outside)); }
        self::assertSame([], glob(EVO_BASE_PATH . '*'));
        self::assertCount(1, Context::$diagnostics);
    }

    /** The actual config hook reaches both generators and propagates overflow without publication. @since 1.4.0 */
    #[DataProvider('budgetGenerators')]
    public function testConfiguredOutputBudgetReachesGenerator(string $kind): void
    {
        Context::$sitemapWriteLimits = ['max_bytes' => 1];
        $path = $kind === 'root' ? EVO_BASE_PATH . 'sitemap.xml' : EVO_STORAGE_PATH . 'alpha/sitemap.xml';
        if (!is_dir(dirname($path))) { mkdir(dirname($path), 0700, true); }
        file_put_contents($path, 'old sitemap');
        try {
            $controller = $this->controller();
            if ($kind === 'root') { $controller->generateSitemap(); }
            else { $controller->generateMultisiteSitemap(42); }
            self::fail('Expected output budget failure at the generator caller');
        } catch (\Seiger\sSeo\Support\SitemapWriteLimitExceeded $exception) {
            self::assertSame('max_bytes', $exception->limit);
        }
        self::assertSame('old sitemap', file_get_contents($path));
        self::assertFileExists($path . '.lock');
        self::assertMatchesRegularExpression('/\Asseo-generation-v1:[0-9a-f]{64}\n\z/', file_get_contents($path . '.lock'));
        self::assertSame([], glob(dirname($path) . '/.*.tmp'));
        self::assertSame([], Context::$flash);
        self::assertCount(1, Context::$diagnostics);
    }

    /** @return array<string,array{string}> Config transport for each owning generator. @since 1.4.0 */
    public static function budgetGenerators(): array { return ['root' => ['root'], 'site' => ['site']]; }

    /** Read payload metadata again after admission rather than reuse an earlier site snapshot. @since 1.4.0 */
    public function testMultisiteRefreshesResourceTreeAfterRegistration(): void
    {
        $core = $this->createMock(Core::class);
        $core->method('getConfig')->willReturnCallback(static fn ($key, $default = null) => $default);
        $core->expects(self::once())->method('getChildIds')->with(99)->willReturn([]);
        Context::$core = $core;
        $controller = $this->controller(false, static function (): void {
            Context::$sites[0] = (object)['key' => 'alpha', 'resource' => 99, 'domain' => 'new.example.test'];
        });
        $controller->generateMultisiteSitemap(42);
        self::assertFileExists(EVO_STORAGE_PATH . 'alpha/sitemap.xml');
        self::assertSame([], Context::$diagnostics);
    }

    /** A changed owning file fails before collecting resources and never retargets an admitted stamp. @since 1.4.0 */
    public function testMultisiteRejectsTargetChangeAfterRegistration(): void
    {
        $this->core(true);
        mkdir(EVO_STORAGE_PATH . 'alpha', 0700, true);
        $path = EVO_STORAGE_PATH . 'alpha/sitemap.xml';
        file_put_contents($path, 'previous complete sitemap');
        $controller = $this->controller(false, static function (): void {
            Context::$sites[0] = (object)['key' => 'beta', 'resource' => 99, 'domain' => 'new.example.test'];
        });
        try { $controller->generateMultisiteSitemap(42); self::fail('Expected changed target rejection'); }
        catch (SitemapWriteException $exception) { self::assertStringContainsString('site selection changed', $exception->getMessage()); }
        self::assertSame('previous complete sitemap', file_get_contents($path));
        self::assertDirectoryDoesNotExist(EVO_STORAGE_PATH . 'beta');
        self::assertSame([], Context::$flash);
        self::assertSame([], glob(dirname($path) . '/.*.tmp'));
    }

    /** Bind only configuration/tree reads used by the empty resource generators. @since 1.4.0 */
    private function core(bool $denyTreeRead = false): void
    {
        $core = $this->createMock(Core::class);
        $core->method('getConfig')->willReturnCallback(static fn ($key, $default = null) => $key === 'site_url' ? 'https://example.test/' : $default);
        $core->expects($denyTreeRead ? self::never() : self::any())->method('getChildIds')->willReturn([]);
        Context::$core = $core;
    }

    /** Keep real controller bodies and path policy; inject only a failed native rename. @since 1.4.0 */
    private function controller(bool $fail = false, ?\Closure $afterBegin = null): object
    {
        $writer = new class(EVO_BASE_PATH, EVO_STORAGE_PATH, $fail, $afterBegin) extends SitemapFileWriter {
            /** Bind fixed owned roots and a deterministic publication fault. @since 1.4.0 */
            public function __construct(string $base, string $storage, private bool $fail, private ?\Closure $afterBegin) { parent::__construct($base, $storage); }
            /** Simulate a site-record change after real checked admission. @since 1.4.0 */
            public function begin(string $file): \Seiger\sSeo\Support\SitemapGeneration
            {
                $generation = parent::begin($file);
                if ($this->afterBegin !== null) { ($this->afterBegin)(); }
                return $generation;
            }
            /** Simulate rename returning false after all real staging operations. @since 1.4.0 */
            protected function io(string $function, mixed ...$arguments): mixed
            {
                return $function === 'rename' && $this->fail ? false : parent::io($function, ...$arguments);
            }
        };
        return new class($writer) extends \Seiger\sSeo\Tests\Fixtures\Directories\sSeoController {
            /** Supply the controlled native boundary without changing any action body. @since 1.4.0 */
            public function __construct(private SitemapFileWriter $writer) {}
            /** Use the production file policy on the child's roots. @since 1.4.0 */
            protected function sitemapWriter(): SitemapFileWriter { return $this->writer; }
        };
    }
}
