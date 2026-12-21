<?php

namespace Seiger\sSeo\Tests\Unit;

use EvolutionCMS\Core;
use Illuminate\Database\Eloquent\Model;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Seiger\sSeo\Tests\Fixtures\SitemapDates\Context;

require_once dirname(__DIR__) . '/Fixtures/SitemapDateContext.php';

/** Verify all six real producer branches retain URLs after invalid raw source dates. @since 1.4.0 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
class SitemapGeneratorDatesTest extends TestCase
{
    private string $root;
    private string $timezone;

    /** Load body-preserving generator copies with inert queries and an owned filesystem. @since 1.4.0 */
    protected function setUp(): void
    {
        $this->timezone = date_default_timezone_get(); date_default_timezone_set('Europe/Kyiv');
        $this->root = sys_get_temp_dir() . '/sseo-generator-dates-' . bin2hex(random_bytes(12));
        mkdir($this->root, 0700);
        define('EVO_BASE_PATH', $this->root . '/'); define('EVO_STORAGE_PATH', $this->root . '/storage/');
        $source = file_get_contents(dirname(__DIR__, 2) . '/src/Controllers/sSeoController.php');
        $source = str_replace(['namespace Seiger\\sSeo\\Controllers;', 'use EvolutionCMS\\Models\\SiteContent;',
            'use Seiger\\sCommerce\\Models\\sProduct;', 'use Seiger\\sArticles\\Models\\sArticle;',
            'use Seiger\\sMultisite\\Models\\sMultisite;', '\\Seiger\\sMultisite\\Facades\\sMultisite::scheme'],
            ['namespace Seiger\\sSeo\\Tests\\Fixtures\\SitemapDates;',
            'use Seiger\\sSeo\\Tests\\Fixtures\\SitemapDates\\Documents as SiteContent;',
            'use Seiger\\sSeo\\Tests\\Fixtures\\SitemapDates\\Products as sProduct;',
            'use Seiger\\sSeo\\Tests\\Fixtures\\SitemapDates\\Articles as sArticle;',
            'use Seiger\\sSeo\\Tests\\Fixtures\\SitemapDates\\Sites as sMultisite;',
            '\\Seiger\\sSeo\\Tests\\Fixtures\\SitemapDates\\Origin::scheme'], $source);
        file_put_contents($this->root . '/Controller.php', $source); require $this->root . '/Controller.php';
        $core = $this->createMock(Core::class);
        $core->method('getConfig')->willReturnCallback(static fn($key, $default = null) => match ($key) {
            'check_sCommerce', 'check_sArticles' => true, 'site_url' => 'https://example.test/', default => $default,
        });
        $core->method('getChildIds')->willReturn([101, 102]); Context::$core = $core;
    }

    /** Remove only private fixtures without following links, and restore the PHP timezone. @since 1.4.0 */
    protected function tearDown(): void
    {
        date_default_timezone_set($this->timezone);
        $entries = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($entries as $entry) { if ($entry->isDir() && !$entry->isLink()) { rmdir($entry->getPathname()); } else { unlink($entry->getPathname()); } }
        rmdir($this->root);
    }

    /** Bad overrides/fallbacks omit metadata while valid source forms retain their explicit instant. @since 1.4.0 */
    #[DataProvider('branches')]
    public function testGeneratorDates(string $type, bool $site, bool $model): void
    {
        $cases = [
            ['2024-02-29 12:34:56', 'not a date', '2024-02-29T12:34:56+02:00'],
            [null, 1704067200, '2024-01-01T00:00:00+00:00'],
            ['', '2024-07-01 12:34:56.123400', '2024-07-01T12:34:56.1234+03:00'],
            ['2024-02-29T12:34:56Z', null, '2024-02-29T12:34:56Z'],
            ['2024-02-29', null, '2024-02-29'],
            ['tomorrow', '2024-02-29', null], ['2024-02-30 12:00:00', '2024-02-29', null],
            [null, 'next monday', null], [null, '2024-02-30 12:00:00', null],
            [null, 0, null], [null, null, null], [false, '2024-02-29', null],
            ['2024-03-31 03:30:00', '2024-02-29', null], ['2024-10-27 03:30:00', '2024-02-29', null],
            [[], '2024-02-29', null], ["2024-02-29\0", '2024-02-29', null],
        ];
        $rows = [];
        foreach ($cases as $index => [$override, $fallback]) {
            $attributes = ['id' => 100 + $index, 'lang' => 'base', 'last_modified' => $override,
                'editedon' => $fallback, 'updated_at' => $fallback, 'link' => '/item-' . (100 + $index),
                'changefreq' => 'weekly', 'priority' => '0.5'];
            if ($model) {
                $row = new class extends Model {
                    /** Fail if a producer invokes any date accessor before strict raw validation. @since 1.4.0 */
                    public function getAttribute($key)
                    {
                        if (in_array($key, ['last_modified', 'editedon', 'updated_at'], true)) { throw new \LogicException('Date getter must not run'); }
                        return parent::getAttribute($key);
                    }
                };
                $row->setRawAttributes($attributes, true);
            } else { $row = (object)$attributes; }
            $rows[] = $row;
        }
        Context::$rows = [$type => $rows];
        $controller = new \Seiger\sSeo\Tests\Fixtures\SitemapDates\sSeoController();
        if ($site) { $controller->generateMultisiteSitemap(42); } else { $controller->generateSitemap(); }
        $file = $site ? EVO_STORAGE_PATH . 'alpha/sitemap.xml' : EVO_BASE_PATH . 'sitemap.xml';
        $xml = new \DOMDocument(); self::assertTrue($xml->loadXML(file_get_contents($file), LIBXML_NONET));
        self::assertNull($xml->doctype);
        $urls = $xml->getElementsByTagName('url'); self::assertCount(count($cases), $urls);
        foreach ($cases as $index => [, , $expected]) {
            $url = $urls->item($index);
            self::assertSame('https://example.test/item-' . (100 + $index), $url->getElementsByTagName('loc')->item(0)->textContent);
            self::assertSame('weekly', $url->getElementsByTagName('changefreq')->item(0)->textContent);
            self::assertSame('0.5', $url->getElementsByTagName('priority')->item(0)->textContent);
            $lastmod = $url->getElementsByTagName('lastmod');
            self::assertCount($expected === null ? 0 : 1, $lastmod);
            if ($expected !== null) { self::assertSame($expected, $lastmod->item(0)->textContent); }
        }
        self::assertSame([], glob(dirname($file) . '/.*.tmp'));
    }

    /** @return iterable<string,array{string,bool,bool}> Root/site document, product and article paths on native/raw rows. @since 1.4.0 */
    public static function branches(): iterable
    {
        foreach (['document', 'product', 'article'] as $type) {
            foreach ([false, true] as $site) {
                foreach ([false, true] as $model) { yield "$type site=$site model=$model" => [$type, $site, $model]; }
            }
        }
    }
}
