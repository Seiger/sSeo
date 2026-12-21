<?php

namespace Seiger\sSeo\Support;

use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * Compare changed template keys and publish one transactional settings batch.
 *
 * Existing rows are locked and rechecked on the write connection. Conditional
 * updates and primary-key inserts also detect missing/deleted/inserted rows.
 * The host must supply a transactional table with a unique setting_name key;
 * nontransactional engines cannot provide rollback or row-lock guarantees.
 *
 * @since 1.4.0
 */
class TemplateSettingsWriter
{
    /** Bind the same primary connection for snapshots, locks and writes, including prefixed CMS tables. @since 1.4.0 */
    public function __construct(private Connection $connection) {}

    /** Read exact nullable row values once from the primary; missing keys stay absent in the baseline. @since 1.4.0 */
    public function snapshot(array $keys, bool $lock = false): array
    {
        if ($keys === []) { return []; }
        $query = $this->connection->table('system_settings')->useWritePdo()->whereIn('setting_name', $keys)->orderBy('setting_name');
        if ($lock) { $query->lockForUpdate(); }
        return $query->pluck('setting_value', 'setting_name')->all();
    }

    /**
     * Recheck all edited keys before writes, then reject any late compare/insert failure atomically.
     *
     * Values are already allowlisted and de-seeded by the controller. Unrelated
     * keys are neither locked nor written. Bounded native transaction retries
     * reread the baseline; exhausted concurrency errors return a recoverable
     * conflict, while ordinary SQL failures retain their existing exception path.
     *
     * @param array<string,string> $changed User-edited keys only, in literal save spelling.
     * @param array<string,string> $versions Captured editor/key baselines.
     * @throws SettingsConflictException After rollback on stale state or a concurrent writer.
     * @since 1.4.0
     */
    public function save(array $changed, array $versions): void
    {
        if ($changed === []) { return; }
        if ($this->connection->transactionLevel() !== 0) { throw new \LogicException('Template saves must own their transaction.'); }
        try {
            $this->connection->transaction(function () use ($changed, $versions): void {
                $current = $this->snapshot(array_keys($changed), true);
                SettingsFormState::check('templates', $current, $changed, $versions);
                $ordered = $changed; ksort($ordered, SORT_STRING);
                foreach ($ordered as $key => $value) {
                    $query = $this->connection->table('system_settings')->where('setting_name', $key);
                    if (array_key_exists($key, $current)) {
                        $current[$key] === null ? $query->whereNull('setting_value') : $query->where('setting_value', $current[$key]);
                        if ($query->update(['setting_value' => $value]) !== 1) { throw new SettingsConflictException('Template row changed before update.'); }
                    } else {
                        // A plain insert preserves SQL errors; INSERT IGNORE could hide truncation/data failures.
                        if (!$query->insert(['setting_name' => $key, 'setting_value' => $value])) { throw new \RuntimeException('Cannot insert SEO template row.'); }
                    }
                }
            }, 3);
        } catch (UniqueConstraintViolationException $exception) {
            throw new SettingsConflictException('Template row was inserted concurrently.', 0, $exception);
        } catch (QueryException $exception) {
            $state = $exception->errorInfo[0] ?? null; $code = $exception->errorInfo[1] ?? null;
            $driver = $this->connection->getDriverName();
            if (in_array($state, ['40001', '40P01'], true)
                || ($driver === 'sqlite' && is_int($code) && in_array($code & 255, [5, 6], true))
                || ($driver === 'mysql' && in_array($code, [1205, 1213], true))) {
                throw new SettingsConflictException('Template transaction conflicted with another writer.', 0, $exception);
            }
            throw $exception;
        }
    }
}
