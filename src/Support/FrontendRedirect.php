<?php

namespace Seiger\sSeo\Support;

use EvolutionCMS\Core;

/**
 * Hand frontend redirects to the CMS session, target-guard and termination lifecycle.
 *
 * Callers supply an origin-validated canonical URL or a stored manager redirect.
 * The core remains responsible for validation, session/cookie persistence, headers
 * and exit/evo_exit. This adapter neither dispatches a response nor adds an exit.
 *
 * @since 1.4.0
 */
final class FrontendRedirect
{
    /**
     * Delegate once without adding loop counters or changing path/query/status data.
     *
     * Core local-target validation compares hostnames to EVO_SITE_URL. A different
     * hostname needs its explicit stored/trusted external-target mode (WWW changes
     * included); relative and same-host targets retain the default local guard.
     * Core may reject targets previously sent by raw header(), and owns that error.
     *
     * @param Core $core Current CMS instance, including during early OnLoadSettings.
     * @param string $target Trusted canonical decision or stored redirect target.
     * @param int $status Existing canonical/rule HTTP status.
     * @param string $siteUrl EVO_SITE_URL used by the core's own guard.
     * @return void Only if the core declines an empty target; successful redirects terminate.
     * @since 1.4.0
     */
    public static function send(Core $core, string $target, int $status, string $siteUrl): void
    {
        $targetHost = parse_url($target, PHP_URL_HOST);
        $siteHost = parse_url($siteUrl, PHP_URL_HOST);
        $external = is_string($targetHost) && $targetHost !== ''
            && (!is_string($siteHost) || strcasecmp($targetHost, $siteHost) !== 0);

        $core->sendRedirect($target, 0, 'REDIRECT_HEADER', $status, $external);
    }
}
