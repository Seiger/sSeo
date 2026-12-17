<?php namespace Seiger\sSeo\Http\Middleware;

use Closure;
use EvolutionCMS\Core;
use Illuminate\Http\Request;
use Seiger\sSeo\Support\SeoSettingsAccess;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Authorize global configuration/analytics GET/POST routes in addition to the CMS mgr stack.
 *
 * Controller checks use the same policy when invoked outside route middleware.
 *
 * @since 1.4.0
 */
class ManageSeoSettings
{
    /**
     * Refuse access before rendering settings or invoking the settings writer.
     *
     * @param Request $request Current manager request.
     * @param Closure(Request): mixed $next Authorized downstream handler.
     * @return mixed Unchanged downstream response.
     * @throws AccessDeniedHttpException Without the dedicated global settings permission.
     * @since 1.4.0
     */
    public function handle(Request $request, Closure $next): mixed
    {
        if (!SeoSettingsAccess::allows($this->core())) {
            throw new AccessDeniedHttpException();
        }
        return $next($request);
    }

    /**
     * Resolve the existing CMS lazily without construction-time side effects.
     *
     * @return Core Current manager permission/configuration reader.
     * @since 1.4.0
     */
    protected function core(): Core
    {
        return evo();
    }
}
