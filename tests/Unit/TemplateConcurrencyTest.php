<?php

namespace Seiger\sSeo\Tests\Unit;

use Illuminate\Database\SQLiteConnection;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Seiger\sSeo\Support\SettingsFormState;
use Seiger\sSeo\Support\TemplateSettings;
use Seiger\sSeo\Support\TemplateSettingsWriter;

if (!defined('EVO_SANITIZE_SEED')) { define('EVO_SANITIZE_SEED', '__sseo_fixture_seed__'); }

/** Verify committed foreign changes and bounded retries with independent native PHP/SQLite connections. @since 1.4.0 */
class TemplateConcurrencyTest extends TestCase
{
    /** A committed update/insert after the child's read must conflict; an unrelated committed key must survive a retried save. @since 1.4.0 */
    #[DataProvider('concurrentChanges')]
    public function testConcurrentCommitBetweenSnapshotAndWrite(string $scenario): void
    {
        $root = sys_get_temp_dir() . '/sseo-template-race-' . bin2hex(random_bytes(12)); mkdir($root, 0700);
        $file = $root . '/settings.sqlite'; $pdo = new PDO('sqlite:' . $file); $db = new SQLiteConnection($pdo, '', '', ['driver' => 'sqlite']);
        $db->statement('PRAGMA journal_mode=WAL'); $db->statement('PRAGMA busy_timeout=5000');
        $db->statement('CREATE TABLE system_settings (setting_name TEXT PRIMARY KEY, setting_value TEXT)');
        $description = 'sseo_meta_description_document_base'; $title = 'sseo_meta_title_document_base'; $keywords = 'sseo_meta_keywords_document_base';
        $initial = [$description => 'Old description', $keywords => 'Old keywords'];
        if ($scenario !== 'insert') { $initial[$title] = 'Old title'; }
        foreach ($initial as $key => $value) { $db->table('system_settings')->insert(['setting_name' => $key, 'setting_value' => $value]); }
        $keys = [$description, $title];
        $versions = SettingsFormState::capture('templates', (new TemplateSettingsWriter($db))->snapshot($keys), TemplateSettings::defaults($keys), $keys)['versions'];
        $process = null; $pipes = []; $locked = false;
        try {
            $pdo->exec('BEGIN IMMEDIATE'); $locked = true;
            $externalKey = $scenario === 'independent' ? $keywords : $title;
            $db->table('system_settings')->updateOrInsert(['setting_name' => $externalKey], ['setting_value' => 'Parent committed']);
            $process = proc_open([PHP_BINARY, '-d', 'error_reporting=-1', dirname(__DIR__) . '/Fixtures/template-conflict-worker.php',
                $file, json_encode($versions, JSON_THROW_ON_ERROR), $root . '/ready', $root . '/continue'],
                [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            self::assertIsResource($process); fclose($pipes[0]); unset($pipes[0]);
            stream_set_timeout($pipes[1], 15); stream_set_timeout($pipes[2], 15);
            $deadline = hrtime(true) + 10_000_000_000;
            while (!is_file($root . '/ready')) {
                if (hrtime(true) >= $deadline) { self::fail('Child did not read its pre-commit transaction snapshot.'); }
                usleep(1000); clearstatcache(true, $root . '/ready');
            }
            $pdo->exec('COMMIT'); $locked = false; file_put_contents($root . '/continue', 'parent-committed');
            $output = stream_get_contents($pipes[1]); $errors = stream_get_contents($pipes[2]);
            fclose($pipes[1]); fclose($pipes[2]); $pipes = [];
            self::assertSame(0, proc_close($process), $errors); $process = null;
            self::assertSame('', $errors); self::assertSame($scenario === 'independent' ? 'saved' : 'conflict', $output);
            $saved = (new TemplateSettingsWriter($db))->snapshot([$description, $title, $keywords]);
            self::assertSame('Parent committed', $saved[$externalKey]);
            self::assertSame($scenario === 'independent' ? 'Child description' : 'Old description', $saved[$description]);
            if ($scenario === 'independent') { self::assertSame('Child title', $saved[$title]); }
        } finally {
            if ($locked) { $pdo->exec('ROLLBACK'); }
            if (is_resource($process)) { if (proc_get_status($process)['running']) { proc_terminate($process); } foreach ($pipes as $pipe) { if (is_resource($pipe)) { fclose($pipe); } } proc_close($process); }
            $db->disconnect(); unset($pdo);
            foreach ([$file, $file . '-wal', $file . '-shm', $root . '/ready', $root . '/continue'] as $path) { if (is_file($path)) { unlink($path); } }
            rmdir($root);
        }
    }

    /** @return array<string,array{string}> Updating, inserting and editing an independent key exercise distinct retry outcomes. @since 1.4.0 */
    public static function concurrentChanges(): array { return ['update' => ['update'], 'insert' => ['insert'], 'independent' => ['independent']]; }
}
