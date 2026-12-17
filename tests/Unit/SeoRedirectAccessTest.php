<?php

namespace Seiger\sSeo\Tests\Unit;

use Dom\HTMLDocument;
use EvolutionCMS\Core;
use Illuminate\Container\Container;
use Illuminate\Events\Dispatcher;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Compilers\BladeCompiler;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Seiger\sSeo\Http\Middleware\ManageSeoRedirects;
use Seiger\sSeo\Support\SeoRedirectAccess;
use Seiger\sSeo\Tests\Fixtures\RedirectTransport\Context;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

require_once dirname(__DIR__) . '/Fixtures/RedirectContext.php';

/**
 * Check the shared global-redirect policy, production routes and actual menu guard.
 *
 * CMS calls are constructor-free doubles; no session, HTTP or settings storage runs.
 *
 * @since 1.4.0
 */
class SeoRedirectAccessTest extends TestCase
{
    /**
     * Redirect management requires a dedicated capability and real manager identity, regardless of PRO.
     *
     * @param bool $loggedIn Manager authentication result.
     * @param mixed $id Manager identity.
     * @param array $permissions Effective mgr keys.
     * @param bool $pro PRO state.
     * @param bool $expected Policy decision.
     * @since 1.4.0
     */
    #[DataProvider('accessCases')]
    public function testPolicy(bool $loggedIn, mixed $id, array $permissions, bool $pro, bool $expected): void
    {
        $this->assertSame($expected, SeoRedirectAccess::allows($this->core($loggedIn, $id, $permissions, $pro)));
    }

    /**
     * Include role-number bypass attempts, old permissions and malformed identities.
     *
     * @return array<string, array{bool, mixed, array, bool, bool}> Access matrix.
     * @since 1.4.0
     */
    public static function accessCases(): array
    {
        $all = ['access_permissions', 'sseo.manage_redirects'];
        return [
            'anonymous' => [false, false, $all, true, false], 'web only' => [false, 42, $all, true, false],
            'CLI no identity' => [true, false, $all, true, false], 'missing ID' => [true, null, $all, true, false],
            'zero ID' => [true, 0, $all, true, false], 'negative ID' => [true, -1, $all, true, false],
            'float ID' => [true, 42.0, $all, true, false], 'array ID' => [true, [42], $all, true, false],
            'malformed ID' => [true, '42-other', $all, true, false], 'overflow ID' => [true, str_repeat('9', 40), $all, true, false],
            'settings only' => [true, 42, ['access_permissions', 'settings'], true, false],
            'files only' => [true, 42, ['access_permissions', 'sseo.manage_files'], true, false],
            'templates only' => [true, 42, ['access_permissions', 'sseo.manage_templates'], true, false],
            'sSeo settings only' => [true, 42, ['access_permissions', 'sseo.manage_settings'], true, false],
            'resource rights' => [true, 42, ['access_permissions', 'edit_document', 'save_document'], true, false],
            'admin without grant' => [true, 1, ['access_permissions', 'settings'], true, false],
            'no manager access' => [true, 42, ['sseo.manage_redirects'], true, false],
            'no PRO needed' => [true, 42, $all, false, true],
            'grant' => [true, 42, $all, true, true], 'string ID' => [true, '42', $all, true, true],
            'admin with grant' => [true, 1, $all, true, true],
        ];
    }

    /**
     * GET, POST and DELETE refusal precedes every downstream controller effect.
     *
     * @param string $method Requested editor/save method.
     * @param bool $allowed Permission state.
     * @since 1.4.0
     */
    #[DataProvider('requests')]
    public function testMiddleware(string $method, bool $allowed): void
    {
        $core = $this->core(true, 42, $allowed ? ['access_permissions', 'sseo.manage_redirects'] : ['access_permissions'], true);
        $middleware = $this->getMockBuilder(ManageSeoRedirects::class)->onlyMethods(['core'])->getMock();
        $middleware->method('core')->willReturn($core);
        $request = Request::create('/sseo/redirects', $method);
        $response = new Response('editor');
        $calls = 0;
        $next = function (Request $received) use ($request, $response, &$calls): Response {
            $this->assertSame($request, $received);
            $calls++;
            return $response;
        };
        if ($allowed) {
            $this->assertSame($response, $middleware->handle($request, $next));
            $this->assertSame(1, $calls);
        } else {
            try {
                $middleware->handle($request, $next);
                $this->fail('An unauthorized request reached the redirect controller.');
            } catch (AccessDeniedHttpException $exception) {
                $this->assertSame(403, $exception->getStatusCode());
            }
            $this->assertSame(0, $calls);
        }
    }

    /**
     * Pair each method with both authorization decisions.
     *
     * @return array<array{string, bool}> Route method cases.
     * @since 1.4.0
     */
    public static function requests(): array
    {
        return [['GET', false], ['GET', true], ['POST', false], ['POST', true], ['DELETE', false], ['DELETE', true]];
    }

    /**
     * Retain the CMS mgr stack while applying the additional guard to all three routes.
     *
     * @since 1.4.0
     */
    public function testProductionRoutes(): void
    {
        $container = new Container();
        $router = new Router(new Dispatcher($container), $container);
        $before = Route::getFacadeRoot();
        Route::swap($router);
        try {
            require dirname(__DIR__, 2) . '/src/Http/routes.php';
            $routes = $router->getRoutes();
            $routes->refreshNameLookups();
            foreach (['redirects', 'aredirect', 'dredirect'] as $name) {
                $route = $routes->getByName('sSeo.' . $name);
                $this->assertNotNull($route);
                $this->assertContains('mgr', $route->middleware());
                $this->assertContains(ManageSeoRedirects::class, $route->middleware());
            }
            foreach (['dashboard', 'configure', 'uconfigure', 'analytics', 'uanalytics', 'templates', 'utemplates', 'modulesave', 'robots', 'llms'] as $name) {
                $this->assertNotContains(ManageSeoRedirects::class, $routes->getByName('sSeo.' . $name)->middleware());
            }
        } finally {
            Route::swap($before);
        }
    }

    /**
     * Render the actual menu with permission and the existing enabled-feature flag.
     *
     * Management authorization remains independent of PRO; frontend feature state
     * still controls menu visibility and is not a replacement for endpoint guards.
     *
     * @since 1.4.0
     */
    public function testActualMenuGuard(): void
    {
        $source = file_get_contents(dirname(__DIR__, 2) . '/views/partials/menu.blade.php');
        $start = strpos($source, '@if(\\Seiger\\sSeo\\Support\\SeoRedirectAccess::allows(evo())');
        $this->assertNotFalse($start);
        $end = strpos($source, '@endif', $start);
        $this->assertNotFalse($end);
        $compiler = new BladeCompiler(new Filesystem(), sys_get_temp_dir());
        $compiler->directive('lang', static fn(string $value): string => 'label');
        $compiler->directive('svg', static fn(string $value): string => '');
        $compiled = $compiler->compileString(substr($source, $start, $end + strlen('@endif') - $start));
        $before = [Context::$core, Context::$enabled];
        try {
            foreach ([[false, 1], [true, 0], [true, 1], [false, 0]] as [$grant, $enabled]) {
                Context::$core = $this->core(true, 42, $grant ? ['access_permissions', 'sseo.manage_redirects'] : ['access_permissions'], false);
                Context::$enabled = $enabled;
                $level = ob_get_level();
                ob_start();
                try {
                    eval('namespace Seiger\\sSeo\\Tests\\Fixtures\\RedirectMenu; use Seiger\\sSeo\\Tests\\Fixtures\\RedirectTransport\\Context as sSeo; use Seiger\\sSeo\\Tests\\Fixtures\\RedirectTransport\\Context as Route; ?>' . $compiled);
                    $html = (string)ob_get_contents();
                } finally {
                    while (ob_get_level() > $level) { ob_end_clean(); }
                }
                $links = HTMLDocument::createFromString('<!doctype html><body>' . $html, LIBXML_NOERROR)->getElementsByTagName('a');
                $this->assertSame($grant && $enabled === 1 ? 1 : 0, $links->length);
                if ($grant && $enabled === 1) {
                    $this->assertSame('/sseo/redirects', $links->item(0)->getAttribute('href'));
                }
            }
        } finally {
            [Context::$core, Context::$enabled] = $before;
        }
    }

    /**
     * Supply controlled manager credentials; PRO never grants or removes redirect access.
     *
     * @param bool $loggedIn Authentication result.
     * @param mixed $id Manager identity.
     * @param array $permissions Effective mgr permission keys.
     * @param bool $pro Feature state.
     * @return Core Constructor-free manager double.
     * @since 1.4.0
     */
    private function core(bool $loggedIn, mixed $id, array $permissions, bool $pro): Core
    {
        $core = $this->createMock(Core::class);
        $core->method('isLoggedIn')->with('mgr')->willReturn($loggedIn);
        $core->method('getLoginUserID')->with('mgr')->willReturn($id);
        $core->method('hasPermission')->willReturnCallback(function (string $key, string $context) use ($permissions): int {
            $this->assertSame('mgr', $context);
            return (int)in_array($key, $permissions, true);
        });
        $core->method('getConfig')->with('sseo_pro', false)->willReturn($pro);
        return $core;
    }
}
