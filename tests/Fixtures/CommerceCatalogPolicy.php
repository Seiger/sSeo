<?php

namespace Seiger\sCommerce\Services;

/**
 * Model the optional owning-module policy in a separate PHPUnit process only.
 *
 * No external commerce package is loaded; the fixture records the delegated
 * action and supplies its authorization decision without CMS or provider calls.
 *
 * @since 1.4.0
 */
final class ManagerAccess
{
    public static bool $allowed = false;
    public static array $actions = [];

    /**
     * Record the product-content edit action requested by the production adapter.
     *
     * @param string $action Owning-module action name.
     * @return bool Controlled catalog permission decision.
     * @since 1.4.0
     */
    public static function allows(string $action): bool
    {
        self::$actions[] = $action;
        return self::$allowed;
    }
}
