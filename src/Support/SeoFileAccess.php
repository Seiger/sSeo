<?php namespace Seiger\sSeo\Support;

use EvolutionCMS\Core;

/**
 * Share the global robots/llms permission policy between routes and manager UI.
 *
 * Uses manager-context credentials only. Other file/settings permissions and the
 * administrator role number do not bypass the dedicated capability.
 *
 * @since 1.4.0
 */
final class SeoFileAccess
{
    public const PERMISSION = 'sseo.manage_files';

    /**
     * Require a manager session, manager access, and the dedicated file permission.
     *
     * A positive login ID prevents the CMS CLI authentication shortcut from
     * authorizing a caller without a manager identity.
     *
     * @param Core $core Current CMS instance; querying its session permissions does not write data.
     * @return bool Whether all global robots/llms editors may be opened and saved.
     * @since 1.4.0
     */
    public static function allows(Core $core): bool
    {
        if (!$core->isLoggedIn('mgr')) {
            return false;
        }

        $id = $core->getLoginUserID('mgr');
        if ((!is_int($id) && !(is_string($id) && ctype_digit($id))) || (int)$id < 1) {
            return false;
        }

        return (bool)$core->hasPermission('access_permissions', 'mgr')
            && (bool)$core->hasPermission(self::PERMISSION, 'mgr');
    }
}
