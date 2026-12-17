<?php

namespace Seiger\sSeo\Tests\Fixtures\SeoFileMenu;

use EvolutionCMS\Core;
use LogicException;

/**
 * Isolate the file-editor menu from the real CMS, router, and manager session.
 *
 * @since 1.4.0
 */
final class Context
{
    public static ?Core $core = null;

    /**
     * Supply deterministic hrefs for the two production menu links.
     *
     * @param string $name Route name supplied by the menu.
     * @return string Local fixture URL, without resolving the application router.
     * @since 1.4.0
     */
    public static function route(string $name): string
    {
        return '/sseo/' . substr($name, strlen('sSeo.'));
    }

    /**
     * Leave both fixture menu links inactive.
     *
     * @return string An unrelated current route name.
     * @since 1.4.0
     */
    public static function currentRouteName(): string
    {
        return 'fixture';
    }
}

/**
 * Return only the supplied core test double in compiled menu expressions.
 *
 * @return Core Authentication/permission stub; never a bootstrapped CMS.
 * @since 1.4.0
 */
function evo(): Core
{
    return Context::$core ?? throw new LogicException('Missing menu core fixture.');
}
