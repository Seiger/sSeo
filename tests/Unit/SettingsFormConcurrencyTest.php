<?php

namespace Seiger\sSeo\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Seiger\sSeo\Support\SettingsFileWriter;
use Seiger\sSeo\Support\SettingsFormState;

/** Verify changed-key checks occur after a real contended lock in an independent PHP process. @since 1.4.0 */
class SettingsFormConcurrencyTest extends TestCase
{
    /** A waiting save rejects overlapping keys and merges unrelated changes only after the parent releases lock. @since 1.4.0 */
    #[DataProvider('concurrentKeys')]
    public function testReadAfterContention(bool $overlap): void
    {
        $root = sys_get_temp_dir() . '/sseo-settings-cas-' . bin2hex(random_bytes(12)); mkdir($root, 0700);
        $path = $root . '/sSeo.php'; $initial = ['paginates_get' => 'page', 'manage_www' => 0];
        file_put_contents($path, '<?php return ' . var_export($initial, true) . ';');
        $versions = SettingsFormState::capture('configure', $initial, [], ['paginates_get'])['versions'];
        $lock = fopen($path . '.lock', 'c+b'); self::assertTrue(flock($lock, LOCK_EX));
        $process = null; $pipes = [];
        try {
            $process = proc_open([PHP_BINARY, '-d', 'error_reporting=-1', dirname(__DIR__) . '/Fixtures/settings-form-conflict-worker.php',
                $path, json_encode($versions, JSON_THROW_ON_ERROR), $root . '/ready'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            self::assertIsResource($process); fclose($pipes[0]); unset($pipes[0]);
            stream_set_timeout($pipes[1], 10); stream_set_timeout($pipes[2], 10);
            $deadline = hrtime(true) + 10_000_000_000;
            while (!is_file($root . '/ready')) {
                if (hrtime(true) >= $deadline) { self::fail('Worker did not reach native flock.'); }
                usleep(1000); clearstatcache(true, $root . '/ready');
            }
            $current = array_replace($initial, $overlap ? ['paginates_get' => 'ParentEdit'] : ['manage_www' => 2]);
            $source = '<?php return ' . var_export($current, true) . ';';
            file_put_contents($path, $source);
            flock($lock, LOCK_UN); fclose($lock); $lock = null;
            $output = stream_get_contents($pipes[1]); $errors = stream_get_contents($pipes[2]);
            fclose($pipes[1]); fclose($pipes[2]); $pipes = [];
            self::assertSame(0, proc_close($process), $errors); $process = null;
            self::assertSame('', $errors); self::assertSame($overlap ? 'conflict' : 'saved', $output);
            self::assertSame($overlap ? $current : array_replace($current, ['paginates_get' => 'ChildEdit']), (new SettingsFileWriter())->snapshot($path));
            if ($overlap) { self::assertSame($source, file_get_contents($path)); }
            self::assertSame([], glob($root . '/.sSeo.php.*.tmp'));
            $probe = fopen($path . '.lock', 'c+b'); self::assertTrue(flock($probe, LOCK_EX | LOCK_NB)); fclose($probe);
        } finally {
            if (is_resource($lock)) { fclose($lock); }
            if (is_resource($process)) { if (proc_get_status($process)['running']) { proc_terminate($process); } foreach ($pipes as $pipe) { if (is_resource($pipe)) { fclose($pipe); } } proc_close($process); }
            foreach (glob($root . '/*') as $file) { unlink($file); } rmdir($root);
        }
    }

    /** @return array<string,array{bool}> Both comparison outcomes must honor the same native boundary. @since 1.4.0 */
    public static function concurrentKeys(): array { return ['overlap' => [true], 'independent' => [false]]; }
}
