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
use Seiger\sSeo\Support\SeoRedirectAccess;

/**
 * Verify new redirect grants and rollback in disposable, prefixed ACL tables.
 *
 * The production data migration runs only against SQLite in memory. No CMS
 * migration runner, site database, real role or persistent session is used.
 *
 * @since 1.4.0
 */
class SeoRedirectPermissionMigrationTest extends TestCase
{
    private SQLiteConnection $connection;
    private array $previous;

    /**
     * Copy the existing CMS ACL table shapes into memory, with two sample roles.
     *
     * @since 1.4.0
     */
    protected function setUp(): void
    {
        $this->previous = [DB::getFacadeRoot(), Schema::getFacadeRoot()];
        $this->connection = new SQLiteConnection(new PDO('sqlite::memory:'), '', 'redirect_acl_');
        DB::swap($this->connection);
        Schema::swap($this->connection->getSchemaBuilder());
        Schema::create('permissions_groups', static function (Blueprint $table): void {
            $table->increments('id'); $table->string('name'); $table->string('lang_key')->default(''); $table->timestamps();
        });
        Schema::create('permissions', static function (Blueprint $table): void {
            $table->increments('id'); $table->string('key'); $table->string('name');
            $table->string('lang_key')->default(''); $table->integer('group_id')->nullable();
            $table->integer('disabled')->nullable(); $table->timestamps();
        });
        Schema::create('role_permissions', static function (Blueprint $table): void {
            $table->increments('id'); $table->integer('role_id'); $table->string('permission'); $table->timestamps();
        });
        Schema::create('user_roles', static function (Blueprint $table): void {
            $table->increments('id'); $table->string('name');
        });
        DB::table('user_roles')->insert([['id' => 1, 'name' => 'Administrator'], ['id' => 2, 'name' => 'Editor']]);
    }

    /**
     * Disconnect the fixture and restore the facade roots even after exceptions.
     *
     * @since 1.4.0
     */
    protected function tearDown(): void
    {
        $this->connection->disconnect();
        DB::swap($this->previous[0]);
        Schema::swap($this->previous[1]);
    }

    /**
     * Only administrator role 1 receives the first grant; file/template/global-settings/CMS settings rights stay independent.
     *
     * @since 1.4.0
     */
    public function testInitialRegistrationAndRollbackPreserveOtherRights(): void
    {
        $group = DB::table('permissions_groups')->insertGetId(['name' => 'Seiger packages', 'lang_key' => 'custom']);
        DB::table('permissions')->insert([
            ['key' => 'sseo.manage_files', 'name' => 'Files', 'group_id' => $group],
            ['key' => 'sseo.manage_templates', 'name' => 'Templates', 'group_id' => $group],
            ['key' => 'sseo.manage_settings', 'name' => 'Settings', 'group_id' => $group],
        ]);
        DB::table('role_permissions')->insert([
            ['role_id' => 2, 'permission' => 'settings'], ['role_id' => 2, 'permission' => 'sseo.manage_files'],
            ['role_id' => 2, 'permission' => 'sseo.manage_templates'],
            ['role_id' => 2, 'permission' => 'sseo.manage_settings'],
        ]);
        $migration = $this->migration();
        $migration->up();
        $migration->up();
        $this->assertSame(1, DB::table('permissions')->where('key', SeoRedirectAccess::PERMISSION)->count());
        $this->assertSame(0, DB::table('permissions')->where('key', SeoRedirectAccess::PERMISSION)->value('disabled'));
        $this->assertSame([1], DB::table('role_permissions')->where('permission', SeoRedirectAccess::PERMISSION)->pluck('role_id')->all());
        $this->assertSame(4, DB::table('role_permissions')->where('role_id', 2)->count());
        DB::table('role_permissions')->insert(['role_id' => 2, 'permission' => SeoRedirectAccess::PERMISSION]);
        $migration->down();
        $migration->down();
        $this->assertSame(['sseo.manage_files', 'sseo.manage_templates', 'sseo.manage_settings'], DB::table('permissions')->pluck('key')->all());
        $this->assertSame(['settings', 'sseo.manage_files', 'sseo.manage_templates', 'sseo.manage_settings'], DB::table('role_permissions')->pluck('permission')->all());
        $this->assertSame(1, DB::table('permissions_groups')->count());
        $this->assertSame('custom', DB::table('permissions_groups')->value('lang_key'));
    }

    /**
     * Re-running registration never regrants a revoked permission or changes its label.
     *
     * @since 1.4.0
     */
    public function testRerunPreservesRevocationsAndCustomMetadata(): void
    {
        $migration = $this->migration();
        $migration->up();
        DB::table('permissions')->where('key', SeoRedirectAccess::PERMISSION)->update(['name' => 'Custom redirect label']);
        DB::table('role_permissions')->where('permission', SeoRedirectAccess::PERMISSION)->delete();
        DB::table('role_permissions')->insert(['role_id' => 2, 'permission' => SeoRedirectAccess::PERMISSION]);
        $migration->up();
        $this->assertSame('Custom redirect label', DB::table('permissions')->where('key', SeoRedirectAccess::PERMISSION)->value('name'));
        $this->assertSame([2], DB::table('role_permissions')->where('permission', SeoRedirectAccess::PERMISSION)->pluck('role_id')->all());
    }

    /**
     * A missing standard administrator cannot create a dangling role assignment.
     *
     * @since 1.4.0
     */
    public function testNoAdministratorRoleCreatesNoGrant(): void
    {
        DB::table('user_roles')->where('id', 1)->delete();
        $this->migration()->up();
        $this->assertSame(1, DB::table('permissions')->count());
        $this->assertSame(0, DB::table('role_permissions')->count());
    }

    /**
     * A rejected final grant rolls back both the new permission and shared-group insert.
     *
     * @since 1.4.0
     */
    public function testFailedGrantRollsBackRegistryChanges(): void
    {
        $this->connection->unprepared("CREATE TRIGGER reject_redirect_grant BEFORE INSERT ON redirect_acl_role_permissions "
            . "WHEN NEW.permission = 'sseo.manage_redirects' BEGIN SELECT RAISE(ABORT, 'fixture grant failure'); END");
        try {
            $this->migration()->up();
            $this->fail('A rejected grant was silently ignored.');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('fixture grant failure', $exception->getMessage());
        }
        foreach (['permissions_groups', 'permissions', 'role_permissions'] as $table) {
            $this->assertSame(0, DB::table($table)->count());
        }
    }

    /**
     * Incomplete CMS schema must fail before any registry mutation.
     *
     * @param string $table Required ACL table omitted from this fixture.
     * @since 1.4.0
     */
    #[DataProvider('requiredTables')]
    public function testMissingSchemaFailsBeforeMutation(string $table): void
    {
        Schema::drop($table);
        try {
            $this->migration()->up();
            $this->fail('Missing ACL schema was accepted.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString($table, $exception->getMessage());
        }
        foreach (array_diff(['permissions_groups', 'permissions', 'role_permissions'], [$table]) as $remaining) {
            $this->assertSame(0, DB::table($remaining)->count());
        }
    }

    /**
     * Enumerate the existing CMS ACL registry tables required by the migration.
     *
     * @return array<array{string}> Missing-table cases.
     * @since 1.4.0
     */
    public static function requiredTables(): array
    {
        return [['permissions_groups'], ['permissions'], ['role_permissions'], ['user_roles']];
    }

    /**
     * Load only the production data migration, without a CMS migration runner.
     *
     * @return Migration Isolated migration instance.
     * @since 1.4.0
     */
    private function migration(): Migration
    {
        return require dirname(__DIR__, 2) . '/database/migrations/2026_12_17_000003_add_sseo_redirect_permission.php';
    }
}
