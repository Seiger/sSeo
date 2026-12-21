<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Register the four independent sSeo manager permissions in one transaction.
 *
 * @since 2.0.0
 */
return new class extends Migration {
    private const PERMISSIONS = [
        'sseo.manage_files' => [
            'name' => 'sSeo: manage robots.txt for all sites',
            'legacy' => '2026_12_17_000000_add_sseo_file_permission',
        ],
        'sseo.manage_templates' => [
            'name' => 'sSeo: manage global SEO templates',
            'legacy' => '2026_12_17_000001_add_sseo_template_permission',
        ],
        'sseo.manage_settings' => [
            'name' => 'sSeo: manage settings and analytics',
            'legacy' => '2026_12_17_000002_add_sseo_settings_permission',
        ],
        'sseo.manage_redirects' => [
            'name' => 'sSeo: manage redirects',
            'legacy' => '2026_12_17_000003_add_sseo_redirect_permission',
        ],
    ];

    /**
     * Grant only newly registered permissions to the standard administrator role.
     * Keep existing labels, disabled flags, assignments and revocations intact.
     *
     * @since 2.0.0
     */
    public function up(): void
    {
        foreach (['permissions_groups', 'permissions', 'role_permissions', 'user_roles'] as $table) {
            if (!Schema::hasTable($table)) {
                throw new RuntimeException('sSeo permissions require the CMS ACL table: ' . $table);
            }
        }

        DB::transaction(static function (): void {
            $registered = DB::table('permissions')->whereIn('key', array_keys(self::PERMISSIONS))->pluck('key');
            $missing = array_diff_key(self::PERMISSIONS, array_flip($registered->all()));
            if ($missing === []) {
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

            $permissions = [];
            foreach ($missing as $key => $definition) {
                $permissions[] = [
                    'key' => $key,
                    'name' => $definition['name'],
                    'lang_key' => '',
                    'group_id' => $groupId,
                    'disabled' => 0,
                    'created_at' => $timestamp,
                    'updated_at' => $timestamp,
                ];
            }
            DB::table('permissions')->insert($permissions);

            if (!DB::table('user_roles')->where('id', 1)->exists()) {
                return;
            }

            $assigned = DB::table('role_permissions')->where('role_id', 1)
                ->whereIn('permission', array_keys($missing))->pluck('permission');
            $grants = [];
            foreach (array_diff(array_keys($missing), $assigned->all()) as $key) {
                $grants[] = [
                    'role_id' => 1,
                    'permission' => $key,
                    'created_at' => $timestamp,
                    'updated_at' => $timestamp,
                ];
            }
            if ($grants !== []) {
                DB::table('role_permissions')->insert($grants);
            }
        });
    }

    /**
     * Keep permissions owned by recorded 1.x migrations and the shared Seiger group.
     * Remove grants before deleting the remaining sSeo permission rows.
     *
     * @since 2.0.0
     */
    public function down(): void
    {
        $app = DB::getFacadeApplication();
        $ran = $app?->bound('migration.repository') ? $app->make('migration.repository')->getRan() : [];
        $keys = array_keys(array_filter(self::PERMISSIONS, static fn (array $definition): bool =>
            !in_array($definition['legacy'], $ran, true)
        ));

        if ($keys === []) {
            return;
        }

        DB::transaction(static function () use ($keys): void {
            if (Schema::hasTable('role_permissions')) {
                DB::table('role_permissions')->whereIn('permission', $keys)->delete();
            }
            if (Schema::hasTable('permissions')) {
                DB::table('permissions')->whereIn('key', $keys)->delete();
            }
        });
    }
};
