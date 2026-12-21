<?php

namespace Seiger\sSeo\Tests\Unit;

use EvolutionCMS\Core;
use Illuminate\Container\Container;
use Illuminate\Events\Dispatcher;
use Illuminate\Routing\CompiledRouteCollection;
use Illuminate\Routing\RouteCollectionInterface;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionProperty;
use Seiger\sSeo\Support\RedirectGuard;
use Seiger\sSeo\Tests\Fixtures\OriginRedirect\Context;
use Seiger\sSeo\Tests\Fixtures\OriginRedirect\RedirectObserved;
use Symfony\Component\HttpFoundation\Request;

require_once dirname(__DIR__) . '/Fixtures/OriginRedirect.php';

/**
 * Match actual regular/cached routes and execute the real canonical listener offline.
 *
 * Route handlers always throw if dispatched. Core redirect transport is an inert fixture;
 * Core has no constructor, database, session or HTTP-server lifecycle.
 *
 * @since 1.4.0
 */
class CustomRouteCanonicalizationTest extends TestCase
{
    private array $previous;

    /**
     * Register production listeners against an isolated dispatcher and SAPI snapshot.
     *
     * @since 1.4.0
     */
    protected function setUp(): void
    {
        $this->previous = [Event::getFacadeRoot(), $_SERVER, Request::getTrustedProxies(),
            Request::getTrustedHeaderSet(), (new ReflectionClass(Context::class))->getStaticProperties()];
        Request::setTrustedProxies([], 0);
        Context::$container = new Container();
        Context::$settings = [];
        Context::$headers = [];
        Context::$redirects = [];
        $core = $this->createMock(Core::class);
        $core->method('sendRedirect')->willReturnCallback('Seiger\\sSeo\\Tests\\Fixtures\\OriginRedirect\\observeRedirect');
        $core->method('getConfig')->willReturnCallback(static fn(string $key, mixed $default = null): mixed =>
            ['valid_hostnames' => 'example.test', 'server_protocol' => 'http',
                'friendly_urls' => true, 'friendly_url_suffix' => '.html'][$key] ?? $default
        );
        Context::$core = $core;
        $_SERVER = ['HTTP_HOST' => 'example.test', 'REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/shop/Page',
            'SERVER_PORT' => 80, 'REMOTE_ADDR' => '198.51.100.2'];
        Event::swap(new Dispatcher(Context::$container));
        eval('namespace Seiger\\sSeo\\Tests\\Fixtures\\OriginRedirect; ' . substr(
            file_get_contents(dirname(__DIR__, 2) . '/plugins/sSeoPlugin.php'), 5
        ));
    }

    /**
     * Restore router fixture, events, raw SAPI and proxy policy after each case.
     *
     * @since 1.4.0
     */
    protected function tearDown(): void
    {
        [$events, $server, $proxies, $headers, $context] = $this->previous;
        Event::swap($events);
        $_SERVER = $server;
        Request::setTrustedProxies($proxies, $headers);
        foreach ($context as $name => $value) { (new ReflectionProperty(Context::class, $name))->setValue(null, $value); }
    }

    /**
     * Recognize custom owners independently of parameter spelling or route caching.
     *
     * @param string $method Method used by the real route validators.
     * @param string $uri Raw installation-relative request target.
     * @param string $base Installation prefix.
     * @param array $origins Trusted request/canonical scheme-authority pairs.
     * @param bool $expected Whether custom ownership preserves the URI.
     * @since 1.4.0
     */
    #[DataProvider('routeCases')]
    public function testRouteOwnership(string $method, string $uri, string $base, array $origins, bool $expected): void
    {
        foreach ([false, true] as $compiled) {
            [$router, $routes] = $this->routes($compiled);
            $before = $this->routeState($router);
            self::assertSame($expected, RedirectGuard::preserveUri($method, $uri, $base, $origins, [], $routes));
            self::assertSame($before, $this->routeState($router));
            self::assertNull($router->current());
            self::assertFalse(Context::$container->bound('request'));
            self::assertFalse(Context::$container->bound(Request::class));
        }
    }

    /**
     * Cover static, optional, constrained, encoded, method/domain/scheme and fallback cases.
     *
     * @return iterable<string, array{string, string, string, array, bool}>
     * @since 1.4.0
     */
    public static function routeCases(): iterable
    {
        $origin = [['http', 'example.test']];
        foreach ([
            ['GET', '/items/AbC123', '/', $origin, true],
            ['HEAD', '/shop/items/AbC123', '/shop/', $origin, true],
            ['GET', '/shop/promo/Offer', '/shop/', $origin, true],
            ['GET', '/shop/promo/offer', '/shop/', $origin, false],
            ['GET', '/shop/offers', '/shop/', $origin, true],
            ['GET', '/shop/offers/AbC', '/shop/', $origin, true],
            ['GET', '/shop/gift/AbC123', '/shop/', $origin, true],
            ['GET', '/shop/gift/Not-A-Token', '/shop/', $origin, false],
            ['GET', '/shop/items/Ab%2BC', '/shop/', $origin, true],
            ['GET', '/shop/items/Ab%2FC', '/shop/', $origin, false],
            ['GET', '/shop/encoded/Ab%2FC', '/shop/', $origin, true],
            ['GET', '/shop/encoded/Ab//C', '/shop/', $origin, true],
            ['GET', '/shop/items/AbC/', '/shop/', $origin, true],
            ['GET', '/shop/items//AbC', '/shop/', $origin, false],
            ['GET', '/shop/items/AbC?next=https://site.test/A&x=1&x=2', '/shop/', $origin, true],
            ['GET', '/shop/post-only/AbC', '/shop/', $origin, false],
            ['GET', '/shop/domain/AbC', '/shop/', $origin, false],
            ['GET', '/shop/domain/AbC', '/shop/', [...$origin, ['https', 'www.example.test']], true],
            ['GET', '/shop/secure/AbC', '/shop/', $origin, false],
            ['GET', '/shop/secure/AbC', '/shop/', [...$origin, ['https', 'example.test']], true],
            ['GET', '/shop/overlap/Help', '/shop/', $origin, true],
            ['GET', '/shop/CmsPage', '/shop/', $origin, false],
            ['GET', '/shopping/items/AbC', '/shop/', $origin, false],
            ['GET', '/shop/', '/shop/', $origin, false],
        ] as $number => $case) { yield 'route-' . $number => $case; }
    }

    /**
     * Actual custom routes retain all URI bytes even during HTTPS/WWW redirects.
     *
     * @param string $uri Raw custom target, with opaque query data.
     * @param bool $originChange Whether protocol/WWW need canonicalization.
     * @since 1.4.0
     */
    #[DataProvider('customTargets')]
    public function testListenerPreservesCustomUri(string $uri, bool $originChange): void
    {
        [$router] = $this->routes();
        Context::$container->instance('router', $router);
        Context::$settings = ['seiger.settings.sSeo.force_lowercase' => true];
        if ($originChange) {
            Context::$settings += ['seiger.settings.sSeo.manage_www' => 2,
                'seiger.settings.sSeo.redirect_trusted_origins' => ['https://example.test']];
        }
        $_SERVER['REQUEST_URI'] = $uri;
        $before = [$_SERVER, $this->routeState($router)];
        if ($originChange) {
            self::assertSame('https://www.example.test' . $uri, $this->location());
        } else {
            self::assertSame([null], Event::dispatch('evolution.OnLoadSettings', [[]]));
            self::assertSame([], Context::$headers);
        }
        self::assertSame($before, [$_SERVER, $this->routeState($router)]);
        self::assertNull($router->current());
        self::assertFalse(Context::$container->bound('request'));
    }

    /**
     * Keep case, suffix absence, repeated fields, tracking pairs and encoded data intact.
     *
     * @return iterable<string, array{string, bool}>
     * @since 1.4.0
     */
    public static function customTargets(): iterable
    {
        $query = '?code=AbC%2F+index.php&x=1&x=2&srsltid=keep&next=https://site.test/A//B';
        foreach (['items/AbC123', 'items/index.php', 'promo/Offer', 'offers/Code', 'encoded/Ab%2FC', 'encoded/Ab//C', 'overlap/Help'] as $path) {
            foreach ([false, true] as $originChange) { yield $path . '-' . (int)$originChange => ['/shop/' . $path . $query, $originChange]; }
        }
        yield 'canonical domain route' => ['/shop/domain/AbC' . $query, true];
        yield 'canonical HTTPS route' => ['/shop/secure/AbC' . $query, true];
    }

    /**
     * Only the explicit opt-in may correct the case of an existing lowercase alias.
     *
     * @param mixed $setting Explicit or malformed flag value.
     * @param string $expected Expected canonical CMS path.
     * @since 1.4.0
     */
    #[DataProvider('lowercaseSettings')]
    public function testCmsCasePolicyIsOptIn(mixed $setting, string $expected): void
    {
        [$router] = $this->routes();
        Context::$container->instance('router', $router);
        Context::$settings = ['seiger.settings.sSeo.force_lowercase' => $setting];
        Context::$core->documentListing = ['examplebrand' => 10];
        Context::$core->expects($setting === true ? self::once() : self::never())
            ->method('getDocument')->with(10, 'id,alias,privateweb', 1, 0)
            ->willReturn(['id' => 10, 'alias' => 'examplebrand', 'privateweb' => false]);
        $_SERVER['REQUEST_URI'] = '/shop/ExampleBrand?x=AbC&x=2&srsltid=remove';
        self::assertSame('http://example.test/shop/' . $expected . '?x=AbC&x=2', $this->location());
    }

    /**
     * Only native true enables alias correction; other truthy values remain disabled.
     *
     * @return iterable<string, array{mixed, string}>
     * @since 1.4.0
     */
    public static function lowercaseSettings(): iterable
    {
        foreach ([false, null, 0, 1, '1', 'false', 'true', [], ['enabled']] as $index => $flag) {
            yield 'off-' . $index => [$flag, 'ExampleBrand.html'];
        }
        yield 'explicit native true' => [true, 'examplebrand.html'];
    }

    /**
     * Exercise the actual listener with a populated, incomplete or conflicting alias map.
     * Independent suffix and tracking rules still apply when casing is preserved.
     *
     * @param string $uri Request under the installation directory.
     * @param array<string, int> $listing Exact aliases available at settings load.
     * @param string|null $target Expected path and query, or null for no redirect.
     * @since 1.4.1
     */
    #[DataProvider('unverifiedTargets')]
    public function testUnsafeCaseChangeIsSkipped(string $uri, array $listing, ?string $target): void
    {
        Context::$settings = ['seiger.settings.sSeo.force_lowercase' => true];
        Context::$core->documentListing = $listing;
        Context::$core->expects(self::never())->method('getDocument');
        $_SERVER['REQUEST_URI'] = '/shop/' . $uri;
        if ($target === null) {
            self::assertSame([null], Event::dispatch('evolution.OnLoadSettings', [[]]));
            self::assertSame([], Context::$redirects);
        } else {
            self::assertSame('http://example.test/shop/' . $target, $this->location());
        }
    }

    /**
     * An unknown destination must not turn into a permanent redirect.
     *
     * @return iterable<string, array{string, array<string, int>, string|null}>
     * @since 1.4.1
     */
    public static function unverifiedTargets(): iterable
    {
        yield 'mixed-case canonical' => ['ExampleBrand.html', ['ExampleBrand' => 10], null];
        yield 'missing lowercase target' => ['ExampleBrand', ['ExampleBrand' => 10], 'ExampleBrand.html'];
        yield 'two resources' => ['OtherBrand.html', ['OtherBrand' => 20, 'otherbrand' => 30], null];
        yield 'nested collision' => ['Shop/Item.html', ['Shop/Item' => 4, 'shop/item' => 5], null];
        yield 'unrelated branch' => ['Shop/Item.html', ['item' => 5], null];
        yield 'empty listing' => ['Unknown.html', [], null];
        yield 'invalid target ID' => ['Unknown.html', ['unknown' => 0], null];
        yield 'opaque encoded path' => ['A%2FB.html', ['a%2fb' => 5], null];
        yield 'suffix and tracking' => ['Brand?x=AbC&x=2&srsltid=x', [], 'Brand.html?x=AbC&x=2'];
    }

    /**
     * A stale listing must not publish a redirect to an unavailable or renamed document.
     *
     * @param array|false $document Result of the public document lookup.
     * @since 1.4.1
     */
    #[DataProvider('staleDocuments')]
    public function testTargetMustStillBePublicAndMatchItsAlias(array|false $document): void
    {
        Context::$settings = ['seiger.settings.sSeo.force_lowercase' => true];
        Context::$core->documentListing = ['brand' => 15];
        Context::$core->expects(self::once())->method('getDocument')->with(15, 'id,alias,privateweb', 1, 0)
            ->willReturn($document);
        $_SERVER['REQUEST_URI'] = '/shop/Brand.html';
        self::assertSame([null], Event::dispatch('evolution.OnLoadSettings', [[]]));
        self::assertSame([], Context::$redirects);
    }

    /**
     * Simulate changes between building the alias cache and reading the destination.
     *
     * @return iterable<string, array{array|false}>
     * @since 1.4.1
     */
    public static function staleDocuments(): iterable
    {
        yield 'missing or unpublished' => [false];
        yield 'renamed' => [['id' => 15, 'alias' => 'Brand', 'privateweb' => false]];
        yield 'different ID' => [['id' => 16, 'alias' => 'brand', 'privateweb' => false]];
        yield 'private' => [['id' => 15, 'alias' => 'brand', 'privateweb' => true]];
    }

    /**
     * A partial map cannot rule out a second, uncached document with the exact spelling.
     * Check the configuration before querying a plausible destination.
     *
     * @since 1.4.1
     */
    public function testIncompleteAliasMapsKeepOriginalCase(): void
    {
        foreach (['full_aliaslisting', 'aliaslistingfolder', 'friendly_alias_urls'] as $key) {
            $core = $this->createMock(Core::class);
            $core->documentListing = ['brand' => 10];
            $core->method('getConfig')->willReturnCallback(
                static fn($name, $default = null) => $name === $key ? $key !== 'friendly_alias_urls' : $default
            );
            $core->expects(self::never())->method('getDocument');
            self::assertNull(RedirectGuard::lowercaseDocumentPath($core, '/Brand/', '/', '/'));
        }
    }

    /**
     * The installation, language segment, prefix and suffix are outside the alias.
     * A failed second read must not turn into a cached permanent redirect.
     *
     * @since 1.4.1
     */
    public function testOnlyAliasCaseChangesInsideLocalizedBase(): void
    {
        $core = $this->createMock(Core::class);
        $core->documentListing = ['brand' => 10];
        $core->method('getConfig')->willReturnCallback(static fn($name, $default = null) => [
            'check_sLang' => true, 'base_url' => '/Shop/uk/', 'friendly_url_prefix' => 'Item-',
        ][$name] ?? $default);
        $core->expects(self::exactly(2))->method('getDocument')->willReturn(
            ['id' => 10, 'alias' => 'brand', 'privateweb' => 0],
            self::throwException(new \PDOException('Unavailable'))
        );
        $path = '/Shop/uk/Item-Brand.HTML';
        self::assertSame('/Shop/uk/Item-brand.HTML', RedirectGuard::lowercaseDocumentPath($core, $path, '/Shop/', '.HTML'));
        self::assertNull(RedirectGuard::lowercaseDocumentPath($core, $path, '/Shop/', '.HTML'));
        self::assertNull(RedirectGuard::lowercaseDocumentPath($core, '/Shop/Item-Brand.HTML', '/Shop/', '.HTML'));
    }

    /**
     * Preserve a canonical mixed-case document with no router and no lowercase setting.
     *
     * @since 1.4.0
     */
    public function testMixedCaseAliasDefaultDoesNotRedirect(): void
    {
        $_SERVER['REQUEST_URI'] = '/shop/ExampleBrand.html?x=AbC';
        self::assertSame([null], Event::dispatch('evolution.OnLoadSettings', [[]]));
        self::assertSame([], Context::$headers);
        $settings = require dirname(__DIR__, 2) . '/config/sSeoSettings.php';
        self::assertFalse($settings['force_lowercase']);
    }

    /**
     * Recognize the actual Evolution parser fallback flag without booting the CMS.
     *
     * @since 1.4.0
     */
    public function testEvolutionFallbackDoesNotSuppressDocumentRules(): void
    {
        $router = new \EvolutionCMS\Extensions\Router(new Dispatcher(Context::$container), Context::$container);
        $router->fallbackToParser();
        $router->get('items/{sku}', static fn() => throw new \LogicException('Route dispatched.'));
        $origins = [['http', 'example.test']];
        self::assertTrue(RedirectGuard::preserveUri('GET', '/shop/items/AbC', '/shop/', $origins, [], $router->getRoutes()));
        self::assertFalse(RedirectGuard::preserveUri('GET', '/shop/ExampleBrand', '/shop/', $origins, [], $router->getRoutes()));
        self::assertNull($router->current());
        self::assertFalse(Context::$container->bound('request'));
    }

    /**
     * Retain API/method skip precedence and explicit preservation for late registrations.
     *
     * @param string $method Raw request method.
     * @since 1.4.0
     */
    #[DataProvider('unsafeMethods')]
    public function testUnsafeMethodsRemainExempt(string $method): void
    {
        [$router] = $this->routes();
        Context::$container->instance('router', $router);
        Context::$settings = ['seiger.settings.sSeo.force_lowercase' => true,
            'seiger.settings.sSeo.redirect_trusted_origins' => ['https://example.test']];
        $_SERVER['REQUEST_METHOD'] = $method;
        $_SERVER['REQUEST_URI'] = '/shop/items/AbC123';
        self::assertSame([null], Event::dispatch('evolution.OnLoadSettings', [[]]));
        self::assertSame([], Context::$headers);
    }

    /**
     * Enumerate body-carrying or otherwise unsafe methods without dispatching routes.
     *
     * @return array<array{string}>
     * @since 1.4.0
     */
    public static function unsafeMethods(): array { return [['POST'], ['PUT'], ['PATCH'], ['DELETE'], ['OPTIONS']]; }

    /**
     * Preserve configured/callback prefixes before any registered routes are available.
     *
     * @since 1.4.0
     */
    public function testExplicitPrefixesRemainAvailableWithoutRouter(): void
    {
        $origins = [['http', 'example.test']];
        self::assertTrue(RedirectGuard::preserveUri('GET', '/shop/late/Code?x=AbC', '/shop/', $origins, ['late'], null));
        self::assertTrue(RedirectGuard::preserveUri('GET', '/shop/payment-callback/Stripe', '/shop/', $origins, [], null));
        self::assertFalse(RedirectGuard::preserveUri('GET', '/shop/later/Code', '/shop/', $origins, ['late'], null));
        Context::$settings = ['seiger.settings.sSeo.redirect_skip_prefixes' => ['items'],
            'seiger.settings.sSeo.redirect_trusted_origins' => ['https://example.test']];
        $_SERVER['REQUEST_URI'] = '/shop/items/AbC';
        self::assertSame([null], Event::dispatch('evolution.OnLoadSettings', [[]]));
        self::assertSame([], Context::$headers);
    }

    /**
     * Create actual framework collections with a CMS fallback registered before custom routes.
     *
     * @param bool $compiled Whether to use the real cached route collection implementation.
     * @return array{Router, RouteCollectionInterface} Original router plus selected probe collection.
     * @since 1.4.0
     */
    private function routes(bool $compiled = false): array
    {
        $router = new Router(new Dispatcher(Context::$container), Context::$container);
        $handler = static fn() => throw new \LogicException('A canonicalization probe dispatched a handler.');
        $router->fallback($handler)->name('cms-fallback');
        $router->get('items/{sku}', $handler)->name('sku');
        $router->get('promo/Offer', $handler)->name('static');
        $router->get('offers/{code?}', $handler)->name('optional');
        $router->get('gift/{token}', $handler)->where('token', '[A-Za-z0-9]+')->name('token');
        $router->get('encoded/{path}', $handler)->where('path', '.*')->name('encoded');
        $router->post('post-only/{code}', $handler)->name('post-only');
        $router->domain('www.example.test')->get('domain/{code}', $handler)->name('domain');
        $router->addRoute(['GET', 'HEAD'], 'secure/{code}', ['uses' => $handler, 'https'])->name('secure');
        $router->get('overlap/Help', $handler)->name('help');
        $router->get('overlap/{token}', $handler)->name('wildcard');
        $routes = $router->getRoutes();
        if ($compiled) {
            $data = $routes->compile();
            $routes = (new CompiledRouteCollection($data['compiled'], $data['attributes']))->setRouter($router)->setContainer(Context::$container);
        }
        return [$router, $routes];
    }

    /**
     * Snapshot shared route compilation/parameter state without binding or serializing closures.
     *
     * @param Router $router Registered routes being probed.
     * @return array State that must not be modified by preserveUri().
     * @since 1.4.0
     */
    private function routeState(Router $router): array
    {
        $state = [];
        foreach ($router->getRoutes() as $route) {
            $state[] = [(new ReflectionProperty($route, 'compiled'))->getValue($route),
                (new ReflectionProperty($route, 'parameters'))->getValue($route), $route->getAction(), $route->defaults];
        }
        return $state;
    }

    /**
     * Observe exactly one Core redirect delegation without sending headers or dying.
     *
     * @return string Captured absolute Location target.
     * @since 1.4.0
     */
    private function location(): string
    {
        try {
            Event::dispatch('evolution.OnLoadSettings', [[]]);
            self::fail('An expected canonical redirect was not emitted.');
        } catch (RedirectObserved $observed) {
            self::assertSame([], Context::$headers);
            self::assertCount(1, Context::$redirects);
            self::assertSame([$observed->getMessage(), 0, 'REDIRECT_HEADER', 301], array_slice(Context::$redirects[0], 0, 4));
            return $observed->getMessage();
        }
    }
}
