<?php

namespace Seiger\sSeo\Tests\Unit;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Seiger\sSeo\Support\SitemapFileWriter;
use Seiger\sSeo\Support\SitemapWriteLimitExceeded;
use Seiger\sSeo\Tests\Fixtures\Directories\Context;

require_once dirname(__DIR__) . '/Fixtures/DirectoryContext.php';

/** Exercise real normalization/encoding/budget/publication on disposable root and site XML. @since 1.4.0 */
class SitemapWriteLimitsTest extends TestCase
{
    private string $root;
    private const OLD_XML = '<?xml version="1.0"?><urlset><url><loc>old</loc></url></urlset>';
    private const CONTROLLER = 'Seiger\\sSeo\\Tests\\Fixtures\\Directories\\sSeoController';

    /** Load an unchanged controller body with only its namespace isolated for diagnostics. @since 1.4.0 */
    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/sseo-write-limits-' . bin2hex(random_bytes(12));
        mkdir($this->root, 0700);
        Context::$diagnostics = [];
        if (!class_exists(self::CONTROLLER, false)) {
            $source = file_get_contents(dirname(__DIR__, 2) . '/src/Controllers/sSeoController.php');
            $source = str_replace('namespace Seiger\\sSeo\\Controllers;', 'namespace Seiger\\sSeo\\Tests\\Fixtures\\Directories;', $source);
            file_put_contents($this->root . '/Controller.php', $source);
            require $this->root . '/Controller.php';
        }
    }

    /** Remove owned output, locks and directories without following symlinks. @since 1.4.0 */
    protected function tearDown(): void
    {
        $entries = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($entries as $entry) {
            if ($entry->isDir() && !$entry->isLink()) { rmdir($entry->getPathname()); }
            else { unlink($entry->getPathname()); }
        }
        rmdir($this->root);
    }

    /** Reaching either output boundary is valid; the next byte/URL leaves old XML unchanged. @since 1.4.0 */
    #[DataProvider('overflowCases')]
    public function testOverflowPreservesOldOrMissingFile(bool $site, bool $existing, string $limit): void
    {
        $path = $site ? $this->root . '/storage/alpha/sitemap.xml' : $this->root . '/sitemap.xml';
        if ($existing) {
            if (!is_dir(dirname($path))) { mkdir(dirname($path), 0700, true); }
            file_put_contents($path, self::OLD_XML);
        }
        $rows = [['loc' => 'https://example.test/A'], ['loc' => 'https://example.test/B']];
        $limits = $limit === 'max_urls' ? ['max_urls' => 1] : ['max_bytes' => 1];
        $controller = $this->controller($limits);
        try { $controller->writeSitemap($path, $rows); self::fail('Expected output overflow'); }
        catch (SitemapWriteLimitExceeded $exception) { self::assertSame($limit, $exception->limit); }
        if ($existing) { self::assertSame(self::OLD_XML, file_get_contents($path)); }
        else { self::assertFileDoesNotExist($path); }
        self::assertSame(0, $controller->publications);
        self::assertFileDoesNotExist($path . '.lock');
        if ($site && !$existing) { self::assertDirectoryDoesNotExist($this->root . '/storage'); }
        self::assertCount(1, Context::$diagnostics);
    }

    /** @return iterable<string,array{bool,bool,string}> Both layouts, old/absent XML and both budgets. @since 1.4.0 */
    public static function overflowCases(): iterable
    {
        foreach ([false, true] as $site) {
            foreach ([false, true] as $existing) {
                foreach (['max_urls', 'max_bytes'] as $limit) { yield "site=$site existing=$existing $limit" => [$site, $existing, $limit]; }
            }
        }
    }

    /** Deduplication and skipped rows count only emitted URLs; metadata still contributes bytes. @since 1.4.0 */
    public function testExactEncodedByteBoundaryAndDedup(): void
    {
        $path = $this->root . '/sitemap.xml';
        $rows = [null, ['loc' => "\xff"], ['loc' => ''],
            ['loc' => ' https://example.test ', 'changefreq' => 'weekly', 'priority' => '0.50'],
            ['loc' => 'https://example.test/'],
            ['loc' => 'https://example.test/Київ/😀?x=<>&a=&amp;', 'lastmod' => '2026-12-21']];
        $this->controller([])->writeSitemap($path, $rows);
        $xml = file_get_contents($path);
        $bytes = strlen($xml);
        $controller = $this->controller(['max_urls' => 2, 'max_bytes' => $bytes]);
        $controller->writeSitemap($path, $rows);
        self::assertSame($xml, file_get_contents($path));
        self::assertSame(1, $controller->publications);
        $document = new \DOMDocument();
        self::assertTrue($document->loadXML($xml, LIBXML_NONET));
        self::assertSame(2, $document->getElementsByTagName('url')->length);
        self::assertStringContainsString('&lt;&gt;&amp;', $xml);
        $controller = $this->controller(['max_urls' => 2, 'max_bytes' => $bytes - 1]);
        try { $controller->writeSitemap($path, $rows); self::fail('Expected one-byte overflow'); }
        catch (SitemapWriteLimitExceeded $exception) { self::assertSame('max_bytes', $exception->limit); }
        self::assertSame($xml, file_get_contents($path));
        self::assertSame(0, $controller->publications);
    }

    /** Empty documents include declaration, namespace, closing tag and all line endings. @since 1.4.0 */
    public function testEmptyDocumentEnvelopeBoundary(): void
    {
        $path = $this->root . '/sitemap.xml';
        $this->controller([])->writeSitemap($path, []);
        $xml = file_get_contents($path);
        $this->controller(['max_bytes' => strlen($xml)])->writeSitemap($path, []);
        self::assertSame($xml, file_get_contents($path));
        try { $this->controller(['max_bytes' => strlen($xml) - 1])->writeSitemap($path, []); self::fail('Expected envelope overflow'); }
        catch (SitemapWriteLimitExceeded $exception) { self::assertSame('max_bytes', $exception->limit); }
        self::assertSame($xml, file_get_contents($path));
    }

    /** Invalid server configuration fails before selecting or opening a publisher. @since 1.4.0 */
    public function testInvalidConfigCannotReplaceOldXml(): void
    {
        $path = $this->root . '/sitemap.xml';
        file_put_contents($path, self::OLD_XML);
        $controller = $this->controller(['max_urls' => '1']);
        try { $controller->writeSitemap($path, []); self::fail('Expected configuration rejection'); }
        catch (InvalidArgumentException) { self::assertSame(self::OLD_XML, file_get_contents($path)); }
        self::assertSame(0, $controller->publications);
        self::assertFileDoesNotExist($path . '.lock');
    }

    /** Inject explicit owned roots and limits, preserving all real XML and publication behavior. @since 1.4.0 */
    private function controller(mixed $limits): object
    {
        return new class($this->root, $limits) extends \Seiger\sSeo\Tests\Fixtures\Directories\sSeoController {
            public int $publications = 0;
            /** Bind only disposable roots and raw config for the production budget. @since 1.4.0 */
            public function __construct(private string $root, private mixed $limits) {}
            /** Read controlled config without a CMS application container. @since 1.4.0 */
            protected function sitemapWriteLimits(): mixed { return $this->limits; }
            /** Count attempts before delegating to the real atomic publisher. @since 1.4.0 */
            protected function sitemapWriter(): SitemapFileWriter
            {
                $this->publications++;
                return new SitemapFileWriter($this->root, $this->root . '/storage');
            }
        };
    }
}
