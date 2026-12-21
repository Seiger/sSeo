<?php

namespace Seiger\sSeo\Tests\Unit;

use EvolutionCMS\Core;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Events\Dispatcher;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Seiger\sSeo\Support\SitemapDocument;
use Seiger\sSeo\Support\SitemapWriteLimitExceeded;
use Seiger\sSeo\Tests\Fixtures\Streaming\Context;

require_once dirname(__DIR__) . '/Fixtures/SitemapStreamingContext.php';
require_once dirname(__DIR__) . '/Fixtures/SitemapContext.php';

/** Run all six producer branches through actual joined SQLite pagination and atomic XML publication. @since 1.4.0 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
class SitemapStreamingTest extends TestCase
{
    private string $root;
    private Manager $database;

    /** Build a private prefixed memory schema and load the unchanged controller with inert package adapters. @since 1.4.0 */
    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/sseo-streaming-' . bin2hex(random_bytes(12)); mkdir($this->root, 0700);
        define('EVO_BASE_PATH', $this->root . '/'); define('EVO_STORAGE_PATH', $this->root . '/storage/');
        $container = new Container(); $this->database = new Manager($container);
        $this->database->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => 'page_']);
        $this->database->setEventDispatcher(new Dispatcher($container));
        Model::setConnectionResolver($this->database->getDatabaseManager());
        Model::setEventDispatcher(new Dispatcher($container));
        $source = file_get_contents(dirname(__DIR__, 2) . '/src/Controllers/sSeoController.php');
        $source = str_replace(['namespace Seiger\\sSeo\\Controllers;', 'use EvolutionCMS\\Models\\SiteContent;',
            'use Seiger\\sCommerce\\Models\\sProduct;', 'use Seiger\\sArticles\\Models\\sArticle;',
            'use Seiger\\sMultisite\\Models\\sMultisite;', 'use Seiger\\sLang\\Facades\\sLang;',
            '\\Seiger\\sMultisite\\Facades\\sMultisite::scheme'],
            ['namespace Seiger\\sSeo\\Tests\\Fixtures\\Streaming;',
            'use Seiger\\sSeo\\Tests\\Fixtures\\Streaming\\Documents as SiteContent;',
            'use Seiger\\sSeo\\Tests\\Fixtures\\Streaming\\Products as sProduct;',
            'use Seiger\\sSeo\\Tests\\Fixtures\\Streaming\\Articles as sArticle;',
            'use Seiger\\sSeo\\Tests\\Fixtures\\Streaming\\Sites as sMultisite;',
            'use Seiger\\sSeo\\Tests\\Fixtures\\Streaming\\Languages as sLang;',
            '\\Seiger\\sSeo\\Tests\\Fixtures\\Streaming\\Origin::scheme'], $source);
        file_put_contents($this->root . '/Controller.php', $source); require $this->root . '/Controller.php';
        $core = $this->createMock(Core::class);
        $core->method('getConfig')->willReturnCallback(static fn($key, $default = null) => match ($key) {
            'check_sLang', 'check_sCommerce', 'check_sArticles' => true,
            'site_start' => 999999, 'site_url' => 'https://example.test/', default => $default,
        });
        $core->method('getChildIds')->willReturn(range(1, 300)); Context::$core = $core;
        $this->seed();
    }

    /** Remove owned temporary outputs and discard the in-memory database with the child process. @since 1.4.0 */
    protected function tearDown(): void
    {
        $this->database->getConnection()->disconnect();
        $entries = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($entries as $entry) { if ($entry->isDir() && !$entry->isLink()) { rmdir($entry->getPathname()); } else { unlink($entry->getPathname()); } }
        rmdir($this->root);
    }

    /**
     * Look up only live primary assignments for the output site, once per page including
     * language duplicates. A secondary membership must not determine the product URL.
     * @since 1.4.0
     */
    #[DataProvider('layouts')]
    public function testCategoryLinksAreBatchedAndScoped(bool $site): void
    {
        Context::$linkRule = 'category';
        $db = $this->database->getConnection();
        $pivot = $db->table('product_categories');
        $pivot->update(['scope' => 'other']);
        $scope = $site ? 'primary_alpha' : 'primary';
        $pivot->insert([
            ['product' => 1, 'category' => 12, 'scope' => 'primary_other'],
            ['product' => 1, 'category' => 13, 'scope' => $scope],
            ['product' => 2, 'category' => 14, 'scope' => $scope],
            ['product' => 125, 'category' => 15, 'scope' => $scope],
            ['product' => 300, 'category' => 16, 'scope' => $scope],
        ]);
        $db->table('site_content')->where('id', 14)->update(['deleted' => 1]);
        $db->enableQueryLog();
        $this->generate($this->controller(), $site);
        $lookups = array_filter($db->getQueryLog(), static fn ($q) => str_contains($q['query'], 'pivot_category'));
        self::assertCount(3, $lookups);
        $xml = file_get_contents($this->file($site));
        $root = $site ? 77 : 76;
        foreach ([1 => 13, 2 => $root, 3 => $root, 125 => 15, 300 => 16] as $id => $category) {
            foreach (['', 'en/'] as $lang) {
                self::assertStringContainsString("https://example.test/{$lang}category-{$category}/product-{$id}</loc>", $xml);
            }
        }
    }

    /** Three SQL pages per producer retain languages straddling pages and final raw-duplicate metadata. @since 1.4.0 */
    #[DataProvider('layouts')]
    public function testPagedGenerators(bool $site): void
    {
        $connection = $this->database->getConnection(); $connection->enableQueryLog();
        $this->generate($this->controller(), $site);
        $queries = $connection->getQueryLog();
        self::assertCount(9, $queries);
        foreach ($queries as $query) {
            self::assertMatchesRegularExpression('/order by "page_(site_content|s_products|s_articles)"\."id" asc, "page_s_seo"\."seoid" asc limit 250 offset (0|250|500)$/', $query['query']);
            self::assertStringNotContainsString('"page_s_seo".*', $query['query'], 'Large SEO descriptions/JSON are not hydrated.');
        }
        $parsed = new \DOMDocument(); self::assertTrue($parsed->loadXML(file_get_contents($this->file($site)), LIBXML_NONET));
        $urls = $parsed->getElementsByTagName('url'); self::assertCount(1800, $urls);
        $found = [];
        foreach ($urls as $url) {
            $loc = $url->getElementsByTagName('loc')->item(0)->textContent;
            self::assertArrayNotHasKey($loc, $found); $found[$loc] = $url;
        }
        foreach (['document', 'product', 'article'] as $kind) {
            foreach (['', 'en/'] as $language) {
                foreach ([1, 125, 126, 250, 300] as $id) { self::assertArrayHasKey('https://example.test/' . $language . $kind . '-' . $id, $found); }
            }
            $first = $found['https://example.test/' . $kind . '-1'];
            self::assertSame('monthly', $first->getElementsByTagName('changefreq')->item(0)->textContent);
        }
        self::assertSame([], Context::$diagnostics); self::assertSame([], glob(dirname($this->file($site)) . '/.*.tmp'));
    }

    /** All six real producer branches publish parts and a registered public index when a per-file cap is reached. @since 1.4.0 */
    #[DataProvider('layouts')]
    public function testAutomaticSplitting(bool $site): void
    {
        Context::$limits = ['max_urls' => 400];
        $this->generate($this->controller(), $site);
        $file = $this->file($site); $index = new \DOMDocument();
        self::assertTrue($index->loadXML(file_get_contents($file), LIBXML_NONET));
        self::assertSame('sitemapindex', $index->documentElement->localName);
        self::assertCount(5, $index->getElementsByTagName('loc'));
        foreach ($index->getElementsByTagName('loc') as $loc) {
            self::assertStringStartsWith('https://example.test/sitemap-', $loc->textContent);
            $part = file_get_contents(dirname($file) . '/' . basename($loc->textContent));
            self::assertLessThanOrEqual(400, substr_count($part, '<url>'));
        }
        \Illuminate\Support\Facades\Cache::swap(new \Illuminate\Cache\Repository(new \Illuminate\Cache\ArrayStore()));
        \Seiger\sSeo\Tests\Fixtures\Sitemap\Context::$directories = [$this->root];
        self::assertSame(1800, \Seiger\sSeo\Tests\Fixtures\Sitemap\Probe::count($file));
        self::assertSame([], Context::$diagnostics);
    }

    /** An unregistered public origin cannot publish a partial set or replace the old index. @since 1.4.0 */
    #[DataProvider('layouts')]
    public function testUnregisteredSplitOrigin(bool $site): void
    {
        Context::$limits = ['max_urls' => 400]; Context::$origins = ['https://registered.test'];
        $file = $this->file($site); if (!is_dir(dirname($file))) { mkdir(dirname($file), 0700, true); }
        file_put_contents($file, 'previous XML'); $controller = $this->controller();
        try { $this->generate($controller, $site); self::fail('Expected unregistered origin rejection'); }
        catch (\InvalidArgumentException $exception) { self::assertSame('Unregistered sitemap index origin.', $exception->getMessage()); }
        self::assertSame('previous XML', file_get_contents($file));
        self::assertSame([], glob(dirname($file) . '/sitemap-*.xml'));
        self::assertFileDoesNotExist($controller->spoolPath);
    }

    /** A failure fetching a later page closes its spool and keeps the previous published XML. @since 1.4.0 */
    #[DataProvider('layouts')]
    public function testLaterQueryFailure(bool $site): void
    {
        $file = $this->file($site); if (!is_dir(dirname($file))) { mkdir(dirname($file), 0700, true); }
        file_put_contents($file, 'previous XML'); $queries = 0;
        $this->database->getConnection()->listen(static function () use (&$queries): void {
            if (++$queries === 2) { throw new \RuntimeException('Controlled second-page failure'); }
        });
        $controller = $this->controller();
        try { $this->generate($controller, $site); self::fail('Expected later query failure'); }
        catch (\RuntimeException $exception) { self::assertSame('Controlled second-page failure', $exception->getMessage()); }
        self::assertSame(2, $queries); self::assertSame('previous XML', file_get_contents($file));
        self::assertNotNull($controller->spoolPath); self::assertFileDoesNotExist($controller->spoolPath);
        self::assertSame([], glob(dirname($file) . '/.*.tmp'));
    }

    /** The aggregate URL cap stops fetching later pages and preserves XML when splitting is enabled. @since 1.4.0 */
    #[DataProvider('layouts')]
    public function testOverflowStopsPaging(bool $site): void
    {
        $file = $this->file($site); if (!is_dir(dirname($file))) { mkdir(dirname($file), 0700, true); }
        file_put_contents($file, 'previous XML'); Context::$splitLimits = ['max_total_urls' => 1];
        $this->database->getConnection()->enableQueryLog(); $controller = $this->controller();
        try { $this->generate($controller, $site); self::fail('Expected URL limit'); }
        catch (SitemapWriteLimitExceeded $exception) { self::assertSame('max_total_urls', $exception->limit); }
        self::assertCount(1, $this->database->getConnection()->getQueryLog());
        self::assertSame('previous XML', file_get_contents($file));
        self::assertFileDoesNotExist($controller->spoolPath); self::assertCount(1, Context::$diagnostics);
    }

    /** @return array<string,array{bool}> Both owning layouts, without optional packages. @since 1.4.0 */
    public static function layouts(): array { return ['root' => [false], 'site' => [true]]; }

    /** Observe only the owned spool's pathname to prove deterministic cleanup on upstream failure. @since 1.4.0 */
    private function controller(): object
    {
        return new class extends \Seiger\sSeo\Tests\Fixtures\Streaming\sSeoController {
            public ?string $spoolPath = null;
            /** Run normal normalization/serialization and record the resulting owned temporary path. @since 1.4.0 */
            protected function addSitemapRow(SitemapDocument $document, mixed $url): void
            {
                parent::addSitemapRow($document, $url);
                $stream = (new \ReflectionProperty(SitemapDocument::class, 'stream'))->getValue($document);
                if (is_resource($stream)) { $this->spoolPath = stream_get_meta_data($stream)['uri']; }
            }
        };
    }

    /** Dispatch only the actual producer under test. @since 1.4.0 */
    private function generate(object $controller, bool $site): void
    {
        if ($site) { $controller->generateMultisiteSitemap(42); } else { $controller->generateSitemap(); }
    }

    /** Select a fixed owned root/site output. @since 1.4.0 */
    private function file(bool $site): string { return $site ? EVO_STORAGE_PATH . 'alpha/sitemap.xml' : EVO_BASE_PATH . 'sitemap.xml'; }

    /** Seed real joined multilingual rows with a duplicate that shifts a language pair across the 250-row boundary. @since 1.4.0 */
    private function seed(): void
    {
        $db = $this->database->getConnection(); $schema = $db->getSchemaBuilder();
        foreach (['site_content', 's_products', 's_articles'] as $table) {
            $schema->create($table, static function (Blueprint $table): void {
                $table->integer('id')->primary(); $table->integer('parent')->default(42);
                $table->integer('published')->default(1); $table->integer('deleted')->default(0);
                $table->string('link'); $table->string('editedon')->default('2026-12-21'); $table->string('updated_at')->default('2026-12-21');
            });
        }
        $schema->create('product_categories', static function (Blueprint $table): void { $table->integer('product'); $table->integer('category'); $table->string('scope')->default('primary'); });
        $schema->create('s_seo', static function (Blueprint $table): void {
            $table->increments('seoid'); $table->integer('resource_id'); $table->string('resource_type');
            $table->string('domain_key')->default('alpha'); $table->string('lang');
            $table->boolean('exclude_from_sitemap')->default(false); $table->string('last_modified')->nullable();
            $table->string('changefreq')->default('weekly'); $table->string('priority')->default('0.5');
            $table->text('meta_description')->default('large SEO text not needed for sitemap');
        });
        foreach (['document' => 'site_content', 'product' => 's_products', 'article' => 's_articles'] as $kind => $table) {
            for ($id = 1; $id <= 300; $id++) {
                $db->table($table)->insert(['id' => $id, 'link' => '/' . $kind . '-' . $id]);
                if ($kind === 'product') { $db->table('product_categories')->insert(['product' => $id, 'category' => $id]); }
                foreach (['uk', 'en'] as $lang) { $db->table('s_seo')->insert(['resource_id' => $id, 'resource_type' => $kind, 'lang' => $lang]); }
            }
            $db->table('s_seo')->insert(['resource_id' => 1, 'resource_type' => $kind, 'lang' => 'uk', 'changefreq' => 'monthly']);
        }
    }
}
