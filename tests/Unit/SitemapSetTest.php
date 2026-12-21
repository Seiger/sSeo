<?php

namespace Seiger\sSeo\Tests\Unit;

use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Seiger\sSeo\Support\SitemapDocument;
use Seiger\sSeo\Support\SitemapFileWriter;
use Seiger\sSeo\Support\SitemapParts;
use Seiger\sSeo\Support\SitemapReadException;
use Seiger\sSeo\Support\SitemapWriteException;
use Seiger\sSeo\Support\SitemapWriteLimitExceeded;
use Seiger\sSeo\Support\Sitemaper;
use Seiger\sSeo\Tests\Fixtures\Sitemap\Context;
use Seiger\sSeo\Tests\Fixtures\Sitemap\Probe;

require_once dirname(__DIR__) . '/Fixtures/SitemapContext.php';

/** Exercise immutable multipart publication, both local parsers and retention using only owned files. @since 1.4.0 */
class SitemapSetTest extends TestCase
{
    private string $root;
    private array $previous;

    /** Isolate cache/parser state and private publication roots. @since 1.4.0 */
    protected function setUp(): void
    {
        $context = new \ReflectionClass(Context::class);
        $runtime = new \ReflectionProperty(Sitemaper::class, 'runtime');
        $this->previous = [Cache::getFacadeRoot(), $runtime->getValue(), $context->getStaticProperties()];
        foreach ($context->getDefaultProperties() as $key => $value) { $context->getProperty($key)->setValue(null, $value); }
        $runtime->setValue(null, []); Cache::swap(new Repository(new ArrayStore()));
        $this->root = sys_get_temp_dir() . '/sseo-set-' . bin2hex(random_bytes(12)); mkdir($this->root, 0700);
        Context::$directories = [$this->root];
    }

    /** Remove only owned artifacts and restore global fixture/cache state. @since 1.4.0 */
    protected function tearDown(): void
    {
        $entries = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($entries as $entry) { if ($entry->isDir() && !$entry->isLink()) { rmdir($entry->getPathname()); } else { unlink($entry->getPathname()); } }
        rmdir($this->root); Cache::swap($this->previous[0]);
        (new \ReflectionProperty(Sitemaper::class, 'runtime'))->setValue(null, $this->previous[1]);
        foreach ($this->previous[2] as $key => $value) { (new \ReflectionProperty(Context::class, $key))->setValue(null, $value); }
    }

    /** Public HTTP locs map only annotated siblings; warm/root/old-index counts remain current after replacement. @since 1.4.0 */
    #[DataProvider('layoutsAndParsers')]
    public function testPublishAndRead(bool $site, bool $parser): void
    {
        Context::$xmlReader = $parser; $writer = $this->writer(); $file = $this->file($writer, $site);
        $a = $writer->begin($file); $document = $this->document(5);
        try { self::assertSame(3, $document->partCount()); self::assertTrue($writer->publishDocument($file, $document, $a, 'https://example.test/Sub/')); }
        finally { $document->close(); }
        $index = file_get_contents($file); $names = $this->names($index);
        self::assertCount(3, $names); self::assertStringNotContainsString($this->root, $index);
        foreach ($names as $number => $name) {
            self::assertTrue(SitemapParts::isName($name));
            self::assertStringContainsString('https://example.test/Sub/' . $name, $index);
            $part = file_get_contents(dirname($file) . '/' . $name);
            self::assertSame($number === 2 ? 1 : 2, substr_count($part, '<url>'));
            self::assertSame(dirname($file) . DIRECTORY_SEPARATOR . $name, $writer->publicPath($name, $site ? 'alpha' : null));
        }
        self::assertSame(5, Probe::count($file)); self::assertSame(5, Probe::count($file));
        self::assertCount(5, iterator_to_array(Probe::eachUrl($file), false));
        // A reader may already hold the old index when another generation publishes.
        $old = dirname($file) . '/captured-index.xml'; file_put_contents($old, $index);
        $next = $writer->begin($file); $document = $this->document(7);
        try { self::assertTrue($writer->publishDocument($file, $document, $next, 'https://example.test/Sub/')); }
        finally { $document->close(); }
        self::assertSame(7, Probe::count($file)); self::assertSame(5, Probe::count($old));
        foreach ($names as $name) { self::assertFileExists(dirname($file) . '/' . $name); }
        // A small replacement is a plain urlset; the previous set is still readable.
        $document = $this->document(1);
        try { self::assertTrue($writer->publishDocument($file, $document, $writer->begin($file))); }
        finally { $document->close(); }
        self::assertStringContainsString('<urlset ', file_get_contents($file)); self::assertSame(1, Probe::count($file));
        self::assertSame(5, Probe::count($old));
    }

    /** @return iterable<string,array{bool,bool}> Both owning layouts and both real parsers. @since 1.4.0 */
    public static function layoutsAndParsers(): iterable
    {
        foreach ([false, true] as $site) { foreach ([false, true] as $parser) { yield "site=$site parser=$parser" => [$site, $parser]; } }
    }

    /** Any part/index stage failure preserves every old file and cleans only unpublished new parts. @since 1.4.0 */
    #[DataProvider('publicationFailures')]
    public function testPublicationFailure(string $function, int $stage, bool $site): void
    {
        $writer = $this->writer(); $file = $this->file($writer, $site); $document = $this->document(5);
        try { $writer->publishDocument($file, $document, $writer->begin($file), 'https://example.test/'); }
        finally { $document->close(); }
        $before = $this->snapshot(dirname($file)); $current = $writer->begin($file);
        $writer->stages = 0; $writer->failure = [$function, $stage]; $document = $this->document(7);
        try {
            try { $writer->publishDocument($file, $document, $current, 'https://example.test/'); self::fail('Expected checked publication failure'); }
            catch (SitemapWriteException) { self::assertSame($before, $this->snapshot(dirname($file))); }
        } finally { $document->close(); }
        self::assertSame([], glob(dirname($file) . '/.*.tmp')); self::assertSame(5, Probe::count($file));
    }

    /** @return iterable<string,array{string,int,bool}> Early/later parts and final index across native write phases. @since 1.4.0 */
    public static function publicationFailures(): iterable
    {
        foreach ([false, true] as $site) {
            foreach ([['fopen', 1], ['fwrite', 2], ['chmod', 2], ['fflush', 3], ['fsync', 4], ['fclose', 5], ['rename', 1], ['rename', 2], ['rename', 5]] as [$function, $stage]) {
                yield "$function stage=$stage site=$site" => [$function, $stage, $site];
            }
        }
    }

    /** An admitted failed newer set never revives an older one; all stages hold the root publication lock. @since 1.4.0 */
    public function testGenerationFenceAndLock(): void
    {
        $writer = $this->writer(); $file = $writer->rootDestination(); file_put_contents($file, 'old XML');
        $a = $writer->begin($file); $b = $writer->begin($file); $document = $this->document(5);
        try {
            $writer->observe = static function () use ($file): void {
                $lock = fopen($file . '.lock', 'c+b'); self::assertFalse(flock($lock, LOCK_EX | LOCK_NB)); fclose($lock);
                self::assertSame('old XML', file_get_contents($file));
            };
            $writer->failure = ['rename', 2];
            try { $writer->publishDocument($file, $document, $b, 'https://example.test/'); self::fail('Expected newer failure'); }
            catch (SitemapWriteException) { self::assertSame('old XML', file_get_contents($file)); }
            $writer->failure = null; $writer->observe = null;
            self::assertFalse($writer->publishDocument($file, $document, $a, 'https://example.test/'));
            self::assertSame([], glob($this->root . '/sitemap-*.xml'));
            self::assertTrue($writer->publishDocument($file, $document, $writer->begin($file), 'https://example.test/'));
        } finally { $document->close(); }
    }

    /** A namespace collision never overwrites an existing immutable part or changes the old root. @since 1.4.0 */
    public function testImmutableCollision(): void
    {
        $writer = new class($this->root, $this->root) extends SitemapFileWriter {
            /** Force a deterministic collision, retaining real path and publication policy. @since 1.4.0 */
            protected function partToken(): string { return str_repeat('a', 32); }
        };
        $file = $writer->rootDestination(); $part = $this->root . '/sitemap-' . str_repeat('a', 32) . '-1.xml';
        file_put_contents($file, 'old root'); file_put_contents($part, 'old immutable part');
        $document = $this->document(3);
        try {
            try { $writer->publishDocument($file, $document, $writer->begin($file), 'https://example.test/'); self::fail('Expected immutable name collision'); }
            catch (SitemapWriteException) { self::assertSame('old root', file_get_contents($file)); }
            self::assertSame('old immutable part', file_get_contents($part));
            self::assertSame([], glob($this->root . '/.*.tmp'));
        } finally { $document->close(); }
    }

    /** Final duplicate replacements determine exact byte boundaries; an oversized entry cannot be split. @since 1.4.0 */
    public function testByteSplittingAndDuplicates(): void
    {
        $single = $this->document(1); $size = strlen(implode('', iterator_to_array($single->chunks(), false))); $single->close();
        $document = new SitemapDocument(['max_bytes' => $size], true, []);
        try {
            for ($id = 0; $id < 3; $id++) { $loc = 'https://example.test/' . $id; $document->add($loc, $loc, ['priority' => '0.500000000000000']); $document->add($loc, $loc, []); }
            self::assertSame(3, $document->partCount());
            for ($part = 0; $part < 3; $part++) { self::assertSame($size, strlen(implode('', iterator_to_array($document->chunks($part), false)))); }
            $document->add('https://example.test/long', 'https://example.test/long', []);
            try { $document->validate(); self::fail('Expected entry too large for one part'); }
            catch (SitemapWriteLimitExceeded $exception) { self::assertSame('max_bytes', $exception->limit); }
        } finally { $document->close(); }
        $document = new SitemapDocument(['max_urls' => 1], false, ['max_parts' => 1]);
        try {
            $document->add('A', 'A', []); $document->add('B', 'B', []);
            try { $document->validate(); self::fail('Expected part count bound'); }
            catch (SitemapWriteLimitExceeded $exception) { self::assertSame('max_parts', $exception->limit); }
        } finally { $document->close(); }
    }

    /** The real 50,000-URL protocol boundary produces a second part rather than hitting the old aggregate cap. @since 1.4.0 */
    public function testProtocolUrlBoundary(): void
    {
        $document = new SitemapDocument([], false, []);
        try {
            for ($id = 0; $id <= 50000; $id++) { $loc = 'https://example.test/' . $id; $document->add($loc, $loc, []); }
            self::assertSame(2, $document->partCount()); $counts = [];
            for ($part = 0; $part < 2; $part++) {
                $count = 0;
                foreach ($document->chunks($part) as $chunk) { if (str_starts_with($chunk, '    <url>')) { $count++; } }
                $counts[] = $count;
            }
            self::assertSame([50000, 1], $counts);
        } finally { $document->close(); }
    }

    /** A missing annotated child is an incomplete traversal, while unannotated HTTP locs remain unfetched. @since 1.4.0 */
    #[DataProvider('parsers')]
    public function testNarrowLocalMappingAndMissingPart(bool $parser): void
    {
        Context::$xmlReader = $parser; $writer = $this->writer(); $file = $writer->rootDestination(); $document = $this->document(3);
        try { $writer->publishDocument($file, $document, $writer->begin($file), 'https://example.test/'); }
        finally { $document->close(); }
        $index = file_get_contents($file); $names = $this->names($index);
        self::assertSame(3, Probe::count($file));
        file_put_contents($file, preg_replace('/<\?sseo-local-v1.*?\?>/s', '', $index));
        self::assertSame(0, Probe::count($file));
        file_put_contents($file, str_replace(SitemapParts::PI_TARGET, 'other-instruction', $index)); self::assertSame(0, Probe::count($file));
        file_put_contents($file, preg_replace('/(<\?sseo-local-v1 )[^?]+(\?>)/', '$1../outside.xml$2', $index));
        self::assertSame(0, Probe::count($file));
        file_put_contents($file, str_replace('https://example.test/', 'file:///', $index)); self::assertSame(0, Probe::count($file));
        file_put_contents($file, $index); unlink($this->root . '/' . $names[1]);
        foreach (['count', 'eachUrl'] as $method) {
            try { $result = Probe::$method($file); if ($result instanceof \Generator) { iterator_to_array($result); } self::fail('Expected missing part failure'); }
            catch (SitemapReadException $exception) { self::assertSame('source_read', $exception->reason); }
        }
        self::assertSame([], Context::$wrapperAttempts);
    }

    /** @return array<string,array{bool}> Native XMLReader and bounded fallback. @since 1.4.0 */
    public static function parsers(): array { return ['XMLReader' => [true], 'fallback' => [false]]; }

    /** Public part selection cannot fall through from a site's own index to the root set. @since 1.4.0 */
    public function testPublicPathIsolation(): void
    {
        $writer = $this->writer(); $name = 'sitemap-' . str_repeat('a', 32) . '-1.xml';
        file_put_contents($this->root . '/sitemap.xml', 'root'); file_put_contents($this->root . '/' . $name, 'root part');
        self::assertSame($this->root . DIRECTORY_SEPARATOR . $name, $writer->publicPath($name, 'alpha'));
        mkdir($this->root . '/storage/alpha', 0700, true); file_put_contents($this->root . '/storage/alpha/sitemap.xml', 'site');
        self::assertNull($writer->publicPath($name, 'alpha'));
        foreach (['../sitemap.xml', 'sitemap.xml.lock', '.sitemap.xml.tmp', rawurlencode('../sitemap.xml'), 'sitemap-a-1.xml'] as $bad) { self::assertNull($writer->publicPath($bad, 'alpha')); }
        $this->expectException(\InvalidArgumentException::class); $writer->publicPath($name, '../other');
    }

    /** Public URLs use registered origins/WWW policy and index metadata remains schema-compatible processing instructions. @since 1.4.0 */
    public function testPublicIndexContract(): void
    {
        self::assertSame('https://www.example.test/Sub/', SitemapParts::registeredBase('https://example.test/Sub/', ['https://EXAMPLE.test:443'], 2));
        self::assertNull(SitemapParts::registeredBase('https://attacker.test/Sub/', ['https://example.test']));
        foreach (['javascript:x', '//example.test/', 'https://u:p@example.test/', 'https://example.test/?q=1', 'https://example.test/#f', 'https://example.test/a/../'] as $bad) {
            self::assertNull(SitemapParts::base($bad));
        }
        $name = 'sitemap-' . str_repeat('a', 32) . '-1.xml';
        $index = SitemapParts::index([$name], 'https://example.test/Sub/');
        $parsed = new \DOMDocument(); self::assertTrue($parsed->loadXML($index, LIBXML_NONET));
        // A narrow independently written protocol shape rejects unknown attributes;
        // PIs are ignored by schema validation and never change public loc text.
        $schema = '<xs:schema xmlns:xs="http://www.w3.org/2001/XMLSchema" targetNamespace="http://www.sitemaps.org/schemas/sitemap/0.9" elementFormDefault="qualified">'
            . '<xs:element name="sitemapindex"><xs:complexType><xs:sequence><xs:element name="sitemap" maxOccurs="50000"><xs:complexType><xs:sequence>'
            . '<xs:element name="loc" type="xs:anyURI"/></xs:sequence></xs:complexType></xs:element></xs:sequence></xs:complexType></xs:element></xs:schema>';
        self::assertTrue($parsed->schemaValidateSource($schema));
        self::assertSame('https://example.test/Sub/' . $name, $parsed->getElementsByTagName('loc')->item(0)->textContent);
        $this->expectException(\InvalidArgumentException::class);
        SitemapParts::index([$name], 'https://example.test/' . str_repeat('a', 2048) . '/');
    }

    /** Malformed aggregate settings fail closed without scalar coercion. @since 1.4.0 */
    #[DataProvider('invalidLimits')]
    public function testInvalidSplitLimits(mixed $limits): void
    {
        $this->expectException(\InvalidArgumentException::class); SitemapParts::limits($limits);
    }

    /** @return iterable<string,array{mixed}> Unknown keys/types and values outside finite aggregate bounds. @since 1.4.0 */
    public static function invalidLimits(): iterable
    {
        foreach ([false, '1000', ['unknown' => 1], ['max_parts' => 0], ['max_parts' => 1001], ['max_parts' => '2'], ['max_total_urls' => null], ['max_total_urls' => 1000001]] as $key => $value) { yield (string)$key => [$value]; }
    }

    /** Produce small deterministic entries with a two-URL per-part cap. @since 1.4.0 */
    private function document(int $count): SitemapDocument
    {
        $document = new SitemapDocument(['max_urls' => 2], true, []);
        for ($id = 0; $id < $count; $id++) { $loc = 'https://example.test/' . $id; $document->add($loc, $loc, []); }
        return $document;
    }

    /** Bind all publication and fault injection to this owned tree. @since 1.4.0 */
    private function writer(): MultipartObservedWriter { return new MultipartObservedWriter($this->root, $this->root . '/storage'); }
    /** Select the fixed root/site target. @since 1.4.0 */
    private function file(SitemapFileWriter $writer, bool $site): string { return $site ? $writer->siteDestination('alpha') : $writer->rootDestination(); }
    /** Return only public part basenames from an actual generated index. @since 1.4.0 */
    private function names(string $xml): array
    {
        $parsed = new \DOMDocument(); self::assertTrue($parsed->loadXML($xml, LIBXML_NONET)); self::assertSame('sitemapindex', $parsed->documentElement->localName);
        $names = []; foreach ($parsed->getElementsByTagName('loc') as $loc) { $names[] = basename($loc->textContent); } return $names;
    }
    /** Snapshot only published XML, excluding coordination metadata changed by a new admission. @since 1.4.0 */
    private function snapshot(string $directory): array
    {
        $files = []; foreach (glob($directory . '/*.xml') as $file) { $files[basename($file)] = file_get_contents($file); } ksort($files); return $files;
    }
}

/** Fail one selected native stage while retaining the real shared lock and atomic transport. @since 1.4.0 */
class MultipartObservedWriter extends SitemapFileWriter
{
    public int $stages = 0;
    public ?array $failure = null;
    public ?\Closure $observe = null;
    /** Observe/fail actual staged file operations, ignoring root-lock acquisition and metadata. @since 1.4.0 */
    protected function io(string $function, mixed ...$arguments): mixed
    {
        if ($function === 'fopen' && ($arguments[1] ?? '') === 'x+b') { $this->stages++; }
        if (in_array($function, ['fwrite', 'fflush', 'fsync', 'rename'], true) && $this->observe !== null) { ($this->observe)(); }
        if ($this->failure === [$function, $this->stages]) { return false; }
        return parent::io($function, ...$arguments);
    }
}
