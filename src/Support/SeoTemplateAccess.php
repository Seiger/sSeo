<?php namespace Seiger\sSeo\Support;

use EvolutionCMS\Core;

/**
 * Share authorization for the global template editor, save endpoint and menu.
 *
 * Template management is a separate capability from editing resource SEO or
 * robots/llms. The existing PRO feature gate applies to reads and writes alike.
 *
 * @since 1.4.0
 */
final class SeoTemplateAccess
{
    public const PERMISSION = 'sseo.manage_templates';

    /**
     * Require an authenticated manager, manager access, the capability and PRO.
     *
     * A positive validated identity also prevents the CMS CLI login shortcut
     * from admitting a caller without an actual manager session identity.
     *
     * @param Core $core Current CMS identity, permissions and feature settings.
     * @return bool Whether global SEO templates may be viewed and changed.
     * @since 1.4.0
     */
    public static function allows(Core $core): bool
    {
        if (!$core->isLoggedIn('mgr')) {
            return false;
        }
        $id = $core->getLoginUserID('mgr');
        if ((!is_int($id) && !(is_string($id) && ctype_digit($id)))
            || filter_var($id, FILTER_VALIDATE_INT) === false || (int)$id < 1) {
            return false;
        }
        return (bool)$core->hasPermission('access_permissions', 'mgr')
            && (bool)$core->hasPermission(self::PERMISSION, 'mgr')
            && (bool)$core->getConfig('sseo_pro', false);
    }
}
