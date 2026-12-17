<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Register global SEO file management in the existing CMS permission registry.
 *
 * Only standard administrator role 1 receives an initial grant. Other roles need
 * explicit assignment; existing registrations and grants are preserved on reruns.
 *
 * @since 1.4.0
 */
return new class extends Migration {
    private const PERMISSION = 'sseo.manage_files';

    /**
     * Install one optional permission and its initial administrator grant atomically.
     *
     * Uses existing ACL tables only. Missing CMS schema fails the migration rather
     * than recording a successful install without the required capability.
     *
     * @return void
     * @since 1.4.0
     */
    public function up(): void
    {
        foreach (['permissions_groups', 'permissions', 'role_permissions', 'user_roles'] as $table) {
            if (!Schema::hasTable($table)) {
                throw new RuntimeException('sSeo file permissions require the CMS ACL table: ' . $table);
            }
        }

        DB::transaction(static function (): void {
            if (DB::table('permissions')->where('key', self::PERMISSION)->exists()) {
                return;
            }

            $timestamp = date('Y-m-d H:i:s');
            $groupId = DB::table('permissions_groups')->where('name', 'Seiger packages')->value('id');
            if ($groupId === null) {
                $groupId = DB::table('permissions_groups')->insertGetId([
                    'name' => 'Seiger packages',
                    'lang_key' => 'seiger_packages',
                    'created_at' => $timestamp,
                    'updated_at' => $timestamp,
                ]);
            }

            DB::table('permissions')->insert([
                'key' => self::PERMISSION,
                'name' => 'sSeo: manage robots.txt and llms.txt for all sites',
                'lang_key' => '',
                'group_id' => $groupId,
                'disabled' => 0,
                'created_at' => $timestamp,
                'updated_at' => $timestamp,
            ]);

            if (DB::table('user_roles')->where('id', 1)->exists()
                && !DB::table('role_permissions')->where('role_id', 1)->where('permission', self::PERMISSION)->exists()) {
                DB::table('role_permissions')->insert([
                    'role_id' => 1,
                    'permission' => self::PERMISSION,
                    'created_at' => $timestamp,
                    'updated_at' => $timestamp,
                ]);
            }
        });
    }

    /**
     * Remove this capability and its grants, preserving the shared permission group.
     *
     * Other Seiger permissions and role assignments are never removed. Rolling
     * back requires a later reinstall and explicit reassignment of non-admin grants.
     *
     * @return void
     * @since 1.4.0
     */
    public function down(): void
    {
        DB::transaction(static function (): void {
            if (Schema::hasTable('role_permissions')) {
                DB::table('role_permissions')->where('permission', self::PERMISSION)->delete();
            }
            if (Schema::hasTable('permissions')) {
                DB::table('permissions')->where('key', self::PERMISSION)->delete();
            }
        });
    }
};
