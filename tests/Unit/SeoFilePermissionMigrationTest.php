<?php

namespace Seiger\sSeo\Tests\Unit;

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Seiger\sSeo\Support\SeoFileAccess;

/**
 * Exercise permission registration against disposable SQLite memory tables only.
 *
 * The CMS and migration runner are not started. Each test swaps and restores the
 * DB/Schema facades, so no configured database or real role is accessed.
 *
 * @since 1.4.0
 */
class SeoFilePermissionMigrationTest extends TestCase
{
    private SQLiteConnection $connection;
    private mixed $previousDb;
    private mixed $previousSchema;

    /**
     * Provide a prefixed in-memory copy of the four existing CMS ACL tables.
     *
     * @since 1.4.0
     */
    protected function setUp(): void
    {
        $this->previousDb = DB::getFacadeRoot();
        $this->previousSchema = Schema::getFacadeRoot();
        $this->connection = new SQLiteConnection(new PDO('sqlite::memory:'), '', 'sseo_test_');
        DB::swap($this->connection);
        Schema::swap($this->connection->getSchemaBuilder());

        Schema::create('permissions_groups', static function (Blueprint $table): void {
            $table->increments('id');
            $table->string('name');
            $table->string('lang_key')->default('');
            $table->timestamps();
        });
        Schema::create('permissions', static function (Blueprint $table): void {
            $table->increments('id');
            $table->string('name');
            $table->string('key');
            $table->string('lang_key')->default('');
            $table->integer('group_id')->nullable();
            $table->integer('disabled')->nullable();
            $table->timestamps();
        });
        Schema::create('role_permissions', static function (Blueprint $table): void {
            $table->increments('id');
            $table->integer('role_id');
            $table->string('permission');
            $table->timestamps();
        });
        Schema::create('user_roles', static function (Blueprint $table): void {
            $table->increments('id');
            $table->string('name');
        });
        DB::table('user_roles')->insert([['id' => 1, 'name' => 'Administrator'], ['id' => 2, 'name' => 'Editor']]);
    }

    /**
     * Drop the memory connection and restore the previous facade state.
     *
     * @since 1.4.0
     */
    protected function tearDown(): void
    {
        $this->connection->disconnect();
        DB::swap($this->previousDb);
        Schema::swap($this->previousSchema);
    }

    /**
     * A fresh install grants only the standard admin, never settings/file roles.
     *
     * @since 1.4.0
     */
    public function testRegistrationAndInitialGrantAreIdempotent(): void
    {
        DB::table('role_permissions')->insert([
            ['role_id' => 2, 'permission' => 'settings'],
            ['role_id' => 2, 'permission' => 'file_manager'],
        ]);
        $migration = $this->migration();
        $migration->up();
        $migration->up();

        $this->assertSame(1, DB::table('permissions_groups')->count());
        $this->assertSame(1, DB::table('permissions')->where('key', SeoFileAccess::PERMISSION)->count());
        $this->assertSame(0, DB::table('permissions')->where('key', SeoFileAccess::PERMISSION)->value('disabled'));
        $this->assertSame([1], DB::table('role_permissions')->where('permission', SeoFileAccess::PERMISSION)->pluck('role_id')->all());
        $this->assertSame(2, DB::table('role_permissions')->where('role_id', 2)->count());
    }

    /**
     * Re-running registration must preserve edited metadata and revoked grants.
     *
     * @since 1.4.0
     */
    public function testRerunDoesNotRegrantOrOverwriteAnExistingPermission(): void
    {
        $migration = $this->migration();
        $migration->up();
        DB::table('permissions')->where('key', SeoFileAccess::PERMISSION)->update(['name' => 'Custom label']);
        DB::table('role_permissions')->where('permission', SeoFileAccess::PERMISSION)->delete();
        DB::table('role_permissions')->insert(['role_id' => 2, 'permission' => SeoFileAccess::PERMISSION]);
        $migration->up();

        $this->assertSame('Custom label', DB::table('permissions')->where('key', SeoFileAccess::PERMISSION)->value('name'));
        $this->assertSame([2], DB::table('role_permissions')->where('permission', SeoFileAccess::PERMISSION)->pluck('role_id')->all());
    }

    /**
     * Missing standard role 1 must not create a dangling administrator grant.
     *
     * @since 1.4.0
     */
    public function testRegistrationWithoutAdministratorRoleCreatesNoGrant(): void
    {
        DB::table('user_roles')->where('id', 1)->delete();
        $this->migration()->up();

        $this->assertSame(1, DB::table('permissions')->count());
        $this->assertSame(0, DB::table('role_permissions')->count());
    }

    /**
     * A failed administrator grant must leave no partial registry installation.
     *
     * A memory-only SQLite trigger rejects the last insert after group and
     * permission creation, exercising the production transaction rollback.
     *
     * @since 1.4.0
     */
    public function testFailedGrantRollsBackPermissionAndGroup(): void
    {
        $this->connection->unprepared(
            "CREATE TRIGGER reject_sseo_grant BEFORE INSERT ON sseo_test_role_permissions "
            . "WHEN NEW.permission = 'sseo.manage_files' "
            . "BEGIN SELECT RAISE(ABORT, 'fixture grant failure'); END"
        );

        try {
            $this->migration()->up();
            $this->fail('The failing grant did not abort registration.');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('fixture grant failure', $exception->getMessage());
        }

        $this->assertSame(0, DB::table('permissions_groups')->count());
        $this->assertSame(0, DB::table('permissions')->count());
        $this->assertSame(0, DB::table('role_permissions')->count());
        $this->assertSame(2, DB::table('user_roles')->count());
    }

    /**
     * Rollback removes only this key and keeps the shared group and other grants.
     *
     * @since 1.4.0
     */
    public function testRollbackPreservesSharedPermissionData(): void
    {
        $group = DB::table('permissions_groups')->insertGetId(['name' => 'Seiger packages', 'lang_key' => 'custom']);
        DB::table('permissions')->insert(['key' => 'other.permission', 'name' => 'Other', 'group_id' => $group]);
        DB::table('role_permissions')->insert(['role_id' => 2, 'permission' => 'other.permission']);
        $migration = $this->migration();
        $migration->up();
        DB::table('role_permissions')->insert(['role_id' => 2, 'permission' => SeoFileAccess::PERMISSION]);
        $migration->down();
        $migration->down();

        $this->assertSame(['other.permission'], DB::table('permissions')->pluck('key')->all());
        $this->assertSame(['other.permission'], DB::table('role_permissions')->pluck('permission')->all());
        $this->assertSame('custom', DB::table('permissions_groups')->where('id', $group)->value('lang_key'));
        $this->assertSame(1, DB::table('permissions_groups')->count());
    }

    /**
     * Do not report installation success when a required ACL table is absent.
     *
     * @param string $table Required CMS table deliberately omitted from the fixture.
     * @since 1.4.0
     */
    #[DataProvider('requiredTables')]
    public function testMissingAclSchemaFailsBeforeMutation(string $table): void
    {
        Schema::drop($table);
        try {
            $this->migration()->up();
            $this->fail('Missing CMS ACL schema was silently accepted.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString($table, $exception->getMessage());
        }
        if ($table !== 'permissions_groups') {
            $this->assertSame(0, DB::table('permissions_groups')->count());
        }
        if ($table !== 'permissions') {
            $this->assertSame(0, DB::table('permissions')->count());
        }
    }

    /**
     * Cover every table required by permission registration.
     *
     * @return array<string, array{string}>
     * @since 1.4.0
     */
    public static function requiredTables(): array
    {
        return array_combine(
            ['groups', 'permissions', 'grants', 'roles'],
            array_map(static fn (string $table): array => [$table], ['permissions_groups', 'permissions', 'role_permissions', 'user_roles'])
        );
    }

    /**
     * Load the production data migration without invoking an application runner.
     *
     * @return Migration New migration instance for this memory-only test.
     * @since 1.4.0
     */
    private function migration(): Migration
    {
        return require dirname(__DIR__, 2) . '/database/migrations/2026_12_17_000000_add_sseo_file_permission.php';
    }
}
