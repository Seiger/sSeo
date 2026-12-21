<?php

namespace Seiger\sSeo\Tests\Unit;

use EvolutionCMS\Core;
use EvolutionCMS\Middleware\VerifyCsrfToken;
use Illuminate\Container\Container;
use Illuminate\Events\Dispatcher;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Response as ResponseFacade;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionProperty;
use Seiger\sSeo\Controllers\sSeoController;
use Seiger\sSeo\Http\Middleware\ManageSeoFiles;
use Seiger\sSeo\Http\Middleware\ManageSeoRedirects;
use Seiger\sSeo\Http\Middleware\ManageSeoSettings;
use Seiger\sSeo\Http\Middleware\ManageSeoTemplates;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Drive production routes through the actual pinned Core CSRF middleware offline.
 *
 * Only response transport, permission readers and controller effects are doubled.
 * No CMS, HTTP server, real session handler, database or content files are started.
 *
 * @since 1.4.0
 */
class ManagerCsrfTest extends TestCase
{
    private const TOKEN = 'manager-fixture-token';
    private array $previous;
    private Container $container;
    private Router $router;
    private int $writes = 0;

    /**
     * Isolate native session data and facade/container state without a session start.
     *
     * @since 1.4.0
     */
    protected function setUp(): void
    {
        $this->previous = [array_key_exists('_SESSION', $GLOBALS), $_SESSION ?? null,
            array_key_exists('evo', $GLOBALS), $GLOBALS['evo'] ?? null,
            Facade::getFacadeApplication(), (new ReflectionProperty(Facade::class, 'resolvedInstance'))->getValue(),
            Container::getInstance()];
        $_SESSION = ['mgrValidated' => true, '_token' => self::TOKEN];
        unset($GLOBALS['evo']);
        $this->container = new Container();
        Container::setInstance($this->container);
        Facade::setFacadeApplication($this->container);
        Facade::clearResolvedInstances();
        $this->router = new Router(new Dispatcher($this->container), $this->container);
        Route::swap($this->router);
        ResponseFacade::swap(new class {
            /** Return the core's real JSON payload with inert response transport. @since 1.4.0 */
            public function json($data, $status = 200, array $headers = []): JsonResponse
            {
                return new JsonResponse($data, $status, $headers);
            }
            /** Preserve the core's form rejection without rendering an application view. @since 1.4.0 */
            public function make($body = '', $status = 200, array $headers = []): Response
            {
                return new Response($body, $status, $headers);
            }
        });
    }

    /**
     * Restore every shared value, including whether a native session existed at all.
     *
     * @since 1.4.0
     */
    protected function tearDown(): void
    {
        [$hadSession, $session, $hadCore, $core, $app, $resolved, $container] = $this->previous;
        if ($hadSession) { $_SESSION = $session; } else { unset($GLOBALS['_SESSION']); }
        if ($hadCore) { $GLOBALS['evo'] = $core; } else { unset($GLOBALS['evo']); }
        Facade::setFacadeApplication($app);
        (new ReflectionProperty(Facade::class, 'resolvedInstance'))->setValue(null, $resolved);
        Container::setInstance($container);
    }

    /**
     * Invalid tokens must stop each real write route before its controller runs.
     *
     * @param string $route Production name suffix.
     * @param string $method Transport method.
     * @param string $credential Token source/validation fixture.
     * @param bool $coreInGroup Whether the host mgr group already includes the guard.
     * @since 1.4.0
     */
    #[DataProvider('writes')]
    public function testWriteRoute(string $route, string $method, string $credential, bool $coreInGroup): void
    {
        $this->routes($coreInGroup);
        $request = $this->request($route, $method, $credential);
        $response = $this->router->dispatch($request);
        $valid = in_array($credential, ['body', 'header', 'json', 'query'], true);
        self::assertSame($valid ? 200 : 403, $response->getStatusCode());
        self::assertSame($valid ? 1 : 0, $this->writes);
        if (!$valid) {
            self::assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
            $payload = json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame('csrf_token_mismatch', $payload['code']);
            self::assertIsString($payload['message']);
        }
        $resolved = $this->router->gatherRouteMiddleware($this->router->getRoutes()->getByName('sSeo.' . $route));
        self::assertSame(1, count(array_filter($resolved, static fn ($class) => $class === VerifyCsrfToken::class)));
    }

    /**
     * Cover every mutation with body/header/query and malformed/missing credentials.
     *
     * @return iterable<string, array{string, string, string, bool}> Offline cases.
     * @since 1.4.0
     */
    public static function writes(): iterable
    {
        foreach (['aredirect' => 'POST', 'dredirect' => 'DELETE', 'utemplates' => 'POST', 'urobots' => 'POST',
            'ullms' => 'POST', 'uanalytics' => 'POST', 'uconfigure' => 'POST', 'modulesave' => 'POST'] as $route => $method) {
            foreach (['missing', 'wrong', 'empty', 'array', 'body', 'header', 'json', 'query',
                'stale body with header', 'array body with header', 'empty body with header', 'null body with header',
                'stale query with header', 'missing session', 'array session', 'rotated', 'login action'] as $credential) {
                foreach ([true, false] as $coreInGroup) {
                    yield "$route/$credential/" . (int)$coreInGroup => [$route, $method, $credential, $coreInGroup];
                }
            }
        }
    }

    /**
     * Browser-form denials retain native core formatting and cannot perform a write.
     *
     * @since 1.4.0
     */
    public function testOrdinaryFormRefusal(): void
    {
        $this->routes(true);
        $response = $this->router->dispatch(Request::create('/sseo/configure', 'POST', ['setting' => 'fixture']));
        self::assertSame(403, $response->getStatusCode());
        self::assertSame(0, $this->writes);
        self::assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        self::assertStringNotContainsString(self::TOKEN, $response->getContent());
        self::assertStringNotContainsString('Location:', $response->getContent());
    }

    /**
     * A valid token never substitutes for a manager capability.
     *
     * @since 1.4.0
     */
    public function testValidTokenStillRequiresPermission(): void
    {
        $this->routes(true, false);
        try {
            $this->router->dispatch($this->request('aredirect', 'POST', 'header'));
            self::fail('A token must not authorize redirect management.');
        } catch (AccessDeniedHttpException $exception) {
            self::assertSame(403, $exception->getStatusCode());
        }
        self::assertSame(0, $this->writes);
    }

    /**
     * The pinned configuration initializes/proxies the session before CSRF and authorization.
     *
     * @since 1.4.0
     */
    public function testCoreMgrContract(): void
    {
        $path = dirname((new ReflectionClass(Core::class))->getFileName(), 2);
        $config = require $path . '/config/app.php';
        self::assertSame([\Illuminate\Session\Middleware\StartSession::class,
            \EvolutionCMS\Middleware\SessionProxy::class, VerifyCsrfToken::class,
            \EvolutionCMS\Middleware\Manager::class], array_slice($config['middleware']['mgr'], 0, 4));
    }

    /**
     * Ordinary navigation is still readable without placing credentials in URLs.
     *
     * @param string $name Production read route.
     * @since 1.4.0
     */
    #[DataProvider('readRoutes')]
    public function testReadRouteWithoutToken(string $name): void
    {
        $this->routes(true);
        $route = $this->router->getRoutes()->getByName('sSeo.' . $name);
        self::assertSame(200, $this->router->dispatch(Request::create('/' . $route->uri(), 'GET'))->getStatusCode());
        self::assertSame(0, $this->writes);
    }

    /**
     * Include all read routes whose permission middleware is independent of CSRF.
     *
     * @return array<array{string}> Named navigation routes.
     * @since 1.4.0
     */
    public static function readRoutes(): array
    {
        return [['dashboard'], ['redirects'], ['templates'], ['robots'], ['llms'], ['analytics'], ['configure']];
    }

    /**
     * Install production routes with real capability middleware and inert write handlers.
     *
     * @param bool $coreInGroup Simulate the default or a customized mgr group.
     * @param bool $authorized Whether capability checks should pass.
     * @since 1.4.0
     */
    private function routes(bool $coreInGroup, bool $authorized = true): void
    {
        $this->router->middlewareGroup('mgr', $coreInGroup ? [VerifyCsrfToken::class] : []);
        $core = $this->createMock(Core::class);
        $core->method('isLoggedIn')->willReturn(true);
        $core->method('getLoginUserID')->willReturn(42);
        $core->method('hasPermission')->willReturn($authorized);
        $core->method('getConfig')->willReturnCallback(static fn ($key, $default = null) => $key === 'sseo_pro' ? true : $default);
        foreach ([ManageSeoFiles::class, ManageSeoRedirects::class, ManageSeoSettings::class, ManageSeoTemplates::class] as $class) {
            $middleware = $this->getMockBuilder($class)->onlyMethods(['core'])->getMock();
            $middleware->method('core')->willReturn($core);
            $this->container->instance($class, $middleware);
        }
        $methods = ['addRedirect', 'delRedirect', 'updateTemplates', 'updateRobots', 'updateLlms',
            'updateAnalytics', 'updateConfigure', 'updateModuleFields'];
        $reads = ['dashboard', 'redirects', 'templates', 'robots', 'llms', 'analytics', 'configure'];
        $controller = $this->getMockBuilder(sSeoController::class)->disableOriginalConstructor()->onlyMethods([...$methods, ...$reads])->getMock();
        foreach ($reads as $method) {
            $controller->method($method)->willReturn(new Response('read boundary'));
        }
        foreach ($methods as $method) {
            $controller->method($method)->willReturnCallback(function (): Response {
                $this->writes++;
                return new Response('write boundary');
            });
        }
        $this->container->instance(sSeoController::class, $controller);
        require dirname(__DIR__, 2) . '/src/Http/routes.php';
        $this->router->getRoutes()->refreshNameLookups();
    }

    /**
     * Build real Illuminate form/JSON requests and native session token fixtures.
     *
     * @param string $name Production route name suffix.
     * @param string $method Actual transport method.
     * @param string $credential Fixture source or malformed state.
     * @return Request In-memory request only, never sent to a server.
     * @since 1.4.0
     */
    private function request(string $name, string $method, string $credential): Request
    {
        $url = $this->router->getRoutes()->getByName('sSeo.' . $name)->uri();
        $parameters = [];
        $headers = ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest'];
        $content = null;
        if ($credential === 'body') { $parameters['_token'] = self::TOKEN; }
        if ($credential === 'wrong') { $parameters['_token'] = 'stale'; }
        if ($credential === 'empty') { $parameters['_token'] = ''; }
        if ($credential === 'array') { $parameters['_token'] = [self::TOKEN]; }
        if (in_array($credential, ['header', 'json', 'stale body with header', 'array body with header',
            'empty body with header', 'null body with header', 'stale query with header', 'missing session', 'array session', 'rotated'], true)) {
            $headers['HTTP_X_CSRF_TOKEN'] = self::TOKEN;
        }
        if ($credential === 'stale body with header') { $parameters['_token'] = 'stale'; }
        if ($credential === 'array body with header') { $parameters['_token'] = [self::TOKEN]; }
        if ($credential === 'empty body with header') { $parameters['_token'] = ''; }
        if ($credential === 'null body with header') { $parameters['_token'] = null; }
        if ($credential === 'stale query with header') { $url .= '?_token=stale'; }
        if ($credential === 'login action') { $url .= '?a=0'; }
        if ($credential === 'query') { $url .= '?_token=' . self::TOKEN; }
        if ($credential === 'missing session') { unset($_SESSION['_token']); }
        if ($credential === 'array session') { $_SESSION['_token'] = [self::TOKEN]; }
        if ($credential === 'rotated') { $_SESSION['_token'] = 'new-session-token'; }
        if ($credential === 'json') {
            $headers['CONTENT_TYPE'] = 'application/json';
            $content = json_encode(['id' => '42'], JSON_THROW_ON_ERROR);
        }
        return Request::create('/' . $url, $method, $parameters, [], [], $headers, $content);
    }
}
