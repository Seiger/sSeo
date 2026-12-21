<?php

namespace Seiger\sSeo\Support;

/**
 * Compare normalized submitted intent separately from raw per-key storage state.
 *
 * Tokens bind editor/key, original presence/value and the normalized displayed
 * value. They are optimistic concurrency metadata, never authentication or CSRF.
 * Only changed keys participate in the locked comparison; unrelated changes merge.
 *
 * @since 1.4.0
 */
final class SettingsFormState
{
    public const CONFIGURE = ['meta_tags_mode', 'manage_www', 'redirects_enabled', 'generate_sitemap', 'paginates_get', 'noindex_get', 'product_attribute_aliases'];

    /** Derive the editor's fixed/registered fields without accepting posted field registration. @since 1.4.0 */
    public static function fields(string $editor, array $sites = []): array
    {
        if ($editor === 'configure') { return self::CONFIGURE; }
        if ($editor !== 'analytics') { throw new \InvalidArgumentException('Unknown settings editor.'); }
        // Reuse the exact Analytics context validator instead of a second site-key policy.
        $probe = [];
        foreach ($sites === [] ? [null] : $sites as $site) {
            if (!is_string($site) && $site !== null) { throw new \InvalidArgumentException('Invalid settings site.'); }
            foreach (['gtm_container_id', 'ga4_measurement_id'] as $suffix) { $probe[($sites === [] ? '' : $site . '_') . $suffix] = ''; }
        }
        return array_keys(AnalyticsSettings::validate($probe, $sites)['input']);
    }

    /** Capture field input and versions from one already-read config plus immutable package defaults. @since 1.4.0 */
    public static function capture(string $editor, array $current, array $defaults, array $fields): array
    {
        $input = $versions = [];
        foreach ($fields as $key) {
            $value = array_key_exists($key, $current) ? $current[$key] : ($defaults[$key] ?? '');
            if ($editor === 'templates' && $value === null) { $value = ''; }
            $input[$key] = self::format($editor, $key, $value);
            $normal = self::normal($editor, $key, $input[$key]);
            $versions[$key] = 'sseo-settings-v1:' . self::rawHash($editor, $key, $current) . ':' . self::valueHash($editor, $key, $normal);
        }
        return compact('input', 'versions');
    }

    /** Select normalized changes only; reject missing/malformed baselines before any writer effects. @since 1.4.0 */
    public static function changes(string $editor, array $updates, mixed $versions): array
    {
        if (!is_array($versions)) { throw new SettingsConflictException('Missing settings versions.'); }
        $changed = [];
        foreach ($updates as $key => $value) {
            $parts = self::parts($versions[$key] ?? null);
            $comparison = $editor === 'templates' ? self::normal($editor, $key, $value) : $value;
            if ($parts[2] !== self::valueHash($editor, $key, $comparison)) { $changed[$key] = $value; }
        }
        return $changed;
    }

    /** Check all changed keys against the latest raw state before a single merged publication. @since 1.4.0 */
    public static function check(string $editor, array $current, array $changed, array $versions): void
    {
        foreach ($changed as $key => $_value) {
            if (self::parts($versions[$key] ?? null)[1] !== self::rawHash($editor, $key, $current)) {
                throw new SettingsConflictException('A changed settings key is stale.');
            }
        }
    }

    /** Recover only intended POST edits; old/malformed forms retain all validated input for manual review. @since 1.4.0 */
    public static function draft(string $editor, array $input, mixed $versions): array
    {
        $draft = [];
        try {
            if (!is_array($versions)) { throw new SettingsConflictException('Missing settings versions.'); }
            foreach ($input as $key => $value) {
                if (self::parts($versions[$key] ?? null)[2] !== self::valueHash($editor, $key, self::normal($editor, $key, $value))) { $draft[$key] = $value; }
            }
            return $draft;
        } catch (SettingsConflictException) { return $input; }
    }

    /** Restore allowlisted safe draft fields without reading flat old input from another form. @since 1.4.0 */
    public static function restore(string $editor, array $snapshot, mixed $draft): array
    {
        $snapshot['current'] = $snapshot['input']; $snapshot['different'] = [];
        if (!is_array($draft)) { return $snapshot; }
        foreach ($snapshot['input'] as $key => $current) {
            if (!array_key_exists($key, $draft)) { continue; }
            try { $input = self::format($editor, $key, $draft[$key]); }
            catch (\InvalidArgumentException|SettingsWriteException) { continue; }
            $snapshot['input'][$key] = $input;
            if ($input !== $current) { $snapshot['different'][$key] = $current; }
        }
        return $snapshot;
    }

    /** Convert supported field data to exact form input; never invoke object coercion callbacks. @since 1.4.0 */
    private static function format(string $editor, string $key, mixed $value): string
    {
        if (in_array($editor, ['analytics', 'templates'], true)) {
            if (!is_string($value) || preg_match('//u', $value) !== 1) { throw new SettingsWriteException('Invalid stored editor text.'); }
            return $editor === 'templates' ? str_replace("\0", "\u{FFFD}", $value) : $value;
        }
        if (in_array($key, ['noindex_get', 'product_attribute_aliases'], true) && is_array($value)) {
            if (!array_is_list($value)) { throw new SettingsWriteException('Invalid stored settings list.'); }
            foreach ($value as $item) { if (!is_string($item)) { throw new SettingsWriteException('Invalid stored settings list item.'); } }
            $value = implode(', ', $value);
        }
        $validated = ConfigureSettings::validate([$key => $value])[$key];
        if (in_array($key, ['manage_www', 'redirects_enabled', 'generate_sitemap'], true)) { return (string)$validated; }
        return $value;
    }

    /** Normalize comparisons exactly like saves; invalid legacy ID text remains distinguishable from a repaired value. @since 1.4.0 */
    private static function normal(string $editor, string $key, mixed $input): mixed
    {
        if ($editor === 'templates') { return TemplateSettings::comparisonValue($input); }
        if ($editor === 'configure') { return ConfigureSettings::validate([$key => $input])[$key]; }
        $parsed = str_ends_with($key, 'gtm_container_id') ? AnalyticsIdParser::parseGtmStrict($input) : AnalyticsIdParser::parseGa4Strict($input);
        return $parsed['invalid'] === [] ? implode(', ', $parsed['valid']) : ['invalid_input' => $input];
    }

    /** Hash primitive field state only, including absence; unsupported values fail without serialization callbacks. @since 1.4.0 */
    private static function rawHash(string $editor, string $key, array $current): string
    {
        $value = $current[$key] ?? null;
        $values = is_array($value) ? $value : [$value];
        foreach ($values as $item) { if (!is_scalar($item) && $item !== null) { throw new SettingsConflictException('Unsupported settings state.'); } }
        return hash('sha256', serialize([$editor, $key, array_key_exists($key, $current), $value]));
    }

    /** Fingerprint normalized displayed/submitted values with a field/editor binding. @since 1.4.0 */
    private static function valueHash(string $editor, string $key, mixed $value): string { return hash('sha256', serialize([$editor, $key, $value])); }

    /** Accept exact per-key metadata, ignoring only unused entries for omitted fields. @since 1.4.0 */
    private static function parts(mixed $token): array
    {
        if (!is_string($token) || !preg_match('/\Asseo-settings-v1:([0-9a-f]{64}):([0-9a-f]{64})\z/', $token, $parts)) { throw new SettingsConflictException('Invalid settings version.'); }
        return $parts;
    }
}
