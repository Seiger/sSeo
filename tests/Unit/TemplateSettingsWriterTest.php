<?php

namespace Seiger\sSeo\Tests\Unit;

use Illuminate\Database\MySqlConnection;
use Illuminate\Database\QueryException;
use Illuminate\Database\SQLiteConnection;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Seiger\sSeo\Support\SettingsConflictException;
use Seiger\sSeo\Support\SettingsFormState as State;
use Seiger\sSeo\Support\TemplateSettings;
use Seiger\sSeo\Support\TemplateSettingsWriter;

if (!defined('EVO_SANITIZE_SEED')) { define('EVO_SANITIZE_SEED', '__sseo_fixture_seed__'); }

/** Verify actual prefixed SQLite transactions, primary snapshots and late compare/insert failures. @since 1.4.0 */
class TemplateSettingsWriterTest extends TestCase
{
    private const A = 'sseo_meta_description_document_base';
    private const B = 'sseo_meta_title_document_base';
    private SQLiteConnection $db;
    private TemplateSettingsWriter $writer;

    /** Create only a disposable memory table with the Core's primary-key/nullable-value contract. @since 1.4.0 */
    protected function setUp(): void
    {
        $this->db = new SQLiteConnection(new PDO('sqlite::memory:'), '', 'fixture_', ['driver' => 'sqlite']);
        $this->db->statement('CREATE TABLE fixture_system_settings (setting_name TEXT PRIMARY KEY, setting_value TEXT NULL)');
        $this->db->table('system_settings')->insert([['setting_name' => self::A, 'setting_value' => 'old A'], ['setting_name' => self::B, 'setting_value' => 'old B']]);
        $this->writer = new TemplateSettingsWriter($this->db);
    }

    /** Release the child-local PDO without any site connection. @since 1.4.0 */
    protected function tearDown(): void { $this->db->disconnect(); }

    /** All changed keys are checked before writes, including absence/deletion and byte-exact changes. @since 1.4.0 */
    #[DataProvider('storageChanges')]
    public function testStaleRowsRejectTheBatch(string $scenario): void
    {
        if ($scenario === 'insert') { $this->db->table('system_settings')->where('setting_name', self::B)->delete(); }
        $versions = $this->versions();
        if ($scenario === 'delete') { $this->db->table('system_settings')->where('setting_name', self::B)->delete(); }
        elseif ($scenario === 'insert') { $this->db->table('system_settings')->insert(['setting_name' => self::B, 'setting_value' => 'concurrent']); }
        else { $this->db->table('system_settings')->where('setting_name', self::B)->update(['setting_value' => $scenario === 'case' ? 'OLD B' : null]); }
        $before = $this->writer->snapshot([self::A, self::B]);
        try { $this->writer->save([self::A => 'new A', self::B => 'new B'], $versions); self::fail('Expected changed-row conflict.'); }
        catch (SettingsConflictException) { self::assertSame($before, $this->writer->snapshot([self::A, self::B])); }
        self::assertSame(0, $this->db->transactionLevel());
    }

    /** @return array<string,array{string}> Raw state includes case, null, deletion and a formerly absent row. @since 1.4.0 */
    public static function storageChanges(): array { return ['case' => ['case'], 'null' => ['null'], 'delete' => ['delete'], 'insert' => ['insert']]; }

    /** A fault between the locked snapshot and a later update/insert rolls back earlier changed rows. @since 1.4.0 */
    #[DataProvider('lateChanges')]
    public function testLateCasOrDuplicateRollsBack(string $scenario): void
    {
        if ($scenario === 'insert') { $this->db->table('system_settings')->where('setting_name', self::B)->delete(); }
        $versions = $this->versions(); $before = $this->writer->snapshot([self::A, self::B]); $injected = false;
        $this->db->beforeExecuting(static function (string $sql, array $bindings, SQLiteConnection $db) use ($scenario, &$injected): void {
            if (!$injected && in_array(self::B, $bindings, true) && str_starts_with($sql, $scenario === 'insert' ? 'insert' : 'update')) {
                $injected = true;
                // Statement-boundary fault injection is inside this transaction, not an external committed writer.
                $db->getPdo()->exec($scenario === 'insert'
                    ? "INSERT INTO fixture_system_settings VALUES ('" . self::B . "', 'late insert')"
                    : "UPDATE fixture_system_settings SET setting_value='late update' WHERE setting_name='" . self::B . "'");
            }
        });
        try { $this->writer->save([self::A => 'new A', self::B => 'new B'], $versions); self::fail('Expected late conflict.'); }
        catch (SettingsConflictException) { self::assertTrue($injected); }
        self::assertSame($before, $this->writer->snapshot([self::A, self::B])); self::assertSame(0, $this->db->transactionLevel());
    }

    /** @return array<string,array{string}> Both row-count CAS and unique-primary-key insert rejection. @since 1.4.0 */
    public static function lateChanges(): array { return ['update' => ['update'], 'insert' => ['insert']]; }

    /** No UPDATE IGNORE or data-error swallowing: a real later SQL failure rolls back the batch and propagates. @since 1.4.0 */
    public function testOrdinarySqlFailureRemainsVisible(): void
    {
        $versions = $this->versions();
        $this->db->unprepared("CREATE TRIGGER fail_save BEFORE UPDATE ON fixture_system_settings WHEN NEW.setting_name='" . self::B . "' BEGIN SELECT RAISE(ABORT, 'ordinary SQL failure'); END");
        try { $this->writer->save([self::A => 'new A', self::B => 'new B'], $versions); self::fail('Expected SQL failure.'); }
        catch (QueryException $exception) { self::assertStringContainsString('ordinary SQL failure', $exception->getMessage()); }
        self::assertSame('old A', $this->writer->snapshot([self::A])[self::A]); self::assertSame(0, $this->db->transactionLevel());
    }

    /** An explicit false insert result cannot commit earlier updates or masquerade as success. @since 1.4.0 */
    public function testFalseInsertRollsBackEarlierUpdates(): void
    {
        $db = new class(new PDO('sqlite::memory:'), '', '', ['driver' => 'sqlite']) extends SQLiteConnection {
            public bool $refuse = false;
            /** Refuse only a later insert; all setup, snapshot, update and rollback operations remain real. @since 1.4.0 */
            public function statement($query, $bindings = [])
            {
                return $this->refuse && str_starts_with($query, 'insert') ? false : parent::statement($query, $bindings);
            }
        };
        $db->statement('CREATE TABLE system_settings (setting_name TEXT PRIMARY KEY, setting_value TEXT)');
        $db->table('system_settings')->insert(['setting_name' => self::A, 'setting_value' => 'old A']);
        $writer = new TemplateSettingsWriter($db); $keys = [self::A, self::B];
        $versions = State::capture('templates', $writer->snapshot($keys), TemplateSettings::defaults($keys), $keys)['versions'];
        $db->refuse = true;
        try { $writer->save([self::A => 'new A', self::B => 'new B'], $versions); self::fail('False insert must abort.'); }
        catch (\RuntimeException $exception) { self::assertSame('Cannot insert SEO template row.', $exception->getMessage()); }
        self::assertSame([self::A => 'old A'], $writer->snapshot($keys)); self::assertSame(0, $db->transactionLevel()); $db->disconnect();
    }

    /** A snapshot must bypass a stale configured read PDO; it cannot manufacture an absent-row baseline from a replica. @since 1.4.0 */
    public function testSnapshotUsesPrimaryConnection(): void
    {
        $replica = new PDO('sqlite::memory:');
        $replica->exec('CREATE TABLE fixture_system_settings (setting_name TEXT PRIMARY KEY, setting_value TEXT)');
        $this->db->setReadPdo($replica);
        self::assertSame([self::A => 'old A'], $this->writer->snapshot([self::A]));
    }

    /** Exhausted native concurrency retries become a recoverable conflict after rollback, without changing stored values. @since 1.4.0 */
    #[DataProvider('sqliteContentionCodes')]
    public function testExhaustedBusyRetries(int $code): void
    {
        $versions = $this->versions(); $attempts = 0;
        $this->db->beforeExecuting(static function (string $query, array $bindings) use (&$attempts, $code): void {
            if (str_starts_with($query, 'update')) {
                $attempts++; $previous = new \PDOException('database is locked');
                $previous->errorInfo = ['HY000', $code, 'database is locked'];
                throw new QueryException('fixture', $query, $bindings, $previous);
            }
        });
        try { $this->writer->save([self::A => 'new A'], $versions); self::fail('Expected exhausted concurrency conflict.'); }
        catch (SettingsConflictException $exception) { self::assertInstanceOf(QueryException::class, $exception->getPrevious()); }
        self::assertSame(3, $attempts); self::assertSame(0, $this->db->transactionLevel());
        self::assertSame('old A', $this->writer->snapshot([self::A])[self::A]);
    }

    /** @return array<string,array{int}> Base busy/locked and extended busy-timeout codes retain recoverable drafts. @since 1.4.0 */
    public static function sqliteContentionCodes(): array { return ['busy' => [5], 'locked' => [6], 'extended timeout' => [773]]; }

    /** Empty updates perform no SQL; nested ownership is refused before publishing or escaping an uncommitted outer transaction. @since 1.4.0 */
    public function testNoOpAndTransactionOwnership(): void
    {
        $this->db->enableQueryLog(); $this->writer->save([], []); self::assertSame([], $this->db->getQueryLog());
        $this->db->beginTransaction();
        try { $this->writer->save([self::A => 'changed'], []); self::fail('Nested template save must not publish config effects early.'); }
        catch (\LogicException) { self::assertSame(1, $this->db->transactionLevel()); }
        finally { $this->db->rollBack(); }
        self::assertSame('old A', $this->writer->snapshot([self::A])[self::A]);
    }

    /** Compile the native MySQL locking clause without a MySQL server or SQL execution. @since 1.4.0 */
    public function testMysqlLockCompilation(): void
    {
        $db = new MySqlConnection(new PDO('sqlite::memory:'), '', 'cms_');
        $queries = $db->pretend(static fn() => (new TemplateSettingsWriter($db))->snapshot([self::A, self::B], true));
        self::assertCount(1, $queries); self::assertStringContainsString('`cms_system_settings`', $queries[0]['query']);
        self::assertStringEndsWith('for update', $queries[0]['query']);
        self::assertSame([self::A, self::B], $queries[0]['bindings']); $db->disconnect();
    }

    /** Capture versions from the same real snapshot used by the writer's read contract. @since 1.4.0 */
    private function versions(): array
    {
        return State::capture('templates', $this->writer->snapshot([self::A, self::B]), TemplateSettings::defaults([self::A, self::B]), [self::A, self::B])['versions'];
    }
}
