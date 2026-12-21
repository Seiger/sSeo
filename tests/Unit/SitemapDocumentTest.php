<?php

namespace Seiger\sSeo\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Seiger\sSeo\Support\SitemapDocument;
use Seiger\sSeo\Support\SitemapFileWriter;
use Seiger\sSeo\Support\SitemapWriteException;
use Seiger\sSeo\Support\SitemapWriteLimitExceeded;
use Seiger\sSeo\Support\SitemapXml;

/** Exercise bounded disk-backed XML with real publication, duplicate replacement and checked failures. @since 1.4.0 */
class SitemapDocumentTest extends TestCase
{
    private string $root;

    /** Allocate a private existing anchor, without CMS, HTTP or a database. @since 1.4.0 */
    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/sseo-document-' . bin2hex(random_bytes(12)); mkdir($this->root, 0700);
    }

    /** Delete only this test's files, leaving no staged publication behind. @since 1.4.0 */
    protected function tearDown(): void
    {
        foreach (glob($this->root . '/*') as $file) { unlink($file); }
        foreach (glob($this->root . '/.*.tmp') as $file) { unlink($file); }
        rmdir($this->root);
    }

    /** Raw duplicate replacement retains insertion order and the first normalized spelling. @since 1.4.0 */
    #[DataProvider('duplicateModes')]
    public function testDuplicateModes(bool $replace): void
    {
        $document = new SitemapDocument([], $replace);
        try {
            $document->add('https://example.test', 'https://example.test/', ['priority' => '0.1']);
            $document->add('https://example.test/B', 'https://example.test/B', ['changefreq' => 'weekly']);
            $document->add('https://example.test/', 'https://example.test/', ['priority' => '0.9']);
            $document->add('https://example.test', 'https://example.test/', ['priority' => '0.7']);
            $xml = implode('', iterator_to_array($document->chunks(), false));
            $parsed = new \DOMDocument(); self::assertTrue($parsed->loadXML($xml, LIBXML_NONET));
            self::assertSame(2, $parsed->getElementsByTagName('url')->length);
            self::assertSame($replace ? '0.7' : '0.1', $parsed->getElementsByTagName('priority')->item(0)->textContent);
            self::assertSame('https://example.test/B', $parsed->getElementsByTagName('loc')->item(1)->textContent);
            self::assertSame($xml, implode('', iterator_to_array($document->chunks(), false)), 'The document is replayable.');
        } finally { $document->close(); }
        $this->expectException(SitemapWriteException::class); $document->validate();
    }

    /** @return array<string,array{bool}> Prepared and generator duplicate contracts. @since 1.4.0 */
    public static function duplicateModes(): array { return ['prepared' => [false], 'generated' => [true]]; }

    /** Check byte limits on the final replacement, so an overwritten long hint does not reject valid output. @since 1.4.0 */
    public function testFinalBytesAndExactLimits(): void
    {
        $loc = 'https://example.test/';
        $empty = new SitemapDocument(); $envelope = strlen(implode('', iterator_to_array($empty->chunks(), false))); $empty->close();
        $entry = SitemapXml::entry(['loc' => $loc, 'priority' => '0.5']);
        $document = new SitemapDocument(['max_urls' => 1, 'max_bytes' => $envelope + strlen($entry)], true);
        try {
            $document->add($loc, $loc, ['priority' => '0.50000000000000000000000']);
            $document->add($loc, $loc, ['priority' => '0.5']);
            $document->validate();
            self::assertSame($envelope + strlen($entry), strlen(implode('', iterator_to_array($document->chunks(), false))));
            $document->add($loc, $loc, ['priority' => '0.50']);
            try { $document->validate(); self::fail('Expected final byte overflow'); }
            catch (SitemapWriteLimitExceeded $exception) { self::assertSame('max_bytes', $exception->limit); }
        } finally { $document->close(); }
        $document = new SitemapDocument(['max_urls' => 1]);
        try {
            $document->add($loc, $loc, []);
            try { $document->add($loc . 'next', $loc . 'next', []); self::fail('Expected early URL overflow'); }
            catch (SitemapWriteLimitExceeded $exception) { self::assertSame('max_urls', $exception->limit); }
        } finally { $document->close(); }
    }

    /** Every checked temporary I/O failure propagates before an old sitemap can be replaced. @since 1.4.0 */
    #[DataProvider('spoolFailures')]
    public function testSpoolFailure(string $function, mixed $result, bool $read): void
    {
        $file = $this->root . '/sitemap.xml'; file_put_contents($file, 'old XML');
        $document = new FaultedSitemapDocument();
        $loc = 'https://example.test/';
        try {
            if ($read) { $document->add($loc, $loc, []); }
            $document->failure = [$function, $result];
            try {
                if ($read) { (new SitemapFileWriter($this->root, $this->root))->publishDocument($file, $document); }
                else { $document->add($loc, $loc, []); }
                self::fail('Expected checked spool failure');
            } catch (SitemapWriteException $exception) { self::assertNotNull($exception->getPrevious()); }
            self::assertSame('old XML', file_get_contents($file));
            self::assertSame([], glob($this->root . '/.*.tmp'));
        } finally { $document->close(); }
        self::assertFalse($document->hasOpenStream());
    }

    /** @return iterable<string,array{string,mixed,bool}> Creation, seek, short/failed writes and staged reads. @since 1.4.0 */
    public static function spoolFailures(): iterable
    {
        yield 'create' => ['tmpfile', false, false]; yield 'seek write' => ['fseek', -1, false];
        yield 'tell' => ['ftell', false, false]; yield 'write false' => ['fwrite', false, false];
        yield 'write zero' => ['fwrite', 0, false]; yield 'seek read' => ['fseek', -1, true];
        yield 'read false' => ['fread', false, true]; yield 'read empty' => ['fread', '', true];
    }

    /** Positive short writes complete; the stream remains open only while its document owns it. @since 1.4.0 */
    public function testShortWritesAndChunkSizes(): void
    {
        $document = new FaultedSitemapDocument(); $document->shortWrites = true;
        $loc = 'https://example.test/Київ?x=' . str_repeat('&', 3000);
        try {
            $document->add($loc, $loc, ['lastmod' => '2026-12-21']);
            $chunks = iterator_to_array($document->chunks(), false);
            self::assertGreaterThan(3, count($chunks));
            foreach ($chunks as $chunk) { self::assertLessThanOrEqual(8192, strlen($chunk)); }
            $parsed = new \DOMDocument(); self::assertTrue($parsed->loadXML(implode('', $chunks), LIBXML_NONET));
            self::assertSame($loc, $parsed->getElementsByTagName('loc')->item(0)->textContent);
            self::assertTrue($document->hasOpenStream());
        } finally { $document->close(); }
        self::assertFalse($document->hasOpenStream());
    }

    /** Registered streaming writes keep the old-generation fence and retain old XML after native failure. @since 1.4.0 */
    public function testFencedPublicationAndFailure(): void
    {
        $file = $this->root . '/sitemap.xml'; file_put_contents($file, 'old XML');
        $writer = new class($this->root, $this->root) extends SitemapFileWriter {
            public bool $fail = false;
            /** Fail only the final rename after real staged copy/flush/sync. @since 1.4.0 */
            protected function io(string $function, mixed ...$arguments): mixed
            {
                return $function === 'rename' && $this->fail ? false : parent::io($function, ...$arguments);
            }
        };
        $old = $writer->begin($file); $new = $writer->begin($file);
        $document = new SitemapDocument(); $loc = 'https://example.test/'; $document->add($loc, $loc, []);
        try {
            self::assertFalse($writer->publishDocument($file, $document, $old));
            self::assertSame('old XML', file_get_contents($file)); $writer->fail = true;
            try { $writer->publishDocument($file, $document, $new); self::fail('Expected rename failure'); }
            catch (SitemapWriteException) { self::assertSame('old XML', file_get_contents($file)); }
            self::assertSame([], glob($this->root . '/.*.tmp')); $writer->fail = false;
            self::assertTrue($writer->publishDocument($file, $document, $new));
            $xml = file_get_contents($file); self::assertStringContainsString('<loc>' . $loc . '</loc>', $xml);
            $pending = $writer->begin($file); self::assertTrue($writer->publishDocument($file, $document));
            self::assertFalse($writer->publishDocument($file, $document, $pending));
        } finally { $document->close(); }
    }

    /** A native subprocess proves XML expansion stays on disk under a heap limit below its output size. @since 1.4.0 */
    public function testExpandedXmlDoesNotBecomeOneHeapString(): void
    {
        $command = [PHP_BINARY, '-d', 'error_reporting=-1', '-d', 'memory_limit=24M', dirname(__DIR__) . '/Fixtures/sitemap-memory-worker.php'];
        $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process); fclose($pipes[0]);
        $output = stream_get_contents($pipes[1]); $errors = stream_get_contents($pipes[2]);
        fclose($pipes[1]); fclose($pipes[2]); self::assertSame(0, proc_close($process)); self::assertSame('', $errors);
        $result = json_decode($output, true, 16, JSON_THROW_ON_ERROR);
        self::assertGreaterThan(24 * 1024 * 1024, $result['bytes']);
        self::assertLessThan(20 * 1024 * 1024, $result['peak']); self::assertSame(2000, $result['urls']);
    }
}

/** Inject native spool faults without changing serialization, budgets or ownership. @since 1.4.0 */
class FaultedSitemapDocument extends SitemapDocument
{
    public ?array $failure = null;
    public bool $shortWrites = false;
    /** Return one controlled failure or cap otherwise-real writes to short positive chunks. @since 1.4.0 */
    protected function io(string $function, mixed ...$arguments): mixed
    {
        if ($this->failure !== null && $this->failure[0] === $function) { return $this->failure[1]; }
        if ($function === 'fwrite' && $this->shortWrites) { $arguments[1] = substr($arguments[1], 0, 17); }
        return parent::io($function, ...$arguments);
    }
    /** Inspect ownership only, without exposing a usable temporary handle. @since 1.4.0 */
    public function hasOpenStream(): bool { return is_resource((new \ReflectionProperty(SitemapDocument::class, 'stream'))->getValue($this)); }
}
