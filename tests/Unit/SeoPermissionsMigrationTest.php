<?php

namespace Seiger\sSeo\Tests\Unit;

use Illuminate\Container\Container;
use Illuminate\Database\ConnectionResolver;
use Illuminate\Database\Migrations\DatabaseMigrationRepository;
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
use Seiger\sSeo\Support\SeoRedirectAccess;
use Seiger\sSeo\Support\SeoSettingsAccess;
use Seiger\sSeo\Support\SeoTemplateAccess;

/**
 * Exercise permission registration against disposable SQLite memory tables only.
 *
 * The CMS and migration runner are not started. Each test swaps and restores the
 * DB/Schema facades, so no configured database or real role is accessed.
 *
 * @since 2.0.0
 */
final class SeoPermissionsMigrationTest extends TestCase
{
    private const KEYS = [
        SeoFileAccess::PERMISSION,
        SeoRedirectAccess::PERMISSION,
        SeoSettingsAccess::PERMISSION,
        SeoTemplateAccess::PERMISSION,
    ];

    private SQLiteConnection $connection;
    private mixed $previousDb;
    private mixed $previousSchema;

    /**
     * Provide a prefixed in-memory copy of the four existing CMS ACL tables.
     *
     * @since 2.0.0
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
     * @since 2.0.0
     */
    protected function tearDown(): void
    {
        $this->connection->disconnect();
        DB::swap($this->previousDb);
        Schema::swap($this->previousSchema);
    }

    /** Install all four keys once and leave existing editor permissions alone. @since 2.0.0 */
    public function testRegistrationAndInitialGrantsAreIdempotent(): void
    {
        DB::table('role_permissions')->insert([
            ['role_id' => 2, 'permission' => 'settings'],
            ['role_id' => 2, 'permission' => 'file_manager'],
        ]);
        $migration = $this->migration();
        $migration->up();
        $migration->up();

        $group = DB::table('permissions_groups')->sole();
        self::assertSame('Seiger packages', $group->name);
        self::assertSame('seiger_packages', $group->lang_key);
        self::assertSame(self::KEYS, DB::table('permissions')->orderBy('key')->pluck('key')->all());
        self::assertSame(4, DB::table('permissions')->where('group_id', $group->id)->where('disabled', 0)->count());
        self::assertSame(self::KEYS, DB::table('role_permissions')->where('role_id', 1)->orderBy('permission')->pluck('permission')->all());
        self::assertSame(['file_manager', 'settings'], DB::table('role_permissions')->where('role_id', 2)->orderBy('permission')->pluck('permission')->all());
    }

    /** An existing key must not stop installation of the missing keys or regain revoked grants. @since 2.0.0 */
    public function testPartialRegistrationPreservesCustomMetadataAndAssignments(): void
    {
        $group = DB::table('permissions_groups')->insertGetId(['name' => 'Seiger packages', 'lang_key' => 'custom']);
        DB::table('permissions')->insert([
            'key' => SeoFileAccess::PERMISSION, 'name' => 'Custom label', 'group_id' => $group, 'disabled' => 1,
        ]);
        DB::table('role_permissions')->insert([
            ['role_id' => 2, 'permission' => SeoFileAccess::PERMISSION],
            ['role_id' => 1, 'permission' => SeoSettingsAccess::PERMISSION],
        ]);

        $this->migration()->up();
        self::assertSame(4, DB::table('permissions')->where('group_id', $group)->count());
        self::assertSame('custom', DB::table('permissions_groups')->sole()->lang_key);
        $file = DB::table('permissions')->where('key', SeoFileAccess::PERMISSION)->sole();
        self::assertSame('Custom label', $file->name);
        self::assertSame(1, $file->disabled);
        self::assertSame(array_slice(self::KEYS, 1), DB::table('role_permissions')->where('role_id', 1)->orderBy('permission')->pluck('permission')->all());
        self::assertSame([SeoFileAccess::PERMISSION], DB::table('role_permissions')->where('role_id', 2)->pluck('permission')->all());

        DB::table('role_permissions')->where('role_id', 1)->delete();
        $this->migration()->up();
        self::assertSame([SeoFileAccess::PERMISSION], DB::table('role_permissions')->pluck('permission')->all());
    }

    /** A site without role 1 must not receive dangling grants. @since 2.0.0 */
    public function testRegistrationWithoutAdministratorRoleCreatesNoGrants(): void
    {
        DB::table('user_roles')->where('id', 1)->delete();
        $this->migration()->up();

        self::assertSame(4, DB::table('permissions')->count());
        self::assertSame(0, DB::table('role_permissions')->count());
    }

    /** Reject a grant during installation and verify the whole set rolls back. @since 2.0.0 */
    public function testFailedGrantRollsBackAllPermissionsAndGroup(): void
    {
        $this->connection->unprepared(
            "CREATE TRIGGER reject_sseo_grant BEFORE INSERT ON sseo_test_role_permissions "
            . "WHEN NEW.permission = 'sseo.manage_redirects' "
            . "BEGIN SELECT RAISE(ABORT, 'fixture grant failure'); END"
        );

        try {
            $this->migration()->up();
            self::fail('The failing grant did not abort registration.');
        } catch (QueryException $exception) {
            self::assertStringContainsString('fixture grant failure', $exception->getMessage());
        }

        self::assertSame(0, DB::table('permissions_groups')->count());
        self::assertSame(0, DB::table('permissions')->count());
        self::assertSame(0, DB::table('role_permissions')->count());
        self::assertSame(2, DB::table('user_roles')->count());
    }

    /** Rollback must preserve the shared group and unrelated roles and permissions. @since 2.0.0 */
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

        self::assertSame(['other.permission'], DB::table('permissions')->pluck('key')->all());
        self::assertSame(['other.permission'], DB::table('role_permissions')->pluck('permission')->all());
        self::assertSame('custom', DB::table('permissions_groups')->sole()->lang_key);
    }

    /** A rollback after upgrading from 1.x must retain the previous migration's permissions and grants. @since 2.0.0 */
    public function testRollbackRespectsTheLegacyMigrationLog(): void
    {
        $resolver = new ConnectionResolver(['test' => $this->connection]);
        $resolver->setDefaultConnection('test');
        $history = new DatabaseMigrationRepository($resolver, 'migrations');
        $history->createRepository();
        $history->log('2026_12_17_000001_add_sseo_template_permission', 1);
        $history->log('2026_12_17_000002_add_sseo_settings_permission', 1);
        $app = new Container();
        $app->instance('migration.repository', $history);
        $previous = DB::getFacadeApplication();
        DB::setFacadeApplication($app);
        try {
            DB::table('permissions')->insert([
                ['key' => SeoTemplateAccess::PERMISSION, 'name' => 'Templates'],
                ['key' => SeoSettingsAccess::PERMISSION, 'name' => 'Settings'],
            ]);
            DB::table('role_permissions')->insert(['role_id' => 2, 'permission' => SeoSettingsAccess::PERMISSION]);
            $this->migration()->up();
            self::assertSame(4, DB::table('permissions')->count());
            $this->migration()->down();
            self::assertSame([SeoSettingsAccess::PERMISSION, SeoTemplateAccess::PERMISSION], DB::table('permissions')->orderBy('key')->pluck('key')->all());
            self::assertSame(2, DB::table('role_permissions')->sole()->role_id);
            self::assertSame(SeoSettingsAccess::PERMISSION, DB::table('role_permissions')->sole()->permission);
        } finally {
            DB::setFacadeApplication($previous);
        }
    }

    /**
     * Do not report installation success when a required ACL table is absent.
     *
     * @param string $table Required CMS table deliberately omitted from the fixture.
     * @since 2.0.0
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
     * @since 2.0.0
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
     * @since 2.0.0
     */
    private function migration(): Migration
    {
        return require dirname(__DIR__, 2) . '/database/migrations/2026_12_17_000000_add_sseo_permissions.php';
    }
}
