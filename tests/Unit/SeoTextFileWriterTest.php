<?php

namespace Seiger\sSeo\Tests\Unit;

use Closure;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Seiger\sSeo\Support\SeoTextFileWriter;
use Seiger\sSeo\Support\SeoTextWriteException;

/** Exercise literal text publication and filesystem failures in owned temporary roots. @since 1.4.0 */
class SeoTextFileWriterTest extends TestCase
{
    private string $root;

    /** Allocate a private disposable root without CMS boot. @since 1.4.0 */
    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/sseo-text-' . bin2hex(random_bytes(12));
        mkdir($this->root, 0700);
    }

    /** Remove owned entries without following symlinks. @since 1.4.0 */
    protected function tearDown(): void
    {
        $entries = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($entries as $entry) {
            if ($entry->isDir() && !$entry->isLink()) { rmdir($entry->getPathname()); }
            else { unlink($entry->getPathname()); }
        }
        rmdir($this->root);
    }

    /** Readers retain old bytes until the single rename; short writes preserve literal text. @since 1.4.0 */
    public function testPublicationRetainsOldBytesUntilRename(): void
    {
        $path = $this->root . '/robots.txt';
        file_put_contents($path, 'old');
        chmod($path, 0640);
        $text = "User-agent: *\r\n# Україна <>& \$value <?php throw new Exception(); ?>\n";
        $writer = new ObservedSeoTextWriter();
        $writer->chunk = 3;
        $writer->observe = function ($function, $arguments) use ($path, $text): void {
            if (in_array($function, ['fwrite', 'fflush', 'fsync', 'rename'], true)) {
                self::assertSame('old', file_get_contents($path));
            }
            if ($function === 'fwrite') { self::assertSame(0600, fstat($arguments[0])['mode'] & 0777); }
            if ($function === 'rename') {
                self::assertSame(dirname($path), dirname($arguments[0]));
                self::assertSame($text, file_get_contents($arguments[0]));
                $lock = fopen($path . '.lock', 'c+b');
                self::assertFalse(flock($lock, LOCK_EX | LOCK_NB));
                fclose($lock);
            }
        };
        $writer->write($this->root, 'robots.txt', $text);
        self::assertSame($text, file_get_contents($path));
        self::assertSame(0640, fileperms($path) & 0777);
        self::assertGreaterThan(1, $writer->calls['fwrite']);
        self::assertSame(1, $writer->calls['rename']);
        $this->assertCleanAndUnlocked($path);
    }

    /** Every pre-publication I/O failure keeps the old file and cleans the stage. @since 1.4.0 */
    #[DataProvider('failures')]
    public function testFailurePreservesOldFile(string $function, int $occurrence, mixed $result): void
    {
        $path = $this->root . '/llms.txt';
        file_put_contents($path, 'previous');
        $writer = new ObservedSeoTextWriter();
        $writer->failure = [$function, $occurrence, $result];
        try { $writer->write($this->root, 'llms.txt', 'replacement'); self::fail('Expected publication failure'); }
        catch (SeoTextWriteException $exception) { self::assertNotNull($exception->getPrevious()); }
        self::assertSame('previous', file_get_contents($path));
        $this->assertCleanAndUnlocked($path);
    }

    /** @return array<string,array{string,int,mixed}> Checked native failure results. @since 1.4.0 */
    public static function failures(): array
    {
        return [
            'lock open' => ['fopen', 1, false], 'lock acquire' => ['flock', 1, false],
            'mode read' => ['fileperms', 1, false], 'stage open' => ['fopen', 2, false],
            'private mode' => ['chmod', 1, false], 'zero write' => ['fwrite', 1, 0],
            'false write' => ['fwrite', 1, false], 'flush' => ['fflush', 1, false],
            'published mode' => ['chmod', 2, false], 'sync' => ['fsync', 1, false],
            'close' => ['fclose', 1, false], 'rename' => ['rename', 1, false],
        ];
    }

    /** Native warnings become checked diagnostics without lowering error_reporting. @since 1.4.0 */
    public function testNativeRenameWarningPreservesOldFileAndRestoresHandler(): void
    {
        $path = $this->root . '/robots.txt';
        file_put_contents($path, 'old');
        $writer = new ObservedSeoTextWriter();
        $writer->nativeRenameFailure = true;
        $level = error_reporting();
        $handler = static fn () => false;
        $previous = set_error_handler($handler);
        try {
            try { $writer->write($this->root, 'robots.txt', 'new'); self::fail('Expected native failure'); }
            catch (SeoTextWriteException $exception) { self::assertInstanceOf(\ErrorException::class, $exception->getPrevious()); }
            self::assertSame($handler, set_error_handler($handler));
            restore_error_handler();
        } finally { restore_error_handler(); }
        self::assertSame($level, error_reporting());
        self::assertSame('old', file_get_contents($path));
        $this->assertCleanAndUnlocked($path);
    }

    /** Invalid bodies are rejected before creating even a root or sidecar. @since 1.4.0 */
    #[DataProvider('invalidText')]
    public function testInvalidContentHasNoFilesystemEffect(mixed $value): void
    {
        $directory = $this->root . '/missing';
        try { (new SeoTextFileWriter())->write($directory, 'robots.txt', $value); self::fail('Expected rejection'); }
        catch (InvalidArgumentException) { self::assertDirectoryDoesNotExist($directory); }
    }

    /** @return array<string,array{mixed}> Uncoerced input and non-text bytes. @since 1.4.0 */
    public static function invalidText(): array
    {
        return ['array' => [[]], 'null' => [null], 'integer' => [0], 'bool' => [false], 'object' => [(object)[]],
            'NUL' => ["a\0b"], 'invalid UTF-8' => ["\xff"], 'control' => ["a\x1bb"], 'DEL' => ["a\x7fb"]];
    }

    /** Directory/file modes honor umask, while explicit empty and zero text survive unchanged. @since 1.4.0 */
    public function testNewMultisiteFilesAndExplicitClearingRespectUmask(): void
    {
        $before = umask(0027);
        try {
            $writer = new SeoTextFileWriter();
            $writer->write($this->root . '/storage', 'llms.txt', '0', 'alpha', 'invalid');
            $path = $this->root . '/storage/alpha/llms.txt';
            self::assertSame('0', file_get_contents($path));
            self::assertSame(0750, fileperms(dirname($path)) & 0777);
            self::assertSame(0640, fileperms($path) & 0777);
            $writer->write($this->root . '/storage', 'llms.txt', '', 'alpha');
            self::assertSame('', file_get_contents($path));
            self::assertSame(0027, umask());
        } finally { umask($before); }
    }

    /** No caller-controlled filename, wrapper, relative path or site segment escapes its root. @since 1.4.0 */
    #[DataProvider('invalidPaths')]
    public function testInvalidPathsAreRejected(string $root, string $filename, mixed $site): void
    {
        $root = str_replace('{root}', $this->root, $root);
        $this->expectException(InvalidArgumentException::class);
        (new SeoTextFileWriter())->destination($root, $filename, $site);
    }

    /** @return array<string,array{string,string,mixed}> Static path-policy boundaries. @since 1.4.0 */
    public static function invalidPaths(): array
    {
        $cases = [];
        foreach (['../outside', '..', '.', 'alpha/beta', 'alpha\\beta', 'file:alpha', '', 'NUL', 'COM1', 'a.b', 'a ', '/absolute', 'php://filter'] as $site) {
            $cases['site ' . $site] = ['{root}', 'robots.txt', $site];
        }
        $cases['site type'] = ['{root}', 'robots.txt', 42];
        foreach (['robots.php', '../robots.txt', 'ROBOTS.TXT', 'robots.txt/../llms.txt'] as $file) { $cases['file ' . $file] = ['{root}', $file, null]; }
        foreach (['relative', '', 'file:///tmp', '//remote/share', '{root}/../escape', '{root}/./site', '{root}?query', "{root}\0x"] as $root) {
            $cases['root ' . $root] = [$root, 'robots.txt', null];
        }
        return $cases;
    }

    /** Symlink destinations/locks/sites are rejected, including dangling links. @since 1.4.0 */
    #[DataProvider('links')]
    public function testLinksDoNotChangeTheirTargets(string $entry, bool $dangling): void
    {
        $outside = $this->root . '/outside';
        mkdir($outside);
        file_put_contents($outside . '/robots.txt', 'outside');
        $target = $dangling ? $outside . '/missing' : ($entry === 'alpha' ? $outside : $outside . '/robots.txt');
        symlink($target, $this->root . '/' . $entry);
        try {
            (new SeoTextFileWriter())->write($this->root, 'robots.txt', 'new', $entry === 'alpha' ? 'alpha' : null);
            self::fail('Expected link rejection');
        } catch (InvalidArgumentException) { self::assertSame('outside', file_get_contents($outside . '/robots.txt')); }
        self::assertFileDoesNotExist($outside . '/missing');
    }

    /** @return array<string,array{string,bool}> Links at each independently writable path. @since 1.4.0 */
    public static function links(): array
    {
        return ['site' => ['alpha', false], 'dangling site' => ['alpha', true], 'file' => ['robots.txt', false],
            'dangling file' => ['robots.txt', true], 'lock' => ['robots.txt.lock', false], 'dangling lock' => ['robots.txt.lock', true]];
    }

    /** A configured root may be a trusted symlink; existing directory modes remain unchanged. @since 1.4.0 */
    public function testConfiguredRootAnchorAndReadOnlyTarget(): void
    {
        mkdir($this->root . '/actual', 0700);
        symlink($this->root . '/actual', $this->root . '/configured');
        $writer = new SeoTextFileWriter();
        $writer->write($this->root . '/configured', 'robots.txt', 'old');
        self::assertSame('old', file_get_contents($this->root . '/actual/robots.txt'));
        self::assertSame(0700, fileperms($this->root . '/actual') & 0777);
        chmod($this->root . '/actual/robots.txt', 0444);
        try { $writer->write($this->root . '/configured', 'robots.txt', 'new'); self::fail('Expected readonly failure'); }
        catch (SeoTextWriteException) { self::assertSame('old', file_get_contents($this->root . '/actual/robots.txt')); }
    }

    /** A directory at either fixed filename is rejected before opening a sidecar. @since 1.4.0 */
    public function testSpecialDestinationDoesNotBecomeAFile(): void
    {
        mkdir($this->root . '/robots.txt');
        try { (new SeoTextFileWriter())->write($this->root, 'robots.txt', 'body'); self::fail('Expected directory rejection'); }
        catch (InvalidArgumentException) { self::assertDirectoryExists($this->root . '/robots.txt'); }
        self::assertFileDoesNotExist($this->root . '/robots.txt.lock');
    }

    /** Check stage cleanup and lock release independently of old-byte assertions. @since 1.4.0 */
    private function assertCleanAndUnlocked(string $path): void
    {
        self::assertSame([], glob(dirname($path) . '/.*.tmp'));
        $lock = fopen($path . '.lock', 'c+b');
        self::assertTrue(flock($lock, LOCK_EX | LOCK_NB));
        fclose($lock);
    }
}

/** Inject deterministic native failures while keeping the real publication protocol. @since 1.4.0 */
class ObservedSeoTextWriter extends SeoTextFileWriter
{
    public array $calls = [];
    public ?array $failure = null;
    public ?Closure $observe = null;
    public ?int $chunk = null;
    public bool $nativeRenameFailure = false;

    /** Observe every boundary and optionally fail one call or shorten actual writes. @since 1.4.0 */
    protected function io(string $function, mixed ...$arguments): mixed
    {
        $this->calls[$function] = ($this->calls[$function] ?? 0) + 1;
        if ($this->observe !== null) { ($this->observe)($function, $arguments); }
        if ($this->failure !== null && [$function, $this->calls[$function]] === array_slice($this->failure, 0, 2)) { return $this->failure[2]; }
        if ($function === 'fwrite' && $this->chunk !== null) { $arguments[1] = substr($arguments[1], 0, $this->chunk); }
        if ($function === 'rename' && $this->nativeRenameFailure) { $arguments[0] .= '.missing'; }
        return parent::io($function, ...$arguments);
    }
}
