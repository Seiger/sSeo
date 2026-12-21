<?php

namespace Seiger\sSeo\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Seiger\sSeo\Support\SeoTextConflictException;
use Seiger\sSeo\Support\SeoTextFileWriter;
use Seiger\sSeo\Support\SeoTextWriteException;

/** Verify byte/state versions and real lock-scoped comparisons on private temporary files. @since 1.4.0 */
class SeoTextVersionTest extends TestCase
{
    private string $root;

    /** Allocate separate base/storage roots without CMS, sessions or a database. @since 1.4.0 */
    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/sseo-text-version-' . bin2hex(random_bytes(12)); mkdir($this->root, 0700);
        mkdir($this->root . '/base', 0700);
    }

    /** Remove owned files and directories only, without following links. @since 1.4.0 */
    protected function tearDown(): void
    {
        $entries = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($entries as $entry) { if ($entry->isDir() && !$entry->isLink()) { rmdir($entry->getPathname()); } else { unlink($entry->getPathname()); } }
        rmdir($this->root);
    }

    /** Missing/empty/source identities are distinct while GET creates no directories or sidecars. @since 1.4.0 */
    #[DataProvider('kinds')]
    public function testSnapshotStates(string $kind): void
    {
        $writer = new SeoTextFileWriter(); $file = $this->root . '/base/' . $kind . '.txt';
        $missing = $writer->snapshot($this->root . '/base', $kind . '.txt');
        self::assertSame('', $missing['content']); self::assertTrue($writer::isVersion($missing['version']));
        self::assertFileDoesNotExist($file . '.lock');
        file_put_contents($file, ''); $empty = $writer->snapshot($this->root . '/base', $kind . '.txt');
        self::assertNotSame($missing['version'], $empty['version']); self::assertSame('', $empty['content']);
        file_put_contents($file, "literal </textarea> &amp; \$x\r\n"); chmod($file, 0444);
        $snapshot = $writer->snapshot($this->root . '/base', $kind . '.txt');
        self::assertSame("literal </textarea> &amp; \$x\r\n", $snapshot['content']);
        self::assertFileDoesNotExist($file . '.lock');
        $site = $writer->snapshot($this->root . '/storage', $kind . '.txt', 'alpha', $this->root . '/base');
        self::assertSame($snapshot['content'], $site['content']); self::assertNotSame($snapshot['version'], $site['version']);
        self::assertDirectoryDoesNotExist($this->root . '/storage');
    }

    /** A second editor cannot overwrite a successful first save, even with the same size and mtime. @since 1.4.0 */
    #[DataProvider('kinds')]
    public function testStaleVersion(string $kind): void
    {
        $writer = new SeoTextFileWriter(); $file = $this->root . '/base/' . $kind . '.txt';
        file_put_contents($file, 'old'); touch($file, 1700000000);
        $a = $writer->snapshot($this->root . '/base', $kind . '.txt'); $b = $a;
        $writer->writeIfVersion($this->root . '/base', $kind . '.txt', 'new', $a['version']); touch($file, 1700000000);
        try { $writer->writeIfVersion($this->root . '/base', $kind . '.txt', 'two', $b['version']); self::fail('Expected stale editor'); }
        catch (SeoTextConflictException) { self::assertSame('new', file_get_contents($file)); }
        self::assertSame([], glob($this->root . '/base/.*.tmp'));
        $fresh = $writer->snapshot($this->root . '/base', $kind . '.txt');
        $writer->writeIfVersion($this->root . '/base', $kind . '.txt', 'two', $fresh['version']);
        self::assertSame('two', file_get_contents($file));
    }

    /** Root fallback changes and concurrent creation of an empty own file both invalidate the old form. @since 1.4.0 */
    #[DataProvider('kinds')]
    public function testFallbackAndOwnCreation(string $kind): void
    {
        $writer = new SeoTextFileWriter(); $base = $this->root . '/base'; $storage = $this->root . '/storage';
        $snapshot = $writer->snapshot($storage, $kind . '.txt', 'alpha', $base);
        file_put_contents($base . '/' . $kind . '.txt', 'root update');
        try { $writer->writeIfVersion($storage, $kind . '.txt', 'draft', $snapshot['version'], 'alpha', null, $base); self::fail('Expected changed fallback'); }
        catch (SeoTextConflictException) { self::assertFileDoesNotExist($storage . '/alpha/' . $kind . '.txt'); }
        $snapshot = $writer->snapshot($storage, $kind . '.txt', 'alpha', $base);
        self::assertSame('root update', $snapshot['content']);
        $writer->write($storage, $kind . '.txt', '', 'alpha');
        try { $writer->writeIfVersion($storage, $kind . '.txt', 'draft', $snapshot['version'], 'alpha', null, $base); self::fail('Expected own target creation'); }
        catch (SeoTextConflictException) { self::assertSame('', file_get_contents($storage . '/alpha/' . $kind . '.txt')); }
    }

    /** The exact sample bytes displayed by robots participate in the missing-target version. @since 1.4.0 */
    public function testSampleVersionAndSnapshotRace(): void
    {
        $base = $this->root . '/base'; file_put_contents($base . '/sample-robots.txt', 'sample A');
        $writer = new SeoTextFileWriter(); $snapshot = $writer->snapshot($base, 'robots.txt');
        self::assertSame('sample A', $snapshot['content']); file_put_contents($base . '/sample-robots.txt', 'sample B');
        try { $writer->writeIfVersion($base, 'robots.txt', 'draft', $snapshot['version']); self::fail('Expected changed sample'); }
        catch (SeoTextConflictException) { self::assertFileDoesNotExist($base . '/robots.txt'); }
        file_put_contents($base . '/robots.txt', 'old snapshot');
        $race = new class extends SeoTextFileWriter {
            /** Replace after the native read returns, proving view bytes and version use that same result. @since 1.4.0 */
            protected function io(string $function, mixed ...$arguments): mixed
            {
                $result = parent::io($function, ...$arguments);
                if ($function === 'file_get_contents') { file_put_contents($arguments[0], 'new contents'); }
                return $result;
            }
        };
        $captured = $race->snapshot($base, 'robots.txt'); self::assertSame('old snapshot', $captured['content']);
        self::assertNotSame($captured['version'], $writer->snapshot($base, 'robots.txt')['version']);
    }

    /** Both fallback and target locks remain held during comparison and checked replacement. @since 1.4.0 */
    public function testLocksAndCheckedFailure(): void
    {
        $base = $this->root . '/base'; $storage = $this->root . '/storage'; file_put_contents($base . '/robots.txt', 'root');
        $writer = new class($base, $storage) extends SeoTextFileWriter {
            /** Capture only fixed owned roots for lock observations. @since 1.4.0 */
            public function __construct(private string $base, private string $storage) {}
            /** Assert real locks and fail final rename after a real snapshot read/stage. @since 1.4.0 */
            protected function io(string $function, mixed ...$arguments): mixed
            {
                if (in_array($function, ['fwrite', 'rename'], true)) {
                    foreach ([$this->base . '/robots.txt.lock', $this->storage . '/alpha/robots.txt.lock'] as $path) {
                        $lock = fopen($path, 'c+b'); SeoTextVersionTest::assertFalse(flock($lock, LOCK_EX | LOCK_NB)); fclose($lock);
                    }
                }
                return $function === 'rename' ? false : parent::io($function, ...$arguments);
            }
        };
        $snapshot = $writer->snapshot($storage, 'robots.txt', 'alpha', $base);
        try { $writer->writeIfVersion($storage, 'robots.txt', 'new', $snapshot['version'], 'alpha', null, $base); self::fail('Expected rename failure'); }
        catch (SeoTextWriteException $exception) { self::assertNotInstanceOf(SeoTextConflictException::class, $exception); }
        self::assertFileDoesNotExist($storage . '/alpha/robots.txt'); self::assertSame('root', file_get_contents($base . '/robots.txt'));
        self::assertSame([], glob($storage . '/alpha/.*.tmp'));
    }

    /** Once a site owns its file, changes to unused root fallback do not cause conflicts or require a root lock. @since 1.4.0 */
    public function testExistingSiteIgnoresUnusedFallback(): void
    {
        $base = $this->root . '/base'; $storage = $this->root . '/storage'; $writer = new SeoTextFileWriter();
        $writer->write($storage, 'robots.txt', 'own text', 'alpha');
        $snapshot = $writer->snapshot($storage, 'robots.txt', 'alpha', $base);
        file_put_contents($base . '/robots.txt', 'unrelated root change');
        $writer->writeIfVersion($storage, 'robots.txt', 'new own text', $snapshot['version'], 'alpha', null, $base);
        self::assertSame('new own text', file_get_contents($storage . '/alpha/robots.txt'));
        self::assertSame('unrelated root change', file_get_contents($base . '/robots.txt'));
        self::assertFileDoesNotExist($base . '/robots.txt.lock');
    }

    /** Comparison happens after a contended native lock, not before waiting for it. @since 1.4.0 */
    #[DataProvider('lockLayouts')]
    public function testConcurrentChangeWhileWaiting(bool $site): void
    {
        $base = $this->root . '/base'; file_put_contents($base . '/robots.txt', 'old');
        $writer = new SeoTextFileWriter(); $snapshot = $writer->snapshot($site ? $this->root . '/storage' : $base, 'robots.txt', $site ? 'alpha' : null, $base);
        $lock = fopen($base . '/robots.txt.lock', 'c+b'); self::assertTrue(flock($lock, LOCK_EX));
        $process = null; $pipes = [];
        try {
            $process = proc_open([PHP_BINARY, '-d', 'error_reporting=-1', dirname(__DIR__) . '/Fixtures/seo-text-conflict-worker.php', $this->root, $snapshot['version'], $site ? 'site' : 'root'],
                [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            self::assertIsResource($process); fclose($pipes[0]); unset($pipes[0]);
            $deadline = hrtime(true) + 10_000_000_000;
            while (!is_file($this->root . '/ready')) {
                if (hrtime(true) >= $deadline) { self::fail('CAS worker did not reach the locked boundary'); }
                usleep(1000); clearstatcache(true, $this->root . '/ready');
            }
            file_put_contents($base . '/robots.txt', 'concurrent writer'); flock($lock, LOCK_UN); fclose($lock); $lock = null;
            $output = stream_get_contents($pipes[1]); $errors = stream_get_contents($pipes[2]);
            fclose($pipes[1]); fclose($pipes[2]); $pipes = [];
            self::assertSame(0, proc_close($process)); $process = null; self::assertSame('', $errors); self::assertSame('conflict', $output);
            self::assertSame('concurrent writer', file_get_contents($base . '/robots.txt'));
            if ($site) { self::assertFileDoesNotExist($this->root . '/storage/alpha/robots.txt'); }
        } finally {
            if (is_resource($lock)) { fclose($lock); }
            if (is_resource($process)) { if (proc_get_status($process)['running']) { proc_terminate($process); } foreach ($pipes as $pipe) { if (is_resource($pipe)) { fclose($pipe); } } proc_close($process); }
        }
    }

    /** @return array<string,array{string}> Both global file editors. @since 1.4.0 */
    public static function kinds(): array { return ['robots' => ['robots'], 'llms' => ['llms']]; }
    /** @return array<string,array{bool}> Direct target and missing-site root fallback lock. @since 1.4.0 */
    public static function lockLayouts(): array { return ['root' => [false], 'site fallback' => [true]]; }
}
