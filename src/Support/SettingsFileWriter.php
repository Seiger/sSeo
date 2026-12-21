<?php

namespace Seiger\sSeo\Support;

use ErrorException;
use RuntimeException;
use Throwable;

/**
 * Serialize cooperating settings writers and publish complete local PHP configurations.
 *
 * A persistent sidecar lock protects the read/render/replace transaction. The
 * replacement is staged in the destination directory; the live file is never
 * truncated or unlinked. Directory ownership and filesystem locking/rename
 * semantics remain deployment requirements; unrelated writers must use this lock.
 *
 * @since 1.4.0
 */
class SettingsFileWriter
{
    /** Read a fresh trusted config without requiring write permission or creating directories/sidecars. @since 1.4.0 */
    public function snapshot(string $path): array
    {
        try {
            if (str_contains($path, '://')) { throw new RuntimeException('Settings must use a local path.'); }
            $this->assertRegularFile($path); $this->assertRegularFile($path . '.lock');
            return is_file($path) ? $this->read($path) : [];
        } catch (Throwable $exception) { throw new SettingsWriteException('Cannot read settings snapshot.', 0, $exception); }
    }

    /**
     * Render against the latest configuration while holding the stable exclusive lock.
     *
     * Missing configurations start with an empty array. Malformed/non-array files
     * fail closed. The render callback may reject stale keys before staging;
     * unconditional callers retain serialized merge semantics. Temporary resources are released,
     * but the sidecar must remain on disk so waiters keep using the same inode.
     *
     * @param string $path Local configuration in a writable or creatable directory.
     * @param callable(array): string $render Merge submitted fields and serialize the full config.
     * @param mixed $directoryPermissions Raw CMS mode or native bits; invalid values use 0755.
     * @return void Only after a complete replacement has succeeded.
     * @throws SettingsWriteException On read, render, locking or filesystem failure.
     * @since 1.4.0
     */
    public function update(string $path, callable $render, mixed $directoryPermissions = null): void
    {
        $lock = null;
        $temporary = null;
        $stream = null;
        try {
            if (str_contains($path, '://')) {
                throw new RuntimeException('Settings must use a local path.');
            }
            $this->directoryPolicy()->ensure(dirname($path), $directoryPermissions);
            $directory = realpath(dirname($path));
            if ($directory === false || !is_writable($directory)) {
                throw new RuntimeException('Invalid settings directory.');
            }
            $path = $directory . DIRECTORY_SEPARATOR . basename($path);
            $lockPath = $path . '.lock';
            $this->assertRegularFile($lockPath);
            $lock = $this->io('fopen', $lockPath, 'c+b');
            if ($lock === false || !$this->io('flock', $lock, LOCK_EX)) {
                throw new RuntimeException('Cannot lock settings.');
            }

            $this->assertRegularFile($path);
            $exists = is_file($path);
            if ($exists && (!is_readable($path) || !is_writable($path))) {
                throw new RuntimeException('Settings are not readable and writable.');
            }
            $permissions = $exists ? $this->io('fileperms', $path) : (0644 & ~umask());
            if ($permissions === false) {
                throw new RuntimeException('Cannot read settings permissions.');
            }
            $current = $exists ? $this->read($path) : [];
            $content = $render($current);
            if (!is_string($content) || $content === '') {
                throw new RuntimeException('Empty or invalid settings serialization.');
            }

            $candidate = $directory . DIRECTORY_SEPARATOR . '.' . basename($path) . '.' . bin2hex(random_bytes(16)) . '.tmp';
            $stream = $this->io('fopen', $candidate, 'x+b');
            if ($stream === false) {
                throw new RuntimeException('Cannot create staged settings.');
            }
            // Claim cleanup ownership only after exclusive creation succeeded.
            $temporary = $candidate;
            if (!$this->io('chmod', $temporary, 0600)) {
                throw new RuntimeException('Cannot stage settings privately.');
            }
            $length = strlen($content);
            for ($offset = 0; $offset < $length; $offset += $written) {
                $written = $this->io('fwrite', $stream, substr($content, $offset, 8192));
                if (!is_int($written) || $written <= 0) {
                    throw new RuntimeException('Incomplete settings write.');
                }
            }
            if (!$this->io('fflush', $stream)
                || !$this->io('chmod', $temporary, $permissions & 0777)
                || !$this->io('fsync', $stream)) {
                throw new RuntimeException('Cannot flush settings.');
            }
            $closed = $this->io('fclose', $stream);
            if (!$closed) {
                throw new RuntimeException('Cannot close staged settings.');
            }
            $stream = null;
            // No unlink/copy fallback: failed replacement must leave the old file intact.
            $this->invalidate($path);
            if (!$this->io('rename', $temporary, $path)) {
                throw new RuntimeException('Cannot replace settings.');
            }
            $temporary = null;
            clearstatcache(true, $path);
            // Publication is committed. A cache API error cannot roll it back or
            // turn it into a reported write failure; retain the diagnostic instead.
            try {
                $this->invalidate($path);
            } catch (Throwable $exception) {
                error_log('sSeo settings published; opcode invalidation failed: ' . $exception->getMessage());
            }
        } catch (Throwable $exception) {
            if ($exception instanceof SettingsConflictException) { throw $exception; }
            throw new SettingsWriteException('Cannot save sSeo settings.', 0, $exception);
        } finally {
            // Closing the persistent lock releases it, including on exceptions.
            // Cleanup failures remain visible, rather than being silently suppressed.
            try {
                if (is_resource($stream)) {
                    fclose($stream);
                }
                if ($temporary !== null && is_file($temporary)) {
                    unlink($temporary);
                }
            } finally {
                if (is_resource($lock)) {
                    fclose($lock);
                }
            }
        }
    }

    /**
     * Use the same directory creation policy as robots, llms and multisite sitemap.
     *
     * @return DirectoryPolicy Validates mode, respects umask and checks mkdir failures.
     * @since 1.4.0
     */
    protected function directoryPolicy(): DirectoryPolicy
    {
        return new DirectoryPolicy();
    }

    /**
     * Reject links and special files before using a fixed configuration or lock path.
     *
     * Trusted directory ownership is still required against replacement races.
     *
     * @param string $path Canonical-parent local filename.
     * @return void
     * @since 1.4.0
     */
    private function assertRegularFile(string $path): void
    {
        clearstatcache(true, $path);
        if (is_link($path) || (file_exists($path) && !is_file($path))) {
            throw new RuntimeException('Settings path is not a regular file.');
        }
    }

    /**
     * Load the latest literal configuration inside the writer lock, bypassing stale opcodes.
     *
     * @param string $path Existing trusted PHP configuration.
     * @return array Current settings, including unrecognized server-owned keys.
     * @since 1.4.0
     */
    private function read(string $path): array
    {
        $this->invalidate($path);
        $settings = (static fn() => require $path)();
        if (!is_array($settings)) {
            throw new RuntimeException('Settings file must return an array.');
        }
        return $settings;
    }

    /**
     * Force removal of cached config opcodes when this PHP process can see them.
     *
     * @param string $path Local configuration, possibly not created yet.
     * @return void
     * @since 1.4.0
     */
    private function invalidate(string $path): void
    {
        if (function_exists('opcache_is_script_cached') && $this->io('opcache_is_script_cached', $path)
            && !$this->io('opcache_invalidate', $path, true)) {
            throw new RuntimeException('Cannot invalidate settings opcodes.');
        }
    }

    /**
     * Turn native I/O warnings into an explicit failed transaction, retaining diagnostics.
     *
     * The handler covers only one native call and is restored before user serialization
     * or other application code. Other severities are forwarded to the previous
     * handler, retaining PHPUnit/application notice and deprecation diagnostics.
     * It does not alter error_reporting.
     * This narrow seam also permits deterministic filesystem failure tests.
     *
     * @param string $function Fixed internal native filesystem function name.
     * @param mixed ...$arguments Native function arguments.
     * @return mixed Native result, checked by the transaction.
     * @throws ErrorException On a native filesystem warning.
     * @since 1.4.0
     */
    protected function io(string $function, mixed ...$arguments): mixed
    {
        $previousHandler = null;
        $previousHandler = set_error_handler(static function (int $severity, string $message, string $file, int $line) use (&$previousHandler) {
            if ($severity === E_WARNING) {
                throw new ErrorException($message, 0, $severity, $file, $line);
            }
            return $previousHandler !== null ? $previousHandler($severity, $message, $file, $line) : false;
        });
        try {
            return $function(...$arguments);
        } finally {
            restore_error_handler();
        }
    }
}
