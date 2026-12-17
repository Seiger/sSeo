<?php

namespace Seiger\sSeo\Tests\Fixtures\ManagerTextarea;

/**
 * Supply inert settings to Blade fragments without initializing Evolution CMS.
 *
 * The fixture namespace also owns the temporary EVO_BASE_PATH used by file editors.
 *
 * @since 1.4.0
 */
final class Settings
{
    /** @var array<string, string> Settings supplied by the current render test. */
    public array $values = [];

    /**
     * Match the settings accessor used by production textarea expressions.
     *
     * @param string $key Requested setting name.
     * @param string $default Literal fallback from the production template.
     * @return string Configured text or the unchanged fallback.
     * @since 1.4.0
     */
    public function getConfig(string $key, string $default = ''): string
    {
        return $this->values[$key] ?? $default;
    }
}

/**
 * Resolve only the fixture settings object inside evaluated Blade fragments.
 *
 * The global evo() helper and the real CMS application are never called.
 *
 * @return Settings Shared test state cleared between test cases.
 * @since 1.4.0
 */
function evo(): Settings
{
    static $settings;

    return $settings ??= new Settings();
}
