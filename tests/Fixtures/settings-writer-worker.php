<?php

// Isolated CLI transaction worker. Only the caller's disposable config is writable.
require dirname(__DIR__) . '/bootstrap.php';

use Seiger\sSeo\Controllers\sSeoController;
use Seiger\sSeo\Support\SettingsFileWriter;

/**
 * Expose the point before blocking so the parent can coordinate two real writers.
 *
 * @since 1.4.0
 */
class CoordinatedSettingsWriter extends SettingsFileWriter
{
    /**
     * Announce lock contention without changing native file/lock behavior.
     *
     * @param string $function Native operation.
     * @param mixed ...$arguments Native arguments.
     * @return mixed Native result.
     * @since 1.4.0
     */
    protected function io(string $function, mixed ...$arguments): mixed
    {
        if ($function === 'flock') {
            echo "WAITING\n";
            fflush(STDOUT);
        }
        return parent::io($function, ...$arguments);
    }
}

try {
    $serializer = new ReflectionMethod(sSeoController::class, 'dumpSettingsPhp');
    $controller = new sSeoController();
    if ($argv[3] === 'cache') {
        if (!opcache_compile_file($argv[1]) || !opcache_is_script_cached($argv[1])) {
            throw new RuntimeException('Cannot prime config opcode cache.');
        }
        $old = require $argv[1];
        file_put_contents($argv[1], $serializer->invoke($controller, $old + ['external' => true]));
        if (array_key_exists('external', require $argv[1])) {
            throw new RuntimeException('The fixture did not produce stale opcodes.');
        }
        echo "CACHED_STALE\n";
    }
    (new CoordinatedSettingsWriter())->update($argv[1], static function (array $current) use ($argv, $serializer, $controller): string {
        echo "READ\n";
        fflush(STDOUT);
        if ($argv[3] === 'pause' && trim((string)fgets(STDIN)) !== 'continue') {
            throw new RuntimeException('Missing parent handshake.');
        }
        return $serializer->invoke($controller, array_merge($current, json_decode($argv[2], true, flags: JSON_THROW_ON_ERROR)));
    });
    if ($argv[3] === 'cache' && (require $argv[1]) !== ['old' => 1, 'external' => true, 'new' => 2]) {
        throw new RuntimeException('Cached reader missed the published configuration.');
    }
    echo "DONE\n";
} catch (Throwable $exception) {
    fwrite(STDERR, (string)$exception);
    exit(1);
}
