<?php

namespace Seiger\sSeo\Support;

use ErrorException;

/**
 * Create package directories using one validated mode without overriding the host umask.
 *
 * Existing directories and their permissions remain untouched. This is a creation
 * policy, not a path sandbox, ownership repair or Windows ACL implementation.
 *
 * @since 1.4.0
 */
class DirectoryPolicy
{
    /**
     * Interpret textual octal modes or native permission bits, otherwise use 0755.
     *
     * Strings have exactly three octal digits with an optional leading zero.
     * Native integers are already bitmasks (PHP 0755 is decimal 493), not decimal
     * digit representations. Only ordinary rwx bits are accepted; no special bits.
     * No coercion invokes user objects, floats, booleans or partial numeric strings.
     *
     * @param mixed $configured Raw CMS new_folder_permissions or caller bitmask.
     * @return int Ordinary POSIX permission bits, before the OS applies umask.
     * @since 1.4.0
     */
    public static function mode(mixed $configured = null): int
    {
        if (is_int($configured) && $configured >= 0 && $configured <= 0777) {
            return $configured;
        }
        if (is_string($configured) && preg_match('/\A0?[0-7]{3}\z/', $configured) === 1) {
            return octdec($configured);
        }
        return 0755;
    }

    /**
     * Establish a local directory recursively or fail before its caller writes a file.
     *
     * mkdir receives the validated mode and retains native umask behavior. There
     * is no chmod or temporary umask change. A simultaneous creator is accepted
     * only after checking the directory postcondition afresh. Partial parent
     * directories are not removed on failure because another writer may use them.
     *
     * @param string $directory Local directory in the caller's trusted storage tree.
     * @param mixed $configured Raw CMS mode; invalid values use 0755.
     * @return void Once the directory exists; writability remains a caller/I/O concern.
     * @throws DirectoryCreationException When the directory cannot be established.
     * @since 1.4.0
     */
    public function ensure(string $directory, mixed $configured = null): void
    {
        if ($directory === '' || str_contains($directory, "\0") || str_contains($directory, '://')) {
            throw new DirectoryCreationException('Invalid local directory.');
        }
        clearstatcache(true, $directory);
        if (is_dir($directory)) {
            return;
        }
        $failure = null;
        try {
            $created = $this->createDirectory($directory, self::mode($configured));
            if (!$created) {
                $failure = new \RuntimeException('mkdir returned false.');
            }
        } catch (ErrorException $exception) {
            $failure = $exception;
        }
        clearstatcache(true, $directory);
        if (!is_dir($directory)) {
            throw new DirectoryCreationException('Cannot create sSeo directory.', 0, $failure);
        }
    }

    /**
     * Convert a native mkdir warning into a checked creation failure with diagnostics.
     *
     * Other severities reach the prior handler. The handler is restored after this
     * single call, preserving application/PHPUnit notice and deprecation reporting.
     *
     * @param string $directory Local recursive destination.
     * @param int $mode Validated ordinary permission bits.
     * @return bool Native mkdir result, followed by an independent directory check.
     * @since 1.4.0
     */
    protected function createDirectory(string $directory, int $mode): bool
    {
        $previousHandler = null;
        $previousHandler = set_error_handler(static function (int $severity, string $message, string $file, int $line) use (&$previousHandler) {
            if ($severity === E_WARNING) {
                throw new ErrorException($message, 0, $severity, $file, $line);
            }
            return $previousHandler !== null ? $previousHandler($severity, $message, $file, $line) : false;
        });
        try {
            return mkdir($directory, $mode, true);
        } finally {
            restore_error_handler();
        }
    }
}
