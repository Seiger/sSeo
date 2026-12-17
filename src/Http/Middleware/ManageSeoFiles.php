<?php namespace Seiger\sSeo\Http\Middleware;

use Closure;
use EvolutionCMS\Core;
use Illuminate\Http\Request;
use Seiger\sSeo\Support\SeoFileAccess;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Reject unauthorized robots/llms requests before their controller performs I/O.
 *
 * Runs in addition to the host mgr middleware, including its CSRF/session stack.
 *
 * @since 1.4.0
 */
class ManageSeoFiles
{
    /**
     * Authorize both GET editors and POST saves using the same file capability.
     *
     * @param Request $request Manager request, not yet passed to the file controller.
     * @param Closure(Request): mixed $next Downstream handler; never invoked on denial.
     * @return mixed The unchanged downstream manager response.
     * @throws AccessDeniedHttpException When manager file access is not granted.
     * @since 1.4.0
     */
    public function handle(Request $request, Closure $next): mixed
    {
        if (!SeoFileAccess::allows($this->core())) {
            throw new AccessDeniedHttpException();
        }

        return $next($request);
    }

    /**
     * Resolve the current CMS lazily so construction has no bootstrap side effects.
     *
     * @return Core CMS instance supplying manager authentication and permissions.
     * @since 1.4.0
     */
    protected function core(): Core
    {
        return evo();
    }
}
