<?php

namespace Seiger\sSeo\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Seiger\sSeo\Support\SitemapFileWriter;
use Seiger\sSeo\Support\SitemapGeneration;
use Seiger\sSeo\Support\SitemapWriteException;

/** Check durable generation ordering and failure policy using only owned local files. @since 1.4.0 */
class SitemapGenerationTest extends TestCase
{
    private string $root;
    private const OLD = '<?xml version="1.0"?><urlset><url><loc>old</loc></url></urlset>';
    private const NEW = '<?xml version="1.0"?><urlset><url><loc>new</loc></url></urlset>';

    /** Allocate an existing private anchor for each independent generation scenario. @since 1.4.0 */
    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/sseo-generation-' . bin2hex(random_bytes(12));
        mkdir($this->root, 0700);
    }

    /** Remove owned entries without following directory symlinks. @since 1.4.0 */
    protected function tearDown(): void
    {
        $entries = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($entries as $entry) {
            if ($entry->isDir() && !$entry->isLink()) { rmdir($entry->getPathname()); }
            else { unlink($entry->getPathname()); }
        }
        rmdir($this->root);
    }

    /** A slower old attempt never replaces the newer result, on root and site layouts. @since 1.4.0 */
    #[DataProvider('layouts')]
    public function testNewerPublicationSupersedesEarlierAttempt(bool $site): void
    {
        $writer = $this->writer();
        $file = $site ? $writer->siteDestination('alpha') : $writer->rootDestination();
        $a = $writer->begin($file);
        $lock = stat($file . '.lock');
        self::assertFileDoesNotExist($file);
        $b = $this->writer()->begin($file);
        self::assertNotSame($a->stamp, $b->stamp);
        self::assertTrue($writer->publishGeneration($b, self::NEW));
        self::assertFalse($this->writer()->publishGeneration($a, self::OLD));
        self::assertSame(self::NEW, file_get_contents($file));
        clearstatcache(true, $file . '.lock');
        self::assertSame($lock['ino'], stat($file . '.lock')['ino']);
        self::assertSame([], glob(dirname($file) . '/.*.tmp'));
    }

    /** Failure after a newer registration never revives old work; a fresh attempt recovers. @since 1.4.0 */
    #[DataProvider('failureStates')]
    public function testNewerFailureRetainsLastPublishedXml(bool $existing, bool $failPublication): void
    {
        $file = $this->root . '/sitemap.xml';
        if ($existing) { file_put_contents($file, self::OLD); }
        $writer = $this->writer();
        $a = $writer->begin($file);
        $b = $writer->begin($file);
        if ($failPublication) {
            $broken = $this->writer();
            $broken->failXmlRename = true;
            try { $broken->publishGeneration($b, self::NEW); self::fail('Expected failed publication'); }
            catch (SitemapWriteException) { self::assertSame([], glob($this->root . '/.*.tmp')); }
        }
        // Otherwise model a query/serialization failure: B never reaches publication.
        self::assertFalse($writer->publishGeneration($a, self::NEW));
        if ($existing) { self::assertSame(self::OLD, file_get_contents($file)); }
        else { self::assertFileDoesNotExist($file); }
        $c = $writer->begin($file);
        self::assertTrue($writer->publishGeneration($c, self::NEW));
        self::assertFalse($writer->publishGeneration($b, self::OLD));
        self::assertSame(self::NEW, file_get_contents($file));
    }

    /** @return iterable<string,array{bool,bool}> Initial/existing file with early or write failure. @since 1.4.0 */
    public static function failureStates(): iterable
    {
        foreach ([false, true] as $exists) {
            foreach ([false, true] as $publication) { yield "existing=$exists publication=$publication" => [$exists, $publication]; }
        }
    }

    /** A direct prepared-data writer invalidates pending tokens under the same lock. @since 1.4.0 */
    public function testDirectPublicationParticipatesInCoordination(): void
    {
        $file = $this->root . '/sitemap.xml';
        $writer = $this->writer();
        $a = $writer->begin($file);
        $writer->publish($file, self::NEW);
        self::assertFalse($writer->publishGeneration($a, self::OLD));
        self::assertSame(self::NEW, file_get_contents($file));
    }

    /** The latest token can retry a failed write, but cannot retry after a newer begin. @since 1.4.0 */
    public function testLatestTokenCanRetryUntilSuperseded(): void
    {
        $writer = $this->writer(); $file = $this->root . '/sitemap.xml';
        file_put_contents($file, self::OLD);
        $a = $writer->begin($file); $writer->failXmlRename = true;
        try { $writer->publishGeneration($a, self::NEW); self::fail('Expected write failure'); }
        catch (SitemapWriteException) { self::assertSame(self::OLD, file_get_contents($file)); }
        $writer->failXmlRename = false;
        self::assertTrue($writer->publishGeneration($a, self::NEW));
        $writer->begin($file);
        self::assertFalse($writer->publishGeneration($a, self::OLD));
        self::assertSame(self::NEW, file_get_contents($file));
    }

    /** State check and XML staging both retain exclusive ownership of the same inode. @since 1.4.0 */
    public function testFencedReplacementKeepsTheLockThroughRename(): void
    {
        $file = $this->root . '/sitemap.xml'; file_put_contents($file, self::OLD);
        $writer = $this->writer(); $token = $writer->begin($file);
        $writer->observeXml = function (string $function) use ($file): void {
            if (!in_array($function, ['fwrite', 'fflush', 'fsync', 'rename'], true)) { return; }
            $lock = fopen($file . '.lock', 'c+b');
            self::assertFalse(flock($lock, LOCK_EX | LOCK_NB)); fclose($lock);
            self::assertSame(self::OLD, file_get_contents($file));
        };
        self::assertTrue($writer->publishGeneration($token, self::NEW));
        self::assertSame(self::NEW, file_get_contents($file));
    }

    /** Different site files coordinate independently, and handles never select a foreign root. @since 1.4.0 */
    public function testIndependentSitesAndBoundTargets(): void
    {
        $writer = $this->writer();
        $a = $writer->begin($writer->siteDestination('alpha'));
        $b = $writer->begin($writer->siteDestination('beta'));
        self::assertTrue($writer->publishGeneration($b, self::NEW));
        self::assertTrue($writer->publishGeneration($a, self::OLD));
        $forged = new SitemapGeneration($b->file, $a->stamp);
        self::assertFalse($writer->publishGeneration($forged, self::OLD));
        self::assertSame(self::NEW, file_get_contents($b->file));
        $foreign = new SitemapFileWriter($this->root . '/other', $this->root . '/other-storage');
        $this->expectException(\InvalidArgumentException::class);
        $foreign->publishGeneration($a, self::NEW);
    }

    /** Damaged/empty state denies old tokens and a new checked registration repairs it. @since 1.4.0 */
    #[DataProvider('damagedStates')]
    public function testCorruptStateFailsClosedAndNewBeginRecovers(string $state): void
    {
        $writer = $this->writer();
        $file = $this->root . '/sitemap.xml';
        file_put_contents($file, self::OLD);
        $a = $writer->begin($file);
        file_put_contents($file . '.lock', $state);
        try { $writer->publishGeneration($a, self::NEW); self::fail('Expected damaged state rejection'); }
        catch (SitemapWriteException) { self::assertSame(self::OLD, file_get_contents($file)); }
        $b = $writer->begin($file);
        self::assertTrue($writer->publishGeneration($b, self::NEW));
        self::assertFalse($writer->publishGeneration($a, self::OLD));
    }

    /** @return array<string,array{string}> Empty, partial, wrong-format and oversized states. @since 1.4.0 */
    public static function damagedStates(): array
    {
        return ['empty' => [''], 'partial' => ['sseo-generation-v1:abc'], 'foreign' => ['another-format'], 'oversized' => [str_repeat('x', 500)]];
    }

    /** Registration failures never admit a handle or change XML; later registration is possible. @since 1.4.0 */
    #[DataProvider('registrationFailures')]
    public function testRegistrationIoFailure(string $function, int $call, mixed $result): void
    {
        $writer = $this->writer();
        $file = $this->root . '/sitemap.xml';
        file_put_contents($file, self::OLD);
        $writer->metaChunk = 5;
        $writer->metaFailure = [$function, $call, $result];
        try { $writer->begin($file); self::fail('Expected registration failure'); }
        catch (SitemapWriteException $exception) { self::assertNotNull($exception->getPrevious()); }
        self::assertSame(self::OLD, file_get_contents($file));
        $good = $this->writer();
        self::assertTrue($good->publishGeneration($good->begin($file), self::NEW));
    }

    /** @return array<string,array{string,int,mixed}> Checked metadata operations, including partial writes. @since 1.4.0 */
    public static function registrationFailures(): array
    {
        return ['rewind' => ['rewind', 1, false], 'false write' => ['fwrite', 1, false], 'partial then zero' => ['fwrite', 2, 0],
            'truncate' => ['ftruncate', 1, false], 'flush' => ['fflush', 1, false], 'sync' => ['fsync', 1, false]];
    }

    /** State-read failures leave XML unchanged and release the lock for another attempt. @since 1.4.0 */
    #[DataProvider('readFailures')]
    public function testStateReadFailure(string $function): void
    {
        $file = $this->root . '/sitemap.xml';
        file_put_contents($file, self::OLD);
        $good = $this->writer(); $a = $good->begin($file);
        $broken = $this->writer(); $broken->metaFailure = [$function, 1, false];
        try { $broken->publishGeneration($a, self::NEW); self::fail('Expected read failure'); }
        catch (SitemapWriteException) { self::assertSame(self::OLD, file_get_contents($file)); }
        self::assertTrue($good->publishGeneration($a, self::NEW));
    }

    /** @return array<string,array{string}> Native read boundaries. @since 1.4.0 */
    public static function readFailures(): array { return ['rewind' => ['rewind'], 'read' => ['stream_get_contents']]; }

    /** @return array<string,array{bool}> Root and one-segment site destinations. @since 1.4.0 */
    public static function layouts(): array { return ['root' => [false], 'site' => [true]]; }

    /** Bind every native operation to this test's explicit disposable roots. @since 1.4.0 */
    private function writer(): ObservedGenerationWriter { return new ObservedGenerationWriter($this->root, $this->root . '/storage'); }
}

/** Separate XML and metadata fault injection without replacing the generation algorithm. @since 1.4.0 */
class ObservedGenerationWriter extends SitemapFileWriter
{
    public bool $failXmlRename = false;
    public ?array $metaFailure = null;
    public array $metaCalls = [];
    public ?int $metaChunk = null;
    public ?\Closure $observeXml = null;

    /** Simulate a checked XML publication failure after real staging. @since 1.4.0 */
    protected function io(string $function, mixed ...$arguments): mixed
    {
        if ($this->observeXml !== null) { ($this->observeXml)($function); }
        return $function === 'rename' && $this->failXmlRename ? false : parent::io($function, ...$arguments);
    }

    /** Shorten native metadata writes or fail one precise metadata boundary. @since 1.4.0 */
    protected function generationIo(string $function, mixed ...$arguments): mixed
    {
        $this->metaCalls[$function] = ($this->metaCalls[$function] ?? 0) + 1;
        if ($this->metaFailure !== null && [$function, $this->metaCalls[$function]] === array_slice($this->metaFailure, 0, 2)) { return $this->metaFailure[2]; }
        if ($function === 'fwrite' && $this->metaChunk !== null) { $arguments[1] = substr($arguments[1], 0, $this->metaChunk); }
        return parent::generationIo($function, ...$arguments);
    }
}
