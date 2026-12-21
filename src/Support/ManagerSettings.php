<?php namespace Seiger\sSeo\Support;

use InvalidArgumentException;

/**
 * Share one versioned settings file between the combined Evo UI form and manager POST routes.
 *
 * @since 2.0.0
 */
final class ManagerSettings
{
    private const FILE = 'custom/config/seiger/settings/sSeo.php';

    /** Read displayed values and their per-field versions from the same file. @since 2.0.0 */
    public function snapshot(array $sites): array
    {
        ManagerAccess::requireTab('configure');
        $current = (new SettingsFileWriter())->snapshot(EVO_CORE_PATH . self::FILE);
        $defaults = require dirname(__DIR__, 2) . '/config/sSeoSettings.php';
        $state = ['input' => [], 'versions' => []];
        foreach (['configure', 'analytics'] as $editor) {
            $fields = SettingsFormState::fields($editor, $sites);
            $part = SettingsFormState::capture($editor, $current, $defaults, $fields);
            $state['input'] += $part['input'];
            $state['versions'] += $part['versions'];
        }
        return $state;
    }

    /**
     * Validate both sections before acquiring the file lock. Check only edited keys under the lock.
     *
     * @param string $scope Either a single POST editor or the combined Livewire form.
     * @since 2.0.0
     */
    public function save(array $data, mixed $versions, string $scope = 'combined'): void
    {
        ManagerAccess::requireWrite('configure');
        $sites = $scope === 'configure' ? [] : array_column(AnalyticsSettingsForm::sites(), 'key');
        $editors = match ($scope) {
            'combined' => ['configure', 'analytics'],
            'configure', 'analytics' => [$scope],
            default => throw new InvalidArgumentException('Unknown settings editor.'),
        };
        $changed = [];
        $remaining = $data;
        foreach ($editors as $editor) {
            $fields = SettingsFormState::fields($editor, $sites);
            $input = array_intersect_key($data, array_flip($fields));
            $remaining = array_diff_key($remaining, $input);
            if ($input === []) {
                continue;
            }
            if ($editor === 'configure') {
                $updates = ConfigureSettings::validate($input);
            } else {
                $parsed = AnalyticsSettings::validate($input, $sites);
                if ($parsed['invalid'] !== []) {
                    throw new InvalidArgumentException('Invalid analytics IDs.');
                }
                $updates = $parsed['updates'];
            }
            $changed[$editor] = SettingsFormState::changes($editor, $updates, $versions);
        }
        if (!$data || $remaining !== []) {
            throw new InvalidArgumentException('Unexpected settings fields.');
        }
        if (!array_filter($changed)) {
            return;
        }

        (new SettingsFileWriter())->update(EVO_CORE_PATH . self::FILE, function (array $current) use ($changed, $versions): string {
            foreach ($changed as $editor => $updates) {
                SettingsFormState::check($editor, $current, $updates, $versions);
                $current = array_replace($current, $updates);
            }
            return $this->dumpSettingsPhp($this->orderSettings($current));
        }, evo()->getConfig('new_folder_permissions', '0755'));
        evo()->clearCache('full');
    }

    /**
     * Retain the established config ordering, including unknown server-owned keys.
     *
     * @param array<string, mixed> $settings Merged settings read under the writer lock.
     * @return array<string, mixed> Preferred editor keys followed by sorted custom keys.
     * @since 1.4.0
     */
    protected function orderSettings(array $settings): array
    {
        $preferred = [
            'meta_tags_mode',
            'manage_www',
            'paginates_get',
            'noindex_get',
            'redirects_enabled',
            'redirect_skip_prefixes',
            'redirect_preserve_prefixes',
            'generate_sitemap',
            'product_attribute_aliases',
            'gtm_container_id',
            'ga4_measurement_id',
        ];

        $ordered = [];
        foreach ($preferred as $key) {
            if (array_key_exists($key, $settings)) {
                $ordered[$key] = $settings[$key];
                unset($settings[$key]);
            }
        }
        if (!empty($settings)) {
            ksort($settings);
            foreach ($settings as $k => $v) {
                $ordered[$k] = $v;
            }
        }

        return $ordered;
    }

    /**
     * @param array<string, mixed> $settings
     */
    protected function dumpSettingsPhp(array $settings): string
    {
        $out = "<?php return [\n";
        foreach ($settings as $key => $value) {
            $out .= "\t" . $this->dumpString((string)$key) . ' => ' . $this->dumpValue($value, 1) . ",\n";
        }
        $out .= "];\n";
        return $out;
    }

    /** Serialize a scalar or list as literal PHP. @since 2.0.0 */
    protected function dumpValue(mixed $value, int $indent): string
    {
        if (is_array($value)) {
            return $this->dumpArray($value, $indent);
        }
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if (is_int($value) || is_float($value)) {
            return (string)$value;
        }
        if ($value === null) {
            return 'null';
        }
        return $this->dumpString((string)$value);
    }

    /** Preserve nested settings and associative keys. @since 2.0.0 */
    protected function dumpArray(array $value, int $indent): string
    {
        $pad = str_repeat("\t", $indent);
        $padInner = str_repeat("\t", $indent + 1);

        if ($value === []) {
            return '[]';
        }

        $isAssoc = array_keys($value) !== range(0, count($value) - 1);
        $out = "[\n";
        foreach ($value as $k => $v) {
            $out .= $padInner;
            if ($isAssoc) {
                $out .= $this->dumpString((string)$k) . ' => ';
            }
            $out .= $this->dumpValue($v, $indent + 1) . ",\n";
        }
        $out .= $pad . ']';
        return $out;
    }

    /**
     * Encode a literal string for the generated PHP settings array.
     *
     * Used for setting names, nested array keys, and string values. Dollar signs
     * must stay literal when the double-quoted PHP string is later required.
     *
     * @param string $value Unencoded configuration data.
     * @return string A double-quoted PHP string literal.
     */
    protected function dumpString(string $value): string
    {
        $value = str_replace(
            ["\\", "\"", '$', "\r", "\n", "\t"],
            ["\\\\", "\\\"", '\\$', "\\r", "\\n", "\\t"],
            $value
        );
        return '"' . $value . '"';
    }

}
