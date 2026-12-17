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
use Seiger\sSeo\Http\Middleware\ManageSeoFiles;
use Seiger\sSeo\Support\SeoFileAccess;
use Seiger\sSeo\Tests\Fixtures\SeoFileMenu\Context;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

require_once dirname(__DIR__) . '/Fixtures/SeoFileMenu.php';

/**
 * Check the dedicated global file capability without CMS/session/filesystem I/O.
 *
 * Real routes, middleware, policy, and the Blade menu share the same permission.
 * Core methods are test doubles and downstream effects are observable callbacks.
 *
 * @since 1.4.0
 */
class SeoFileAccessTest extends TestCase
{
    /**
     * Accept only an authenticated manager with both manager and dedicated access.
     *
     * @param bool $loggedIn Manager authentication result.
     * @param mixed $id Login identity returned for the manager context.
     * @param array<string, int> $permissions Effective manager permissions.
     * @param bool $allowed Expected decision.
     * @since 1.4.0
     */
    #[DataProvider('accessCases')]
    public function testPermissionPolicy(bool $loggedIn, mixed $id, array $permissions, bool $allowed): void
    {
        $core = $this->core($loggedIn, $id, $permissions);
        $this->assertSame($allowed, SeoFileAccess::allows($core));
    }

    /**
     * Include CLI/no-identity, web-only, legacy permissions, and explicit grants.
     *
     * @return array<string, array{bool, mixed, array<string, int>, bool}>
     * @since 1.4.0
     */
    public static function accessCases(): array
    {
        $grant = ['access_permissions' => 1, 'sseo.manage_files' => 1];

        return [
            'anonymous' => [false, false, [], false],
            'web session only' => [false, 42, $grant, false],
            'CLI shortcut without identity' => [true, false, $grant, false],
            'missing identity' => [true, null, $grant, false],
            'zero identity' => [true, 0, $grant, false],
            'negative identity' => [true, -1, $grant, false],
            'malformed identity' => [true, '42-other', $grant, false],
            'floating identity' => [true, 42.0, $grant, false],
            'manager without permission' => [true, 42, ['access_permissions' => 1], false],
            'admin number without grant' => [true, 1, ['access_permissions' => 1, 'settings' => 1, 'file_manager' => 1], false],
            'settings only' => [true, 42, ['access_permissions' => 1, 'settings' => 1], false],
            'file manager only' => [true, 42, ['access_permissions' => 1, 'file_manager' => 1], false],
            'capability without manager access' => [true, 42, ['sseo.manage_files' => 1], false],
            'explicit grant' => [true, 42, $grant, true],
            'string identity' => [true, '42', $grant, true],
            'admin with grant' => [true, 1, $grant, true],
        ];
    }

    /**
     * Deny before any downstream effect and preserve the authorized response.
     *
     * @param string $method Editor or save HTTP method.
     * @param string $path File-editor route.
     * @param bool $allowed Whether the dedicated capability is granted.
     * @since 1.4.0
     */
    #[DataProvider('requests')]
    public function testMiddlewareRunsBeforeControllerEffects(string $method, string $path, bool $allowed): void
    {
        $permissions = ['access_permissions' => 1, 'sseo.manage_files' => (int)$allowed];
        $core = $this->core(true, 42, $permissions);
        $middleware = $this->getMockBuilder(ManageSeoFiles::class)->onlyMethods(['core'])->getMock();
        $middleware->method('core')->willReturn($core);
        $request = Request::create($path, $method);
        $response = new Response('file controller result');
        $effects = 0;
        $next = function (Request $received) use ($request, $response, &$effects): Response {
            $this->assertSame($request, $received);
            $effects++;
            return $response;
        };

        if ($allowed) {
            $this->assertSame($response, $middleware->handle($request, $next));
            $this->assertSame(1, $effects);
        } else {
            try {
                $middleware->handle($request, $next);
                $this->fail('An unauthorized file request reached the controller.');
            } catch (AccessDeniedHttpException $exception) {
                $this->assertSame(403, $exception->getStatusCode());
            }
            $this->assertSame(0, $effects);
        }
    }

    /**
     * Exercise both permissions states for each editor and save route.
     *
     * @return iterable<string, array{string, string, bool}>
     * @since 1.4.0
     */
    public static function requests(): iterable
    {
        foreach (['robots', 'llms'] as $editor) {
            foreach (['GET', 'POST'] as $method) {
                foreach ([false, true] as $allowed) {
                    yield "$editor/$method/" . (int)$allowed => [$method, '/sseo/' . $editor, $allowed];
                }
            }
        }
    }

    /**
     * Production routes must attach both the host mgr stack and the file gate.
     *
     * @since 1.4.0
     */
    public function testAllFileRoutesHaveTheAdditionalMiddleware(): void
    {
        $container = new Container();
        $router = new Router(new Dispatcher($container), $container);
        $previous = Route::getFacadeRoot();
        Route::swap($router);

        try {
            require dirname(__DIR__, 2) . '/src/Http/routes.php';
            $routes = $router->getRoutes();
            $routes->refreshNameLookups();
            foreach (['robots', 'urobots', 'llms', 'ullms'] as $name) {
                $route = $routes->getByName('sSeo.' . $name);
                $this->assertNotNull($route);
                $this->assertContains('mgr', $route->middleware());
                $this->assertContains(ManageSeoFiles::class, $route->middleware());
            }
            foreach (['dashboard', 'redirects', 'configure', 'modulesave'] as $name) {
                $this->assertNotContains(ManageSeoFiles::class, $routes->getByName('sSeo.' . $name)->middleware());
            }
        } finally {
            Route::swap($previous);
        }
    }

    /**
     * The production menu uses the real policy to show or hide both editor links.
     *
     * @since 1.4.0
     */
    public function testMenuVisibilityUsesTheSameCapability(): void
    {
        $source = file_get_contents(dirname(__DIR__, 2) . '/views/partials/menu.blade.php');
        $this->assertSame(1, preg_match(
            '~@if\(\\\\Seiger\\\\sSeo\\\\Support\\\\SeoFileAccess::allows\(evo\(\)\)\).*?@endif~s',
            $source,
            $match
        ));
        $compiler = new BladeCompiler(new Filesystem(), sys_get_temp_dir());
        $compiler->directive('lang', static fn (string $expression): string => 'label');
        $compiler->directive('svg', static fn (string $expression): string => '');
        $compiled = $compiler->compileString($match[0]);

        foreach ([false, true] as $allowed) {
            Context::$core = $this->core(true, 42, ['access_permissions' => 1, 'sseo.manage_files' => (int)$allowed]);
            $level = ob_get_level();
            ob_start();
            try {
                eval('namespace Seiger\sSeo\Tests\Fixtures\SeoFileMenu; use Seiger\sSeo\Tests\Fixtures\SeoFileMenu\Context as sSeo; use Seiger\sSeo\Tests\Fixtures\SeoFileMenu\Context as Route; ?>' . $compiled);
                $html = (string)ob_get_contents();
            } finally {
                Context::$core = null;
                while (ob_get_level() > $level) {
                    ob_end_clean();
                }
            }
            $document = HTMLDocument::createFromString('<!doctype html><body>' . $html, LIBXML_NOERROR);
            $links = $document->getElementsByTagName('a');
            $this->assertSame($allowed ? 2 : 0, $links->length);
            if ($allowed) {
                $this->assertSame('/sseo/robots', $links->item(0)->getAttribute('href'));
                $this->assertSame('/sseo/llms', $links->item(1)->getAttribute('href'));
            }
        }
    }

    /**
     * Provide CMS API results without calling its constructor or session backend.
     *
     * @param bool $loggedIn Result for isLoggedIn in mgr context.
     * @param mixed $id Manager identity.
     * @param array<string, int> $permissions Explicit effective permissions.
     * @return Core Constructor-free test double.
     * @since 1.4.0
     */
    private function core(bool $loggedIn, mixed $id, array $permissions): Core
    {
        $core = $this->createMock(Core::class);
        $core->method('isLoggedIn')->with('mgr')->willReturn($loggedIn);
        $core->method('getLoginUserID')->with('mgr')->willReturn($id);
        $core->method('hasPermission')->willReturnCallback(function (string $permission, string $context) use ($permissions): int {
            $this->assertSame('mgr', $context);
            $this->assertContains($permission, ['access_permissions', SeoFileAccess::PERMISSION]);
            return $permissions[$permission] ?? 0;
        });
        return $core;
    }
}
