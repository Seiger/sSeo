<?php

namespace Seiger\sSeo\Tests\Unit;

use ErrorException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Seiger\sSeo\Support\DirectoryCreationException;
use Seiger\sSeo\Support\DirectoryPolicy;

/**
 * Check mode validation and actual recursive directory creation in disposable storage.
 *
 * POSIX checks use real mkdir and restore the caller's umask. Failure/race seams
 * exercise postconditions without permissions assumptions about the runner's UID.
 *
 * @since 1.4.0
 */
class DirectoryPolicyTest extends TestCase
{
    private string $root;
    private int $previousMask;

    /**
     * Allocate a private test root and remember process permissions policy.
     *
     * @since 1.4.0
     */
    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/sseo-directory-' . bin2hex(random_bytes(12));
        mkdir($this->root, 0700);
        $this->previousMask = umask();
    }

    /**
     * Restore umask and remove only this test's owned temporary tree.
     *
     * @since 1.4.0
     */
    protected function tearDown(): void
    {
        umask($this->previousMask);
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($iterator as $entry) {
            if ($entry->isDir() && !$entry->isLink()) { rmdir($entry->getPathname()); }
            else { unlink($entry->getPathname()); }
        }
        rmdir($this->root);
    }

    /**
     * Distinguish exact textual octal from native bits and reject coercion/special bits.
     *
     * @param mixed $configured Raw host configuration.
     * @param int $expected Valid ordinary mode or safe fallback.
     * @since 1.4.0
     */
    #[DataProvider('modes')]
    public function testModeValidation(mixed $configured, int $expected): void
    {
        self::assertSame($expected, DirectoryPolicy::mode($configured));
    }

    /**
     * Include edge bitmasks and common unsafe octdec coercion inputs.
     *
     * @return array<string, array{mixed, int}>
     * @since 1.4.0
     */
    public static function modes(): array
    {
        return [
            'default' => [null, 0755], 'three octal digits' => ['750', 0750],
            'leading zero' => ['0770', 0770], 'explicit broad mode' => ['0777', 0777],
            'zero string' => ['0000', 0000], 'zero integer' => [0, 0],
            'native octal literal' => [0750, 0750], 'native decimal bits' => [448, 0700],
            'highest native bits' => [0777, 0777],
            'decimal display integer' => [755, 0755], 'too many bits' => [01000, 0755],
            'negative' => [-1, 0755], 'huge integer' => [PHP_INT_MAX, 0755],
            'sticky' => ['1777', 0755], 'setgid' => ['2775', 0755], 'setuid' => ['4755', 0755],
            'five digits' => ['00755', 0755], 'octal prefix' => ['0o755', 0755],
            'hex' => ['0x1ff', 0755], 'eight' => ['0788', 0755], 'partial' => ['0755foo', 0755],
            'spaces' => [' 0777 ', 0755], 'newline' => ["0777\n", 0755],
            'sign' => ['+777', 0755], 'short' => ['77', 0755], 'empty' => ['', 0755],
            'null byte' => ["0777\0", 0755], 'float' => [511.0, 0755],
            'true' => [true, 0755], 'false' => [false, 0755], 'array' => [[0777], 0755],
        ];
    }

    /**
     * Invalid objects are not stringified, even when their conversion would throw.
     *
     * @since 1.4.0
     */
    public function testModeDoesNotCoerceObjects(): void
    {
        $object = new class {
            /**
             * Fail if validation attempts unexpected object conversion.
             *
             * @return string Never returned.
             * @since 1.4.0
             */
            public function __toString(): string { throw new \LogicException('Must not stringify.'); }
        };
        self::assertSame(0755, DirectoryPolicy::mode($object));
    }

    /**
     * Real mkdir keeps umask effective on every new parent and the leaf directory.
     *
     * @param mixed $configured Raw mode or absent setting.
     * @param int $mask Process umask to retain.
     * @param int $expected Expected ordinary POSIX directory bits.
     * @since 1.4.0
     */
    #[DataProvider('posixModes')]
    public function testRecursiveModesHonorUmask(mixed $configured, int $mask, int $expected): void
    {
        if (PHP_OS_FAMILY === 'Windows') { self::markTestSkipped('POSIX mode assertions do not describe Windows ACLs.'); }
        umask($mask);
        (new DirectoryPolicy())->ensure($this->root . '/parent/leaf', $configured);
        foreach (['parent', 'parent/leaf'] as $relative) {
            $path = $this->root . '/' . $relative;
            clearstatcache(true, $path);
            self::assertSame($expected, fileperms($path) & 0777);
        }
        self::assertSame($mask, umask());
    }

    /**
     * Exercise restrictive and permissive masks with fallback and explicit broad modes.
     *
     * @return array<string, array{mixed, int, int}>
     * @since 1.4.0
     */
    public static function posixModes(): array
    {
        return [
            'default no mask' => [null, 0000, 0755], 'default restrictive' => [null, 0027, 0750],
            'invalid fallback' => ['invalid', 0000, 0755], 'invalid masked fallback' => ['0788', 0077, 0700],
            'explicit broad masked' => ['0777', 0027, 0750], 'explicit broad unmasked' => ['0777', 0000, 0777],
            'group mode' => ['0770', 0002, 0770], 'native bits masked' => [0770, 0077, 0700],
        ];
    }

    /**
     * Existing directories keep their modes and never invoke creation/chmod logic.
     *
     * @since 1.4.0
     */
    public function testExistingDirectoryIsUntouched(): void
    {
        $path = $this->root . '/existing';
        mkdir($path, 0700);
        $mode = fileperms($path) & 0777;
        $policy = $this->getMockBuilder(DirectoryPolicy::class)->onlyMethods(['createDirectory'])->getMock();
        $policy->expects(self::never())->method('createDirectory');
        $policy->ensure($path, '0777');
        self::assertSame($mode, fileperms($path) & 0777);
    }

    /**
     * A false result or disappearing destination cannot be mistaken for success.
     *
     * @param bool $reported Native seam's claimed mkdir result.
     * @since 1.4.0
     */
    #[DataProvider('nativeResults')]
    public function testMissingPostconditionFailsRegardlessOfNativeReturn(bool $reported): void
    {
        $policy = $this->getMockBuilder(DirectoryPolicy::class)->onlyMethods(['createDirectory'])->getMock();
        $policy->expects(self::once())->method('createDirectory')->with($this->root . '/missing', 0755)->willReturn($reported);
        $this->expectException(DirectoryCreationException::class);
        $policy->ensure($this->root . '/missing', 'bad');
    }

    /**
     * Supply both native status results for postcondition/race checks.
     *
     * @return array<string, array{bool}>
     * @since 1.4.0
     */
    public static function nativeResults(): array { return ['false' => [false], 'true' => [true]]; }

    /**
     * Concurrent creation succeeds only when the destination really became a directory.
     *
     * @param bool $warning Simulate mkdir's native already-exists warning or false return.
     * @since 1.4.0
     */
    #[DataProvider('nativeResults')]
    public function testConcurrentCreatorIsAcceptedAfterFreshCheck(bool $warning): void
    {
        $policy = $this->getMockBuilder(DirectoryPolicy::class)->onlyMethods(['createDirectory'])->getMock();
        $policy->method('createDirectory')->willReturnCallback(static function (string $path, int $mode) use ($warning): bool {
            mkdir($path, $mode, true);
            if ($warning) { throw new ErrorException('File exists', 0, E_WARNING); }
            return false;
        });
        $path = $this->root . '/raced/leaf';
        $policy->ensure($path, '0750');
        self::assertDirectoryExists($path);
    }

    /**
     * A genuine native mkdir warning becomes a retained diagnostic and restores handlers.
     *
     * @since 1.4.0
     */
    public function testNativeFailureRetainsDiagnosticAndRestoresHandler(): void
    {
        $path = $this->root . '/blocked';
        file_put_contents($path, 'not a directory');
        $probe = static fn(): bool => false;
        $previous = set_error_handler($probe);
        restore_error_handler();
        try {
            (new DirectoryPolicy())->ensure($path . '/leaf', '0755');
            self::fail('A file parent cannot be used as a directory.');
        } catch (DirectoryCreationException $exception) {
            self::assertInstanceOf(ErrorException::class, $exception->getPrevious());
            self::assertSame(E_WARNING, $exception->getPrevious()->getSeverity());
            self::assertSame('not a directory', file_get_contents($path));
        }
        $restored = set_error_handler($probe);
        restore_error_handler();
        self::assertSame($previous, $restored);
    }

    /**
     * Reject non-local, empty and NUL-containing directory inputs before native calls.
     *
     * @param string $path Invalid path with no intended side effects.
     * @since 1.4.0
     */
    #[DataProvider('invalidPaths')]
    public function testInvalidPathsNeverReachMkdir(string $path): void
    {
        $policy = $this->getMockBuilder(DirectoryPolicy::class)->onlyMethods(['createDirectory'])->getMock();
        $policy->expects(self::never())->method('createDirectory');
        $this->expectException(DirectoryCreationException::class);
        $policy->ensure($path);
    }

    /**
     * Supply wrapper and malformed path boundaries without any network activity.
     *
     * @return array<string, array{string}>
     * @since 1.4.0
     */
    public static function invalidPaths(): array
    {
        return ['empty' => [''], 'NUL' => ["invalid\0path"], 'wrapper' => ['file:///never-created']];
    }
}
