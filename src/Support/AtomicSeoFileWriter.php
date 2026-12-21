<?php

namespace Seiger\sSeo\Support;

use ErrorException;
use Closure;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Publish allowlisted SEO files under explicit local CMS roots, one file at a time.
 *
 * The live file is never truncated or unlinked. Cooperating writers share a stable
 * sidecar lock and stage in the same directory before rename. Trusted directory
 * ownership and native locking/rename semantics remain deployment requirements;
 * this is not a sandbox against hostile path replacement or a multisite transaction.
 *
 * @since 1.4.0
 */
abstract class AtomicSeoFileWriter
{
    /**
     * Accept literal UTF-8 text without coercion, NUL or non-text ASCII controls.
     *
     * Transport accepts empty text; callers define content syntax and empty-file rules.
     * XML serialization and robots/llms form validation remain separate policies.
     * No syntax, newline normalization, HTML decoding or PHP evaluation occurs.
     *
     * @param mixed $value Submitted text.
     * @return bool Whether the bytes can be published as plain text.
     * @since 1.4.0
     */
    public static function accepts(mixed $value): bool
    {
        return is_string($value) && preg_match('//u', $value) === 1
            && !preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $value);
    }

    /**
     * Require one portable site-directory segment, including imported legacy keys.
     *
     * @param mixed $key Stored sMultisite key, never coerced from another type.
     * @return string Validated ASCII segment; Windows device names are excluded.
     * @throws InvalidArgumentException On traversal, separators, wrappers or invalid types.
     * @since 1.4.0
     */
    public static function siteKey(mixed $key): string
    {
        if (!is_string($key) || !preg_match('/\A[a-z0-9_-]{1,255}\z/i', $key)
            || preg_match('/\A(?:con|prn|aux|nul|com[1-9]|lpt[1-9])\z/i', $key)) {
            throw new InvalidArgumentException('Invalid SEO file-file site key.');
        }
        return $key;
    }

    /**
     * Resolve a fixed filename without creating directories or opening file content.
     *
     * Configured root symlinks define a trusted canonical anchor. Site directories,
     * destination files and lock files cannot be symlinks or special files. Missing
     * roots resolve from their nearest existing directory for later policy creation.
     *
     * @param mixed $root Explicit EVO_BASE_PATH or EVO_STORAGE_PATH.
     * @param string $filename Fixed filename allowed by the concrete file policy.
     * @param mixed $siteKey Null for the root editor; otherwise a stored site segment.
     * @return string Local destination below the canonical trusted root.
     * @throws InvalidArgumentException On unsafe path syntax or link/special-file targets.
     * @throws DirectoryCreationException On an obstructed root/site directory.
     * @since 1.4.0
     */
    public function destination(mixed $root, string $filename, mixed $siteKey = null): string
    {
        if (!$this->allowsFilename($filename)) {
            throw new InvalidArgumentException('Unsupported SEO file filename.');
        }
        $root = $this->canonicalRoot($root);
        $directory = rtrim($root, '/\\');
        if ($siteKey !== null) {
            $directory .= DIRECTORY_SEPARATOR . self::siteKey($siteKey);
            clearstatcache(true, $directory);
            if (is_link($directory)) {
                throw new InvalidArgumentException('SEO site directory cannot be a link.');
            }
            if (file_exists($directory) && !is_dir($directory)) {
                throw new DirectoryCreationException('SEO site directory is obstructed.');
            }
            if (is_dir($directory) && !$this->contained((string)realpath($directory), $root)) {
                throw new InvalidArgumentException('SEO site directory leaves its root.');
            }
        }
        $path = $directory . DIRECTORY_SEPARATOR . $filename;
        $this->regular($path);
        $this->regular($path . '.lock');
        return $path;
    }

    /**
     * Stage a complete text file and replace the destination only after checked I/O.
     *
     * Short writes are retried; false/zero write, flush, sync, mode, close or rename
     * failures leave the old destination intact. No copy/unlink replacement fallback
     * is permitted. Existing file modes are retained, new files use 0644 & ~umask.
     * No read/require of destination contents occurs. Direct edits are serialized;
     * concrete policies may register generation state before replacement.
     *
     * @param mixed $root Explicit local CMS root.
     * @param string $filename Fixed filename allowed by the concrete file policy.
     * @param mixed $content Valid UTF-8 plain text, including an explicitly empty file.
     * @param mixed $siteKey Optional stored site segment.
     * @param mixed $directoryMode CMS new_folder_permissions, interpreted by DirectoryPolicy.
     * @return void After successful publication.
     * @throws RuntimeException Concrete policy exception on I/O failure, retaining its cause.
     * @throws InvalidArgumentException For invalid content or path policy.
     * @throws DirectoryCreationException On directory creation failure.
     * @since 1.4.0
     */
    public function write(mixed $root, string $filename, mixed $content, mixed $siteKey = null, mixed $directoryMode = null): void
    {
        if (!self::accepts($content)) { throw new InvalidArgumentException('Invalid SEO file content.'); }
        $this->withFileLock($root, $filename, $siteKey, $directoryMode, function (string $path, $lock) use ($content): void {
            $this->beforeReplace($path, $lock);
            $this->replaceLocked($path, $content);
        });
    }

    /**
     * Resolve/create one trusted destination and hold its stable sidecar during a callback.
     *
     * Locks cover generation-state checks as well as file replacement. The callback
     * must not open a second exclusive lock on the same path. Native failures use
     * the concrete writer exception; path/directory failures retain their contract.
     *
     * @param mixed $root Explicit trusted CMS root.
     * @param string $filename Concrete policy basename.
     * @param mixed $siteKey Optional single site segment.
     * @param mixed $directoryMode Raw directory permissions.
     * @param Closure(string,resource):mixed $callback Operation under exclusive lock.
     * @return mixed Callback result, including a deliberate non-publication result.
     * @since 1.4.0
     */
    protected function withFileLock(mixed $root, string $filename, mixed $siteKey, mixed $directoryMode, Closure $callback): mixed
    {
        $path = $this->destination($root, $filename, $siteKey);
        $lock = null;
        try {
            $this->directoryPolicy()->ensure(dirname($path), $directoryMode);
            $path = $this->destination($root, $filename, $siteKey);
            $directory = realpath(dirname($path));
            if ($directory === false || !is_writable($directory)) { throw new RuntimeException('SEO file directory is not writable.'); }
            $path = $directory . DIRECTORY_SEPARATOR . $filename;
            $this->regular($path . '.lock');
            $lock = $this->io('fopen', $path . '.lock', 'c+b');
            if ($lock === false || !$this->io('flock', $lock, LOCK_EX)) { throw new RuntimeException('Cannot lock SEO file.'); }
            $this->regular($path);
            return $callback($path, $lock);
        } catch (DirectoryCreationException|InvalidArgumentException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw $this->writeFailure($exception);
        } finally {
            if (is_resource($lock)) { fclose($lock); }
        }
    }

    /**
     * Replace only the live file while its caller holds the stable sidecar lock.
     *
     * @param string $path Canonical, revalidated fixed destination.
     * @param string $content Complete literal text.
     * @return void After one checked rename; earlier failures retain the old file.
     * @since 1.4.0
     */
    protected function replaceLocked(string $path, string $content): void
    {
        $this->replaceChunksLocked($path, [$content]);
    }

    /**
     * Stage trusted serialized chunks while holding the existing publication lock.
     *
     * Concrete callers validate complete content before this boundary. Iterator,
     * short-write, flush, close and rename failures retain the previous live file.
     *
     * @param string $path Canonical fixed destination under the held lock.
     * @param iterable<string> $chunks Literal text fragments from a validated document.
     * @since 1.4.0
     */
    protected function replaceChunksLocked(string $path, iterable $chunks): void
    {
        $directory = dirname($path);
        $filename = basename($path);
        $stream = null;
        $temporary = null;
        try {
            $permissions = is_file($path) ? $this->io('fileperms', $path) : (0644 & ~umask());
            if ($permissions === false || (is_file($path) && (!is_writable($path) || !($permissions & 0222)))) {
                throw new RuntimeException('SEO file file is not writable.');
            }
            $candidate = $directory . DIRECTORY_SEPARATOR . '.' . $filename . '.' . bin2hex(random_bytes(16)) . '.tmp';
            $stream = $this->io('fopen', $candidate, 'x+b');
            if ($stream === false) { throw new RuntimeException('Cannot create staged SEO file file.'); }
            $temporary = $candidate;
            if (!$this->io('chmod', $temporary, 0600)) { throw new RuntimeException('Cannot stage SEO file privately.'); }
            foreach ($chunks as $content) {
                $length = strlen($content);
                for ($offset = 0; $offset < $length; $offset += $written) {
                    $chunk = substr($content, $offset, 8192);
                    $written = $this->io('fwrite', $stream, $chunk);
                    if (!is_int($written) || $written <= 0 || $written > strlen($chunk)) {
                        throw new RuntimeException('Incomplete SEO file write.');
                    }
                }
            }
            if (!$this->io('fflush', $stream) || !$this->io('chmod', $temporary, $permissions & 0777)
                || !$this->io('fsync', $stream)) {
                throw new RuntimeException('Cannot flush staged SEO file.');
            }
            if (!$this->io('fclose', $stream)) { throw new RuntimeException('Cannot close staged SEO file.'); }
            $stream = null;
            $this->regular($path);
            if (!$this->io('rename', $temporary, $path)) { throw new RuntimeException('Cannot replace SEO file file.'); }
            $temporary = null;
            clearstatcache(true, $path);
        } finally {
            if (is_resource($stream)) { fclose($stream); }
            if ($temporary !== null && is_file($temporary)) { unlink($temporary); }
        }
    }

    /**
     * Allow a concrete writer to update coordination metadata under the same lock.
     *
     * @param string $path Canonical destination.
     * @param resource $lock Exclusively locked stable sidecar.
     * @return void Before staging; the text editors require no metadata.
     * @since 1.4.0
     */
    protected function beforeReplace(string $path, $lock): void {}

    /** Supply the common mkdir/umask/error policy without changing existing modes. @since 1.4.0 */
    protected function directoryPolicy(): DirectoryPolicy { return new DirectoryPolicy(); }

    /**
     * Resolve an absolute local root while permitting missing ordinary directories.
     *
     * @param mixed $root Operator-owned directory path.
     * @return string Canonical anchor plus validated missing components.
     * @throws InvalidArgumentException On nonlocal/ambiguous root syntax.
     * @throws DirectoryCreationException On a file obstructing the directory tree.
     * @since 1.4.0
     */
    protected function canonicalRoot(mixed $root): string
    {
        $root = $this->localPath($root);
        $probe = rtrim($root, '/');
        if ($probe === '') { $probe = '/'; }
        if (preg_match('/\A[a-z]:\z/i', $probe)) { $probe .= '/'; }
        $missing = [];
        while (!is_dir($probe)) {
            if (file_exists($probe) || is_link($probe)) { throw new DirectoryCreationException('SEO file root is obstructed.'); }
            $parent = dirname($probe);
            if ($parent === $probe) { throw new InvalidArgumentException('Cannot resolve SEO file root.'); }
            array_unshift($missing, basename($probe));
            $probe = $parent;
        }
        $canonical = realpath($probe);
        if ($canonical === false) { throw new DirectoryCreationException('Cannot resolve SEO file directory.'); }
        return $missing === [] ? $canonical : rtrim($canonical, '/\\') . DIRECTORY_SEPARATOR . implode(DIRECTORY_SEPARATOR, $missing);
    }

    /**
     * Validate absolute local syntax without following any path components.
     *
     * Candidate paths are compared with trusted roots before their site directory
     * is resolved; an arbitrary candidate symlink cannot establish a trust anchor.
     *
     * @param mixed $root Operator root or candidate local filename.
     * @return string Absolute path with native separators normalized to slashes.
     * @throws InvalidArgumentException On wrappers, traversal or ambiguous syntax.
     * @since 1.4.0
     */
    protected function localPath(mixed $root): string
    {
        if (!is_string($root) || $root === '' || preg_match('/[\x00-\x1f\x7f?#]/', $root)
            || str_starts_with($root, '//') || str_starts_with($root, '\\')) {
            throw new InvalidArgumentException('Invalid local SEO file root.');
        }
        $syntax = $root;
        if (PHP_OS_FAMILY === 'Windows' && preg_match('~\A[a-z]:[/\\\\]~i', $root)) { $syntax = substr($root, 2); }
        if (str_contains($syntax, ':') || (PHP_OS_FAMILY !== 'Windows' && str_contains($syntax, '\\'))
            || (PHP_OS_FAMILY === 'Windows' ? !preg_match('~\A[a-z]:[/\\\\]~i', $root) : !str_starts_with($root, '/'))) {
            throw new InvalidArgumentException('SEO file root must be an absolute local path.');
        }
        $root = str_replace('\\', '/', $root);
        foreach (explode('/', $root) as $part) {
            if ($part === '.' || $part === '..') { throw new InvalidArgumentException('Ambiguous SEO file root.'); }
        }
        $root = preg_replace('~/+~', '/', $root);
        $root = rtrim($root, '/');
        if (preg_match('/\A[a-z]:\z/i', $root)) { return $root . '/'; }
        return $root === '' ? '/' : $root;
    }

    /** @return list<string> Fixed basenames permitted by the concrete policy. @since 1.4.0 */
    abstract protected function filenames(): array;

    /** Let concrete policies admit generated literal names while keeping text-editor basenames fixed. @since 1.4.0 */
    protected function allowsFilename(string $filename): bool { return in_array($filename, $this->filenames(), true); }

    /**
     * Preserve each public writer's exception contract around the shared protocol.
     *
     * @param Throwable $cause Checked native diagnostic or protocol failure.
     * @return RuntimeException Concrete writer exception retaining the cause.
     * @since 1.4.0
     */
    abstract protected function writeFailure(Throwable $cause): RuntimeException;

    /** Compare canonical directories at a separator boundary, with native Windows case rules. @since 1.4.0 */
    private function contained(string $path, string $root): bool
    {
        $path = rtrim(str_replace('\\', '/', $path), '/');
        $root = rtrim(str_replace('\\', '/', $root), '/');
        if (PHP_OS_FAMILY === 'Windows') { $path = strtolower($path); $root = strtolower($root); }
        return $path === $root || str_starts_with($path, $root . '/');
    }

    /** Reject static links/special files without opening their content. @since 1.4.0 */
    private function regular(string $path): void
    {
        clearstatcache(true, $path);
        if (is_link($path) || (file_exists($path) && !is_file($path))) {
            throw new InvalidArgumentException('SEO file destination must be a regular file.');
        }
    }

    /**
     * Convert one native I/O warning to a checked exception, forwarding other severities.
     *
     * @param string $function Fixed internal native function.
     * @param mixed ...$arguments Native arguments.
     * @return mixed Native result checked by the publication protocol.
     * @since 1.4.0
     */
    protected function io(string $function, mixed ...$arguments): mixed
    {
        $previous = null;
        $previous = set_error_handler(static function (int $severity, string $message, string $file, int $line) use (&$previous) {
            if ($severity === E_WARNING) { throw new ErrorException($message, 0, $severity, $file, $line); }
            return $previous !== null ? $previous($severity, $message, $file, $line) : false;
        });
        try { return $function(...$arguments); }
        finally { restore_error_handler(); }
    }
}
