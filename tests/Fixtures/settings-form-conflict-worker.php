<?php

// This isolated CLI worker can write only the caller's disposable config/handshake.
require dirname(__DIR__) . '/bootstrap.php';

use Seiger\sSeo\Support\SettingsFileWriter;
use Seiger\sSeo\Support\SettingsFormState;
use Seiger\sSeo\Support\SettingsConflictException;

/** Expose the point before native lock contention, keeping actual read/compare/publication intact. @since 1.4.0 */
class WaitingFormWriter extends SettingsFileWriter
{
    /** Keep the handshake in the owned temporary directory. @since 1.4.0 */
    public function __construct(private string $ready) {}
    /** Announce the native lock boundary without bypassing flock. @since 1.4.0 */
    protected function io(string $function, mixed ...$arguments): mixed
    {
        if ($function === 'flock') { file_put_contents($this->ready, 'ready'); }
        return parent::io($function, ...$arguments);
    }
}

try {
    $versions = json_decode($argv[2], true, flags: JSON_THROW_ON_ERROR);
    $changed = SettingsFormState::changes('configure', ['paginates_get' => 'ChildEdit'], $versions);
    (new WaitingFormWriter($argv[3]))->update($argv[1], static function (array $current) use ($changed, $versions): string {
        SettingsFormState::check('configure', $current, $changed, $versions);
        return '<?php return ' . var_export(array_replace($current, $changed), true) . ';';
    });
    echo 'saved';
} catch (SettingsConflictException) { echo 'conflict'; }
catch (Throwable $exception) { fwrite(STDERR, (string)$exception); exit(1); }
