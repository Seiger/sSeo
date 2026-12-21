<?php namespace Seiger\sSeo\Support;

use Illuminate\Support\Facades\DB;
use Seiger\sLang\Facades\sLang;

/** Versioned manager access to global meta templates. @since 2.0.0 */
final class ManagerTemplates
{
    /** Only registered language suffixes may appear in template keys. @since 2.0.0 */
    public static function languages(): array
    {
        return TemplateSettings::languages(evo()->getConfig('check_sLang', false) ? (array) sLang::langConfig() : ['base']);
    }

    /** Rebuild the editable set from enabled modules on every request. @since 2.0.0 */
    private static function keys(): array
    {
        return TemplateSettings::keys(self::languages(), (bool) evo()->getConfig('check_sCommerce', false));
    }

    /** Capture field values and versions from the primary database. @since 2.0.0 */
    public static function snapshot(): array
    {
        ManagerAccess::requireTab('templates');
        $keys = self::keys();
        $writer = new TemplateSettingsWriter(DB::table('system_settings')->getConnection());
        return SettingsFormState::capture('templates', $writer->snapshot($keys), TemplateSettings::defaults($keys), $keys);
    }

    /** Commit changed templates together before updating the runtime configuration. @since 2.0.0 */
    public static function save(array $values, mixed $versions): void
    {
        ManagerAccess::requireWrite('templates');
        $updates = TemplateSettings::validate($values, self::keys());
        $updates = array_map('removeSanitizeSeed', $updates);
        $changed = SettingsFormState::changes('templates', $updates, $versions);
        if ($changed === []) {
            return;
        }

        (new TemplateSettingsWriter(DB::table('system_settings')->getConnection()))->save($changed, $versions);
        foreach ($changed as $key => $value) {
            evo()->setConfig($key, $value);
        }
        evo()->clearCache('full');
    }
}
