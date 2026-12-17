<?php

namespace Seiger\sSeo\Tests\Unit;

use Closure;
use ErrorException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Seiger\sSeo\Controllers\sSeoController;
use Seiger\sSeo\Support\SettingsFileWriter;
use Seiger\sSeo\Support\SettingsWriteException;
use Seiger\sSeo\Support\DirectoryPolicy;
use Seiger\sSeo\Support\DirectoryCreationException;

/**
 * Exercise atomic publication, failure cleanup and real interprocess serialization.
 *
 * All writes use new temporary directories. Native file reads, locks, staging and
 * renames run without CMS boot, HTTP, a database, network access or warning filters.
 *
 * @since 1.4.0
 */
class SettingsFileWriterTest extends TestCase
{
    private string $directory;
    private string $path;

    /**
     * Allocate a private root for each transaction scenario.
     *
     * @since 1.4.0
     */
    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/sseo-atomic-' . bin2hex(random_bytes(12));
        mkdir($this->directory, 0700);
        $this->path = $this->directory . '/sSeo.php';
    }

    /**
     * Remove only files and child directories belonging to this temporary root.
     *
     * @since 1.4.0
     */
    protected function tearDown(): void
    {
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $entry) {
            if ($entry->isDir() && !$entry->isLink()) { rmdir($entry->getPathname()); }
            else { unlink($entry->getPathname()); }
        }
        rmdir($this->directory);
    }

    /**
     * Stage privately and preserve the live bytes until a single complete rename.
     *
     * Short native writes are retried. Unknown nested keys, literal dollars and
     * the original POSIX permission bits survive replacement.
     *
     * @since 1.4.0
     */
    public function testReadersSeeOldOrCompleteConfigAndShortWritesAreRetried(): void
    {
        $initial = ['custom' => ['$key' => '$literal'], 'manage_www' => 0];
        $this->seed($initial);
        chmod($this->path, 0640);
        $before = file_get_contents($this->path);
        $writer = new ObservedSettingsWriter();
        $writer->chunkSize = 7;
        $writer->observe = function (string $function, array $arguments) use ($before): void {
            if (in_array($function, ['fwrite', 'fflush', 'fsync', 'rename'], true)) {
                self::assertSame($before, file_get_contents($this->path));
                self::assertSame(['custom' => ['$key' => '$literal'], 'manage_www' => 0], require $this->path);
            }
            if ($function === 'fwrite' && PHP_OS_FAMILY !== 'Windows') {
                self::assertSame(0600, fstat($arguments[0])['mode'] & 0777);
            }
            if ($function === 'rename') {
                self::assertSame(dirname($arguments[1]), dirname($arguments[0]));
                self::assertSame(1, $this->isLocked());
                self::assertSame('new', (require $arguments[0])['paginates_get']);
            }
        };
        $writer->update($this->path, fn(array $current): string => $this->serialize(array_merge($current, ['paginates_get' => 'new'])));
        self::assertSame($initial + ['paginates_get' => 'new'], require $this->path);
        if (PHP_OS_FAMILY !== 'Windows') { self::assertSame(0640, fileperms($this->path) & 0777); }
        self::assertGreaterThan(1, $writer->calls['fwrite']);
        self::assertSame(1, $writer->calls['rename']);
        $this->assertCleanAndUnlocked();
    }

    /**
     * Create absent config directories and keep new files bounded by the caller's umask.
     *
     * @since 1.4.0
     */
    public function testFirstSaveCreatesDirectoriesAndLaterUpdatesPreserveUnknownKeys(): void
    {
        $this->path = $this->directory . '/custom/config/sSeo.php';
        $oldMask = umask(0027);
        try {
            $writer = new SettingsFileWriter();
            $writer->update($this->path, fn(array $current): string => $this->serialize($current + ['a' => 1]));
            $writer->update($this->path, fn(array $current): string => $this->serialize($current + ['b' => 2]));
            self::assertSame(['a' => 1, 'b' => 2], require $this->path);
            if (PHP_OS_FAMILY !== 'Windows') { self::assertSame(0640, fileperms($this->path) & 0777); }
            $this->assertCleanAndUnlocked();
        } finally {
            umask($oldMask);
        }
    }

    /**
     * Failures at every pre-publication stage retain old bytes, release locks and allow retry.
     *
     * @param string $operation Native function to fail deterministically.
     * @param int $call Occurrence of that function to fail.
     * @param mixed $result False/zero result to exercise caller checks.
     * @since 1.4.0
     */
    #[DataProvider('failures')]
    public function testFailureDoesNotPublishOrLoseExistingConfig(string $operation, int $call, mixed $result): void
    {
        $this->seed(['original' => '$data']);
        $before = file_get_contents($this->path);
        $writer = new ObservedSettingsWriter();
        $writer->failure = [$operation, $call, $result];
        try {
            $writer->update($this->path, fn(array $current): string => $this->serialize($current + ['new' => 2]));
            self::fail('Expected a checked write failure.');
        } catch (SettingsWriteException $exception) {
            self::assertNotNull($exception->getPrevious());
            self::assertSame($before, file_get_contents($this->path));
        }
        $this->assertCleanAndUnlocked($operation !== 'fopen' || $call !== 1);
        (new SettingsFileWriter())->update($this->path, fn(array $current): string => $this->serialize($current + ['retry' => true]));
        self::assertSame(['original' => '$data', 'retry' => true], require $this->path);
    }

    /**
     * Cover native failure results without disabling any warning/deprecation reporting.
     *
     * @return array<string, array{string, int, mixed}>
     * @since 1.4.0
     */
    public static function failures(): array
    {
        return [
            'lock open' => ['fopen', 1, false], 'exclusive lock' => ['flock', 1, false],
            'file permissions' => ['fileperms', 1, false], 'temp open' => ['fopen', 2, false],
            'private chmod' => ['chmod', 1, false], 'false write' => ['fwrite', 1, false],
            'zero write' => ['fwrite', 1, 0], 'later short write failure' => ['fwrite', 3, 0],
            'flush' => ['fflush', 1, false], 'final permissions' => ['chmod', 2, false],
            'disk sync' => ['fsync', 1, false], 'close' => ['fclose', 1, false],
            'atomic replace' => ['rename', 1, false],
        ];
    }

    /**
     * Real native warnings become explicit failures and the prior PHP handler is restored.
     *
     * @since 1.4.0
     */
    public function testNativeWarningIsRetainedAsFailureDiagnostic(): void
    {
        $this->seed(['original' => true]);
        $writer = new ObservedSettingsWriter();
        $writer->badLockPath = $this->directory . '/missing/lock';
        $probe = static fn(): bool => false;
        $previous = set_error_handler($probe);
        restore_error_handler();
        try {
            $writer->update($this->path, fn(array $current): string => $this->serialize($current));
            self::fail('Expected native open warning to become a write failure.');
        } catch (SettingsWriteException $exception) {
            self::assertInstanceOf(ErrorException::class, $exception->getPrevious());
            self::assertSame(E_WARNING, $exception->getPrevious()->getSeverity());
            self::assertSame(['original' => true], require $this->path);
        }
        $restored = set_error_handler($probe);
        restore_error_handler();
        self::assertSame($previous, $restored);
    }

    /**
     * A failed exclusive create must never remove the file that caused the collision.
     *
     * @since 1.4.0
     */
    public function testStagingCollisionDoesNotDeleteAnUnownedFile(): void
    {
        $this->seed(['keep' => true]);
        $collision = null;
        $writer = new ObservedSettingsWriter();
        $writer->observe = static function (string $function, array $arguments) use (&$collision): void {
            if ($function === 'fopen' && $arguments[1] === 'x+b') {
                $collision = $arguments[0];
                file_put_contents($collision, 'unowned data');
            }
        };
        try {
            $writer->update($this->path, fn(array $current): string => $this->serialize($current + ['new' => true]));
            self::fail('Expected exclusive-create collision.');
        } catch (SettingsWriteException $exception) {
            self::assertInstanceOf(ErrorException::class, $exception->getPrevious());
            self::assertSame('unowned data', file_get_contents($collision));
            self::assertSame(['keep' => true], require $this->path);
        }
        unlink($collision);
        $this->assertCleanAndUnlocked();
    }

    /**
     * The scoped warning converter must forward every other severity to the prior handler.
     *
     * The explicit diagnostic marker is consumed by a local assertion handler, so
     * this test verifies forwarding rather than hiding a real suite diagnostic.
     *
     * @param int $severity Non-native-warning diagnostic to forward.
     * @since 1.4.0
     */
    #[DataProvider('forwardedDiagnostics')]
    public function testOtherDiagnosticsReachThePreviousHandler(int $severity): void
    {
        $this->seed(['keep' => true]);
        $writer = new ObservedSettingsWriter();
        $writer->diagnostic = $severity;
        $received = [];
        set_error_handler(static function (int $level, string $message, string $file, int $line) use (&$received): never {
            $received[] = [$level, $message];
            throw new ErrorException($message, 0, $level, $file, $line);
        });
        try {
            try {
                $writer->update($this->path, fn(array $current): string => $this->serialize($current));
                self::fail('Expected the prior diagnostic handler to run.');
            } catch (SettingsWriteException $exception) {
                self::assertInstanceOf(ErrorException::class, $exception->getPrevious());
                self::assertSame($severity, $exception->getPrevious()->getSeverity());
            }
        } finally {
            restore_error_handler();
        }
        self::assertSame([[$severity, 'forwarded settings I/O marker']], $received);
        self::assertSame(['keep' => true], require $this->path);
        $this->assertCleanAndUnlocked();
    }

    /**
     * Cover explicit notice/deprecation/user-warning forwarding to application/test handlers.
     *
     * @return array<string, array{int}>
     * @since 1.4.0
     */
    public static function forwardedDiagnostics(): array
    {
        return ['notice' => [E_USER_NOTICE], 'deprecation' => [E_USER_DEPRECATED], 'user warning' => [E_USER_WARNING]];
    }

    /**
     * Refuse malformed or non-array configurations rather than replacing them with defaults.
     *
     * @param string $source Existing malformed/unsupported config.
     * @since 1.4.0
     */
    #[DataProvider('invalidConfigs')]
    public function testInvalidExistingConfigIsPreserved(string $source): void
    {
        file_put_contents($this->path, $source);
        $rendered = false;
        try {
            (new SettingsFileWriter())->update($this->path, static function () use (&$rendered): string {
                $rendered = true;
                return '<?php return [];';
            });
            self::fail('Expected invalid config failure.');
        } catch (SettingsWriteException $exception) {
            self::assertNotNull($exception->getPrevious());
            self::assertSame($source, file_get_contents($this->path));
        }
        self::assertFalse($rendered, 'Invalid old config must never reach serialization.');
        $this->assertCleanAndUnlocked();
    }

    /**
     * Supply inert parse, return-type and runtime failures in trusted local PHP config.
     *
     * @return array<string, array{string}>
     * @since 1.4.0
     */
    public static function invalidConfigs(): array
    {
        return ['syntax' => ['<?php return [;'], 'scalar' => ['<?php return false;'],
            'exception' => ['<?php throw new RuntimeException("Invalid config");']];
    }

    /**
     * Rendering failure cannot truncate an existing config or leave a held lock.
     *
     * @since 1.4.0
     */
    public function testSerializationFailureReleasesTheTransaction(): void
    {
        $this->seed(['keep' => 1]);
        try {
            (new SettingsFileWriter())->update($this->path, static fn() => throw new \RuntimeException('Cannot render'));
            self::fail('Expected render failure.');
        } catch (SettingsWriteException $exception) {
            self::assertSame('Cannot render', $exception->getPrevious()->getMessage());
        }
        self::assertSame(['keep' => 1], require $this->path);
        $this->assertCleanAndUnlocked();
    }

    /**
     * Reject empty/non-string serializer results rather than publishing an invalid file.
     *
     * @param mixed $serialized Invalid renderer output.
     * @since 1.4.0
     */
    #[DataProvider('invalidSerialization')]
    public function testInvalidSerializationPreservesTheCurrentFile(mixed $serialized): void
    {
        $this->seed(['keep' => true]);
        try {
            (new SettingsFileWriter())->update($this->path, static fn() => $serialized);
            self::fail('Expected invalid serialization failure.');
        } catch (SettingsWriteException $exception) {
            self::assertSame('Empty or invalid settings serialization.', $exception->getPrevious()->getMessage());
        }
        self::assertSame(['keep' => true], require $this->path);
        $this->assertCleanAndUnlocked();
    }

    /**
     * Supply serializer contract violations without producing native PHP warnings.
     *
     * @return array<string, array{mixed}>
     * @since 1.4.0
     */
    public static function invalidSerialization(): array
    {
        return ['empty' => [''], 'null' => [null], 'false' => [false], 'array' => [[]]];
    }

    /**
     * A failed first save must not expose a partial configuration or block a later retry.
     *
     * @since 1.4.0
     */
    public function testFailedFirstSaveLeavesNoConfig(): void
    {
        $writer = new ObservedSettingsWriter();
        $writer->failure = ['rename', 1, false];
        try {
            $writer->update($this->path, fn(array $current): string => $this->serialize($current + ['new' => 1]));
            self::fail('Expected initial publication failure.');
        } catch (SettingsWriteException) {
            self::assertFileDoesNotExist($this->path);
        }
        $this->assertCleanAndUnlocked();
        (new SettingsFileWriter())->update($this->path, fn(array $current): string => $this->serialize($current + ['retry' => true]));
        self::assertSame(['retry' => true], require $this->path);
    }

    /**
     * Directory creation failure is checked before any lock, render or live-file write.
     *
     * @since 1.4.0
     */
    public function testDirectoryCreationFailureIsExplicit(): void
    {
        $this->path = $this->directory . '/missing/sSeo.php';
        $policy = $this->createMock(DirectoryPolicy::class);
        $policy->expects(self::once())->method('ensure')->with(dirname($this->path), null)
            ->willThrowException(new DirectoryCreationException('Cannot create sSeo directory.'));
        $writer = $this->getMockBuilder(SettingsFileWriter::class)->onlyMethods(['directoryPolicy'])->getMock();
        $writer->method('directoryPolicy')->willReturn($policy);
        try {
            $writer->update($this->path, static function (): string { self::fail('Cannot render without a directory.'); });
            self::fail('Expected directory failure.');
        } catch (SettingsWriteException $exception) {
            self::assertInstanceOf(DirectoryCreationException::class, $exception->getPrevious());
            self::assertDirectoryDoesNotExist(dirname($this->path));
        }
    }

    /**
     * Do not follow an existing config or sidecar symlink into another file.
     *
     * @param bool $lockLink Put the link at the lock instead of the config path.
     * @since 1.4.0
     */
    #[DataProvider('linkTargets')]
    public function testSymbolicLinkTargetsAreRejected(bool $lockLink): void
    {
        $other = $this->directory . '/other.php';
        file_put_contents($other, '<?php return ["other" => true];');
        symlink($other, $this->path . ($lockLink ? '.lock' : ''));
        try {
            (new SettingsFileWriter())->update($this->path, static function (): string { self::fail('Cannot render through links.'); });
            self::fail('Expected link rejection.');
        } catch (SettingsWriteException $exception) {
            self::assertSame('Settings path is not a regular file.', $exception->getPrevious()->getMessage());
        }
        self::assertSame('<?php return ["other" => true];', file_get_contents($other));
        self::assertTrue(is_link($this->path . ($lockLink ? '.lock' : '')));
    }

    /**
     * Keep config and sidecar link checks independent.
     *
     * @return array<string, array{bool}>
     * @since 1.4.0
     */
    public static function linkTargets(): array { return ['config' => [false], 'lock' => [true]]; }

    /**
     * Preserve external updates even when timestamp validation is disabled in OPcache.
     *
     * The child verifies genuinely stale cached opcodes before calling the writer,
     * then checks both the merged file and the subsequent cached require result.
     *
     * @since 1.4.0
     */
    public function testCachedConfigIsInvalidatedBeforeReadAndAfterPublication(): void
    {
        if (!extension_loaded('Zend OPcache')) { self::markTestSkipped('OPcache is optional in PHP.'); }
        $this->seed(['old' => 1]);
        [$process, $pipes] = $this->worker(['new' => 2], false, true);
        fclose($pipes[0]);
        $output = stream_get_contents($pipes[1]);
        $errors = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($process), $errors);
        self::assertSame('', $errors);
        self::assertSame("CACHED_STALE\nWAITING\nREAD\nDONE\n", $output);
        self::assertSame(['old' => 1, 'external' => true, 'new' => 2], require $this->path);
    }

    /**
     * A second process must read only after the first has replaced the file and released its lock.
     *
     * Both independent updates and unknown settings survive. A third writer verifies
     * that the stable sidecar remains usable after multiple replacements.
     *
     * @since 1.4.0
     */
    public function testConcurrentWritersMergeAfterAcquiringTheStableLock(): void
    {
        $this->seed(['unknown' => ['$literal'], 'shared' => 'old']);
        $workers = [];
        try {
            $workers[] = $first = $this->worker(['configure' => 1, 'shared' => 'first'], true);
            self::assertSame("WAITING\n", fgets($first[1][1]));
            self::assertSame("READ\n", fgets($first[1][1]));
            $workers[] = $second = $this->worker(['analytics' => 2, 'shared' => 'second'], false);
            self::assertSame("WAITING\n", fgets($second[1][1]));
            $read = [$second[1][1]];
            $write = $except = [];
            self::assertSame(0, stream_select($read, $write, $except, 0, 100000), 'Second writer read before acquiring the lock.');
            self::assertSame(['unknown' => ['$literal'], 'shared' => 'old'], require $this->path);
            fwrite($first[1][0], "continue\n");
            self::assertSame("DONE\n", fgets($first[1][1]));
            self::assertSame("READ\n", fgets($second[1][1]));
            self::assertSame("DONE\n", fgets($second[1][1]));
        } finally {
            $results = [];
            foreach ($workers as [$process, $pipes]) { fclose($pipes[0]); }
            foreach ($workers as [$process, $pipes]) {
                $errors = stream_get_contents($pipes[2]);
                fclose($pipes[1]);
                fclose($pipes[2]);
                $results[] = [proc_close($process), $errors];
            }
            foreach ($results as [$status, $errors]) {
                self::assertSame(0, $status, $errors);
                self::assertSame('', $errors);
            }
        }
        self::assertSame(['unknown' => ['$literal'], 'shared' => 'second', 'configure' => 1, 'analytics' => 2], require $this->path);
        (new SettingsFileWriter())->update($this->path, fn(array $current): string => $this->serialize($current + ['third' => true]));
        self::assertTrue((require $this->path)['third']);
        $this->assertCleanAndUnlocked();
    }

    /**
     * Start one actual PHP CLI writer with bounded pipe reads and no application bootstrap.
     *
     * @param array $updates Independent fields to merge while holding the lock.
     * @param bool $pause Wait for the parent after reading the config.
     * @param bool $cache Exercise an enabled OPcache with timestamp checks disabled.
     * @return array{resource, array<int, resource>} Process and its stdin/stdout/stderr pipes.
     * @since 1.4.0
     */
    private function worker(array $updates, bool $pause, bool $cache = false): array
    {
        $command = [PHP_BINARY, '-d', 'error_reporting=-1'];
        if ($cache) {
            array_push($command, '-d', 'opcache.enable_cli=1', '-d', 'opcache.validate_timestamps=0', '-d', 'opcache.file_update_protection=0');
        }
        array_push($command, dirname(__DIR__) . '/Fixtures/settings-writer-worker.php',
            $this->path, json_encode($updates, JSON_THROW_ON_ERROR), $cache ? 'cache' : ($pause ? 'pause' : 'run'));
        $process = proc_open($command,
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        stream_set_timeout($pipes[1], 10);
        return [$process, $pipes];
    }

    /**
     * Save a benign initial configuration with the production serializer.
     *
     * @param array $settings Inert initial settings.
     * @return void
     * @since 1.4.0
     */
    private function seed(array $settings): void { file_put_contents($this->path, $this->serialize($settings)); }

    /**
     * Use the production literal serializer without constructing a CMS application.
     *
     * @param array $settings Complete configuration data.
     * @return string PHP literal source.
     * @since 1.4.0
     */
    private function serialize(array $settings): string
    {
        return (new ReflectionMethod(sSeoController::class, 'dumpSettingsPhp'))->invoke(new sSeoController(), $settings);
    }

    /**
     * Probe contention using a separate handle to the persistent sidecar.
     *
     * @return int One when another handle holds the exclusive lock, otherwise zero.
     * @since 1.4.0
     */
    private function isLocked(): int
    {
        $handle = fopen($this->path . '.lock', 'c+b');
        try { return flock($handle, LOCK_EX | LOCK_NB) ? 0 : 1; }
        finally { fclose($handle); }
    }

    /**
     * Verify no staging files leaked and that a subsequent transaction can take the lock.
     *
     * @param bool $lockExists Whether the tested operation created the sidecar.
     * @return void
     * @since 1.4.0
     */
    private function assertCleanAndUnlocked(bool $lockExists = true): void
    {
        self::assertSame([], glob(dirname($this->path) . '/.sSeo.php.*.tmp'));
        self::assertSame($lockExists, is_file($this->path . '.lock'));
        if ($lockExists) { self::assertSame(0, $this->isLocked()); }
    }
}

/**
 * Inject deterministic native outcomes while retaining real filesystem operations elsewhere.
 *
 * @since 1.4.0
 */
class ObservedSettingsWriter extends SettingsFileWriter
{
    public array $calls = [];
    public ?array $failure = null;
    public int $chunkSize = 7;
    public ?Closure $observe = null;
    public ?string $badLockPath = null;
    public ?int $diagnostic = null;

    /**
     * Observe old-file visibility or fail a chosen operation before publication.
     *
     * @param string $function Fixed production native operation.
     * @param mixed ...$arguments Native arguments.
     * @return mixed Native result or the selected deterministic failure.
     * @since 1.4.0
     */
    protected function io(string $function, mixed ...$arguments): mixed
    {
        $this->calls[$function] = ($this->calls[$function] ?? 0) + 1;
        if ($this->observe !== null) { ($this->observe)($function, $arguments); }
        if ($this->failure !== null && $this->failure[0] === $function && $this->failure[1] === $this->calls[$function]) {
            return $this->failure[2];
        }
        if ($function === 'fopen' && $this->badLockPath !== null) { $arguments[0] = $this->badLockPath; }
        if ($function === 'fwrite' && $this->diagnostic !== null) {
            parent::io('trigger_error', 'forwarded settings I/O marker', $this->diagnostic);
        }
        if ($function === 'fwrite') { $arguments[1] = substr($arguments[1], 0, $this->chunkSize); }
        return parent::io($function, ...$arguments);
    }
}
