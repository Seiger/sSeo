<?php namespace Seiger\sSeo\Support;

use EvolutionCMS\Core;

/**
 * Share global redirect authorization across routes, controller and menu.
 *
 * This capability covers all sites and is independent of PRO, CMS settings,
 * file/template/settings rights and resource-edit permissions. No role-number bypass applies.
 *
 * @since 1.4.0
 */
final class SeoRedirectAccess
{
    public const PERMISSION = 'sseo.manage_redirects';

    /**
     * Require a real manager identity, manager access and the dedicated capability.
     *
     * A validated positive ID excludes the CMS CLI login shortcut without a session
     * identity; permission lookups use only the manager context and perform no writes.
     *
     * @param Core $core Current CMS authentication and permission reader.
     * @return bool Whether redirects for all sites may be listed, added and deleted.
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
            && (bool)$core->hasPermission(self::PERMISSION, 'mgr');
    }
}
