<?php

// Real PHP/SQLite concurrency harness. Only caller-owned temp DB/handshake files are writable.
require dirname(__DIR__) . '/bootstrap.php';
if (!defined('EVO_SANITIZE_SEED')) { define('EVO_SANITIZE_SEED', '__sseo_fixture_seed__'); }

use Illuminate\Database\SQLiteConnection;
use Seiger\sSeo\Support\SettingsConflictException;
use Seiger\sSeo\Support\SettingsFormState;
use Seiger\sSeo\Support\TemplateSettingsWriter;

try {
    $db = new SQLiteConnection(new PDO('sqlite:' . $argv[1]), '', '', ['driver' => 'sqlite']);
    $db->statement('PRAGMA busy_timeout=5000'); $first = true;
    $db->beforeExecuting(static function (string $query) use ($argv, &$first): void {
        if ($first && (str_starts_with($query, 'update') || str_starts_with($query, 'insert'))) {
            $first = false; file_put_contents($argv[3], 'snapshot-read');
            $deadline = hrtime(true) + 10_000_000_000;
            while (!is_file($argv[4])) {
                if (hrtime(true) >= $deadline) { throw new RuntimeException('Missing parent commit handshake.'); }
                usleep(1000); clearstatcache(true, $argv[4]);
            }
        }
    });
    $versions = json_decode($argv[2], true, flags: JSON_THROW_ON_ERROR);
    $changed = SettingsFormState::changes('templates', ['sseo_meta_description_document_base' => 'Child description', 'sseo_meta_title_document_base' => 'Child title'], $versions);
    try { (new TemplateSettingsWriter($db))->save($changed, $versions); echo 'saved'; }
    catch (SettingsConflictException) { echo 'conflict'; }
    $db->disconnect();
} catch (Throwable $exception) { fwrite(STDERR, (string)$exception); exit(1); }
