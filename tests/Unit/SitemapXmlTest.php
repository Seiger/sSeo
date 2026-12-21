<?php

namespace Seiger\sSeo\Tests\Unit;

use DOMDocument;
use DOMXPath;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Seiger\sSeo\Controllers\sSeoController;
use Seiger\sSeo\Support\SitemapXml;
use Seiger\sSeo\Support\SitemapFileWriter;

/**
 * Validate sitemap output with native offline XML parsing and disposable file writes.
 *
 * Actual controller normalization, deduplication and the XML serializer execute
 * without CMS startup, a site database, HTTP requests or entity expansion.
 *
 * @since 1.4.0
 */
class SitemapXmlTest extends TestCase
{
    private string $file;

    /**
     * Allocate an owned directory for sitemap.xml and its persistent sidecar.
     *
     * @since 1.4.0
     */
    protected function setUp(): void
    {
        $directory = sys_get_temp_dir() . '/sseo-xml-' . bin2hex(random_bytes(12));
        mkdir($directory, 0700);
        $this->file = $directory . '/sitemap.xml';
    }

    /**
     * Remove only this test's fixed sitemap, sidecar and owned directory.
     *
     * @since 1.4.0
     */
    protected function tearDown(): void
    {
        foreach ([$this->file, $this->file . '.lock'] as $file) { if (is_file($file)) { unlink($file); } }
        rmdir(dirname($this->file));
    }

    /**
     * XML syntax and entity-looking text remain data after one offline parse.
     *
     * Explicit UTF-8/XML behavior must not depend on the host default_charset.
     *
     * @since 1.4.0
     */
    public function testAllFieldsAreXmlTextAndLocRoundTrips(): void
    {
        $loc = 'https://example.test/Київ/😀?x=<tag>&q="double"&s=\'single\'&literal=&amp;&ref=&#65;&end=]]>';
        $charset = ini_get('default_charset');
        ini_set('default_charset', 'ISO-8859-1');
        try {
            [$xml, $xpath] = $this->write([['loc' => $loc, 'lastmod' => '2026-12-18T12:34:56+02:00', 'changefreq' => 'weekly', 'priority' => '0.50']]);
        } finally {
            ini_set('default_charset', $charset);
        }
        self::assertStringStartsWith('<?xml version="1.0" encoding="UTF-8"?>', $xml);
        self::assertStringContainsString('&lt;tag&gt;', $xml);
        self::assertStringContainsString('&quot;double&quot;', $xml);
        self::assertStringContainsString('&apos;single&apos;', $xml);
        self::assertStringContainsString('&amp;amp;', $xml);
        self::assertStringContainsString('&amp;#65;', $xml);
        self::assertSame($loc, $xpath->evaluate('string(/s:urlset/s:url/s:loc)'));
        self::assertSame('2026-12-18T12:34:56+02:00', $xpath->evaluate('string(/s:urlset/s:url/s:lastmod)'));
        self::assertSame('weekly', $xpath->evaluate('string(/s:urlset/s:url/s:changefreq)'));
        self::assertSame('0.50', $xpath->evaluate('string(/s:urlset/s:url/s:priority)'));
        self::assertSame(1.0, $xpath->evaluate('count(/s:urlset/s:url)'));
        self::assertSame(4.0, $xpath->evaluate('count(/s:urlset/s:url/*)'));
    }

    /**
     * XML-valid whitespace is preserved as data rather than line-ending-normalized.
     *
     * This tests encoding only; it does not declare these strings valid crawl URLs.
     *
     * @since 1.4.0
     */
    public function testXmlCharacterReferencesPreserveCarriageReturns(): void
    {
        $loc = "https://example.test/A\rB\nC\tD";
        [$xml, $xpath] = $this->write([['loc' => $loc]]);
        self::assertStringContainsString('A&#13;B', $xml);
        self::assertSame($loc, $xpath->evaluate('string(/s:urlset/s:url/s:loc)'));
    }

    /**
     * Valid metadata remains exact; invalid optional values omit only their own element.
     *
     * @param string $field Optional protocol element.
     * @param mixed $value Raw caller value.
     * @param string|null $expected Valid lexical output, or omitted field.
     * @since 1.4.0
     */
    #[DataProvider('metadata')]
    public function testMetadataValidation(string $field, mixed $value, ?string $expected): void
    {
        $row = ['loc' => 'https://example.test/Stable', 'lastmod' => '2026-12-18', 'changefreq' => 'weekly', 'priority' => '0.5'];
        $row[$field] = $value;
        [, $xpath] = $this->write([$row]);
        self::assertSame(1.0, $xpath->evaluate('count(/s:urlset/s:url)'));
        self::assertSame('https://example.test/Stable', $xpath->evaluate('string(/s:urlset/s:url/s:loc)'));
        foreach (['lastmod', 'changefreq', 'priority'] as $name) {
            $text = $name === $field ? $expected : $row[$name];
            self::assertSame($text === null ? 0.0 : 1.0, $xpath->evaluate('count(/s:urlset/s:url/s:' . $name . ')'));
            if ($text !== null) { self::assertSame($text, $xpath->evaluate('string(/s:urlset/s:url/s:' . $name . ')')); }
        }
    }

    /**
     * Cover calendar/timezone boundaries, exact enum values and decimal numeric types.
     *
     * @return iterable<string, array{string, mixed, string|null}>
     * @since 1.4.0
     */
    public static function metadata(): iterable
    {
        foreach (['0001-01-01', '9999-12-31', '2000-02-29', '2024-02-29', '2026-12-18T00:00:00Z',
            '2026-12-18T23:59:59.123456789Z', '2026-12-18T12:34:56+14:00', '2026-12-18T12:34:56-14:00',
            '2026-12-18T12:34:56+05:45', '2026-12-18T12:34:56-00:00'] as $date) {
            yield 'date valid ' . $date => ['lastmod', $date, $date];
        }
        foreach (['0000-01-01', '1900-02-29', '2026-02-29', '2026-04-31', '2026-00-10', '2026-13-10', '2026-01-00',
            '2026-1-01', '18.12.2026', 'tomorrow', '2026-12-18T24:00:00Z', '2026-12-18T12:60:00Z',
            '2026-12-18T12:34:60Z', '2026-12-18T12:34:56', '2026-12-18T12:34Z', '2026-12-18 12:34:56Z',
            '2026-12-18T12:34:56+14:01', '2026-12-18T12:34:56+15:00', '2026-12-18T12:34:56+01:60',
            '2026-12-18T12:34:56+0200', '2026-12-18T12:34:56.Z', ' 2026-12-18', "2026-12-18\n",
            '</lastmod><url><loc>injected</loc></url><lastmod>'] as $date) {
            yield 'date invalid ' . bin2hex($date) => ['lastmod', $date, null];
        }
        foreach (['always', 'hourly', 'daily', 'weekly', 'monthly', 'yearly', 'never'] as $frequency) {
            yield 'frequency ' . $frequency => ['changefreq', $frequency, $frequency];
        }
        foreach (['Weekly', 'WEEKLY', 'sometimes', ' weekly', "weekly\n", 'weekly&amp;daily', '</changefreq><extra/>'] as $frequency) {
            yield 'frequency invalid ' . bin2hex($frequency) => ['changefreq', $frequency, null];
        }
        foreach (['0', '0.0', '0.00000000000000000001', '0.12345678901234567890', '0.99999999999999999999', '1', '1.000'] as $priority) {
            yield 'priority decimal ' . $priority => ['priority', $priority, $priority];
        }
        yield 'priority int zero' => ['priority', 0, '0'];
        yield 'priority int one' => ['priority', 1, '1'];
        yield 'priority float half' => ['priority', 0.5, '0.5'];
        yield 'priority float one' => ['priority', 1.0, '1.0'];
        yield 'priority float negative zero' => ['priority', -0.0, '0.0'];
        yield 'priority scientific native float' => ['priority', 1.0e-6, '0.0000010'];
        yield 'priority subnormal native float' => ['priority', 5.0e-324, '0.' . str_repeat('0', 323) . '50'];
        foreach (['-0.1', '-0', '+0.5', '.5', '00.5', '1.00000000000000000001', '2', '0,5', '0.5suffix',
            '1e-6', 'INF', 'NAN', "0.5\n", ' 0.5', '</priority><extra/>'] as $priority) {
            yield 'priority invalid ' . bin2hex($priority) => ['priority', $priority, null];
        }
        foreach ([2, -1, -0.5, 1.1, INF, -INF, NAN] as $index => $priority) {
            yield 'priority invalid native ' . $index => ['priority', $priority, null];
        }
        foreach (['lastmod', 'changefreq', 'priority'] as $field) {
            foreach ([null, '', true, false, [], ['weekly'], "invalid\xC3\x28", "invalid\0", "invalid\x01"] as $index => $value) {
                yield $field . ' wrong type or text ' . $index => [$field, $value, null];
            }
        }
    }

    /**
     * Broken required text is skipped rather than coerced, substituted or emitted as XML.
     *
     * @param mixed $loc Invalid required value.
     * @since 1.4.0
     */
    #[DataProvider('invalidLocations')]
    public function testInvalidLocDoesNotPoisonOtherEntries(mixed $loc): void
    {
        [, $xpath] = $this->write([['loc' => $loc], ['loc' => 'https://example.test/Good', 'priority' => 0]]);
        self::assertSame(1.0, $xpath->evaluate('count(/s:urlset/s:url)'));
        self::assertSame('https://example.test/Good', $xpath->evaluate('string(/s:urlset/s:url/s:loc)'));
        self::assertNull(SitemapXml::entry(['loc' => $loc]));
    }

    /**
     * Supply invalid encodings, forbidden XML characters and non-text types.
     *
     * @return array<string, array{mixed}>
     * @since 1.4.0
     */
    public static function invalidLocations(): array
    {
        return ['null' => [null], 'empty' => [''], 'int' => [12], 'true' => [true], 'array' => [['url']],
            'bad UTF8' => ["https://example.test/\xC3\x28"], 'NUL' => ["\0https://example.test/Bad"],
            'C0' => ["https://example.test/\x01"], 'vertical tab' => ["https://example.test/\x0B"],
            'surrogate' => ["https://example.test/\xED\xA0\x80"], 'FFFE' => ["https://example.test/\xEF\xBF\xBE"],
            'FFFF' => ["https://example.test/\xEF\xBF\xBF"], 'out of Unicode range' => ["https://example.test/\xF4\x90\x80\x80"]];
    }

    /**
     * Existing root normalization and first-entry deduplication survive metadata validation.
     *
     * No default date/frequency/priority is invented for a sparse entry.
     *
     * @since 1.4.0
     */
    public function testSparseEntriesNormalizationDuplicatesAndMalformedRows(): void
    {
        [, $xpath] = $this->write([null, false, 'bad', 12, [], ['unknown' => 'ignored'], ['loc' => '  '],
            ['loc' => ' https://example.test ', 'lastmod' => 'invalid', 'unknown' => '<extra/>'],
            ['loc' => 'https://example.test/', 'lastmod' => '2026-12-18'],
            ['loc' => 'https://example.test/Case?x=1&x=2'], ['loc' => 'https://example.test/case']]);
        self::assertSame(3.0, $xpath->evaluate('count(/s:urlset/s:url)'));
        self::assertSame('https://example.test/', $xpath->evaluate('string(/s:urlset/s:url[1]/s:loc)'));
        self::assertSame(0.0, $xpath->evaluate('count(/s:urlset/s:url[1]/*[not(self::s:loc)])'));
        self::assertSame('https://example.test/Case?x=1&x=2', $xpath->evaluate('string(/s:urlset/s:url[2]/s:loc)'));
        self::assertSame(0.0, $xpath->evaluate('count(//*[local-name()="extra"])'));
    }

    /**
     * Caller objects in any field must not execute string conversions during validation.
     *
     * @since 1.4.0
     */
    public function testObjectsAreNotStringified(): void
    {
        $value = new class {
            /**
             * Fail immediately if the serializer tries to coerce caller data.
             *
             * @return string Never returned.
             * @since 1.4.0
             */
            public function __toString(): string { throw new \LogicException('Unexpected conversion.'); }
        };
        [, $xpath] = $this->write([['loc' => $value], ['loc' => 'https://example.test/Good', 'lastmod' => $value, 'changefreq' => $value, 'priority' => $value]]);
        self::assertSame(1.0, $xpath->evaluate('count(/s:urlset/s:url)'));
        self::assertSame(1.0, $xpath->evaluate('count(/s:urlset/s:url/*)'));
    }

    /**
     * Produce and parse a complete empty urlset when no entry can be included.
     *
     * @since 1.4.0
     */
    public function testEmptySitemapRemainsWellFormed(): void
    {
        [, $xpath] = $this->write([]);
        self::assertSame(1.0, $xpath->evaluate('count(/s:urlset)'));
        self::assertSame(0.0, $xpath->evaluate('count(/s:urlset/s:url)'));
    }

    /**
     * Execute the real controller writer and parse only the resulting owned XML string.
     *
     * No NOENT/DTDLOAD flags or external entities are enabled; NONET blocks network
     * access even if a structural regression were to inject a document declaration.
     *
     * @param array $rows Raw caller fixtures.
     * @return array{string, DOMXPath} Complete XML and namespaced query context.
     * @since 1.4.0
     */
    private function write(array $rows): array
    {
        $controller = new class(dirname($this->file)) extends sSeoController {
            /** Keep the real XML controller on an explicit disposable root. @since 1.4.0 */
            public function __construct(private string $root) {}
            /** Avoid CMS construction while using the production path/publication policy. @since 1.4.0 */
            protected function sitemapWriter(): SitemapFileWriter { return new SitemapFileWriter($this->root, $this->root . '/storage'); }
            /** Keep protocol defaults without booting the config/application container. @since 1.4.0 */
            protected function sitemapWriteLimits(): mixed { return []; }
        };
        $controller->writeSitemap($this->file, $rows);
        $xml = file_get_contents($this->file);
        self::assertIsString($xml);
        $document = new DOMDocument();
        self::assertTrue($document->loadXML($xml, LIBXML_NONET));
        self::assertNull($document->doctype);
        $xpath = new DOMXPath($document);
        $xpath->registerNamespace('s', 'http://www.sitemaps.org/schemas/sitemap/0.9');
        return [$xml, $xpath];
    }
}
