<?php namespace Seiger\sSeo\Support;

/** Build analytics inputs from the registered sites. @since 2.0.0 */
class AnalyticsSettingsForm
{
    /** Expand only the site keys supplied by the manager registry. @since 2.0.0 */
    public static function make(array $base, ?array $sites = null): array
    {
        $sites ??= self::sites();

        if ($sites === []) {
            return $base;
        }

        $base['sections'] = array_map(static function (array $site): array {
            $key = (string) $site['key'];
            $label = trim((string) ($site['site_name'] ?? '')) ?: $key;

            return [
                'key' => 'analytics-' . preg_replace('/[^a-zA-Z0-9_-]/', '-', $key),
                'label' => $label . ' (' . $key . ')',
                'icon' => 'chart-line',
                'span' => 12,
                'fields' => self::fields($key . '_'),
            ];
        }, $sites);

        return $base;
    }

    /** Load the same validated registry for display and persistence. @since 2.0.0 */
    public static function sites(): array
    {
        if (!function_exists('evo') || !evo()->getConfig('check_sMultisite', false)) {
            return [];
        }

        $sites = [];
        foreach (\Seiger\sMultisite\Models\sMultisite::all() as $site) {
            $sites[] = ['key' => $site->key, 'site_name' => (string) ($site->site_name ?? '')];
        }
        SettingsFormState::fields('analytics', array_column($sites, 'key'));

        return $sites;
    }

    protected static function fields(string $prefix = ''): array
    {
        $ga4Ids = ['nullable', 'string', 'max:500', 'regex:/^\s*(?:G-[A-Z0-9]+(?:\s*,\s*G-[A-Z0-9]+)*)?\s*$/i'];
        $gtmIds = ['nullable', 'string', 'max:500', 'regex:/^\s*(?:GTM-[A-Z0-9]+(?:\s*,\s*GTM-[A-Z0-9]+)*)?\s*$/i'];

        return [
            [
                'name' => $prefix . 'gtm_container_id',
                'label' => 'sSeo::global.gtm_container_id',
                'type' => 'text',
                'default' => '',
                'rules' => $gtmIds,
                'help' => 'sSeo::global.gtm_container_id_help',
                'hint' => 'sSeo::global.gtm_container_id_help',
            ],
            [
                'name' => $prefix . 'ga4_measurement_id',
                'label' => 'sSeo::global.ga4_measurement_id',
                'type' => 'text',
                'default' => '',
                'rules' => $ga4Ids,
                'help' => 'sSeo::global.ga4_measurement_id_help',
                'hint' => 'sSeo::global.ga4_measurement_id_help',
            ],
        ];
    }
}
