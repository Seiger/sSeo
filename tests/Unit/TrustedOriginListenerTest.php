<?php

namespace Seiger\sSeo\Tests\Unit;

use EvolutionCMS\Core;
use Illuminate\Container\Container;
use Illuminate\Events\Dispatcher;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Seiger\sSeo\Tests\Fixtures\OriginRedirect\Context;
use Seiger\sSeo\Tests\Fixtures\OriginRedirect\RedirectObserved;
use Symfony\Component\HttpFoundation\Request;

require_once dirname(__DIR__) . '/Fixtures/OriginRedirect.php';

/**
 * Execute the actual canonicalization listener without HTTP, CMS or header effects.
 *
 * The fixture namespace substitutes config/container and the Core redirect boundary. The
 * production origin policy, route checks, URI normalization and listener run intact.
 *
 * @since 1.4.0
 */
class TrustedOriginListenerTest extends TestCase
{
    private mixed $events;
    private array $server;
    private array $proxies;
    private int $proxyHeaders;

    /**
     * Register the unmodified plugin into an isolated dispatcher and restoreable SAPI.
     *
     * @since 1.4.0
     */
    protected function setUp(): void
    {
        $this->events = Event::getFacadeRoot();
        $this->server = $_SERVER;
        $this->proxies = Request::getTrustedProxies();
        $this->proxyHeaders = Request::getTrustedHeaderSet();
        Request::setTrustedProxies([], 0);
        $container = new Container();
        $dispatcher = new Dispatcher($container);
        Event::swap($dispatcher);
        Context::$container = $container;
        Context::$settings = [];
        Context::$headers = [];
        Context::$redirects = [];
        Context::$core = $this->core();
        $_SERVER = ['HTTP_HOST' => 'example.test', 'REQUEST_METHOD' => 'GET', 'REQUEST_URI' => '/shop/Page',
            'SERVER_PORT' => 80, 'REMOTE_ADDR' => '198.51.100.2'];
        eval('namespace Seiger\sSeo\Tests\Fixtures\OriginRedirect; ' . substr(
            file_get_contents(dirname(__DIR__, 2) . '/plugins/sSeoPlugin.php'), 5
        ));
    }

    /**
     * Restore global state without ever sending the captured headers.
     *
     * @since 1.4.0
     */
    protected function tearDown(): void
    {
        $_SERVER = $this->server;
        Event::swap($this->events);
        Request::setTrustedProxies($this->proxies, $this->proxyHeaders);
        Context::$core = null;
        Context::$container = null;
        Context::$headers = [];
        Context::$redirects = [];
        Context::$settings = [];
    }

    /**
     * sLang can publish a language folder that differs from the locale code.
     * Older installations may leave the base URL at the installation root.
     *
     * @since 2.0.0
     */
    #[TestWith(['/shop/ua/', '/shop/ua/'])]
    #[TestWith(['/shop/ua/', '/shop/ua/?page=2'])]
    #[TestWith(['/shop/', '/shop/uk/'])]
    public function testLanguageHomeKeepsItsTrailingSlash(string $baseUrl, string $uri): void
    {
        Context::$core = $this->core(['check_sLang' => true, 'base_url' => $baseUrl]);
        Context::$core->method('getLocale')->willReturn('uk');
        $_SERVER['REQUEST_URI'] = $uri;

        self::assertSame([null], Event::dispatch('evolution.OnLoadSettings', [[]]));
        self::assertSame([], Context::$redirects);
    }

    /**
     * A document under the mapped language root still needs its friendly suffix.
     *
     * @since 2.0.0
     */
    public function testLocalizedDocumentStillGetsItsSuffix(): void
    {
        Context::$core = $this->core(['check_sLang' => true, 'base_url' => '/shop/ua/']);
        Context::$core->method('getLocale')->willReturn('uk');
        $_SERVER['REQUEST_URI'] = '/shop/ua/catalog?page=2';

        $this->expectException(RedirectObserved::class);
        $this->expectExceptionMessage('http://example.test/shop/ua/catalog.html?page=2');
        Event::dispatch('evolution.OnLoadSettings', [[]]);
    }

    /**
     * Observe production Location text and unchanged request state on allowed hosts.
     *
     * @param array $server Request overrides.
     * @param array $settings Package configuration overrides.
     * @param string $expected Exact Location argument.
     * @since 1.4.0
     */
    #[DataProvider('allowedRedirects')]
    public function testActualRedirect(array $server, array $settings, string $expected): void
    {
        $_SERVER = array_replace($_SERVER, $server);
        Context::$settings = $settings;
        $before = $_SERVER;
        try {
            Event::dispatch('evolution.OnLoadSettings', [[]]);
            $this->fail('The expected canonical redirect was not emitted.');
        } catch (RedirectObserved $observed) {
            $this->assertSame($expected, $observed->getMessage());
        }
        $this->assertSame([], Context::$headers);
        $this->assertCount(1, Context::$redirects);
        $this->assertSame([$expected, 0, 'REDIRECT_HEADER', 301], array_slice(Context::$redirects[0], 0, 4));
        $this->assertSame($before, $_SERVER);
    }

    /**
     * Retain existing canonical path/query behavior after trusted-origin selection.
     *
     * @return array<string, array{array, array, string}> Redirect cases.
     * @since 1.4.0
     */
    public static function allowedRedirects(): array
    {
        return [
            'path' => [[], [], 'http://example.test/shop/Page.html'],
            'case and default port' => [['HTTP_HOST' => 'EXAMPLE.TEST:80'], [], 'http://example.test/shop/Page.html'],
            'explicit TLS canonical' => [[], ['seiger.settings.sSeo.redirect_trusted_origins' => ['https://example.test']], 'https://example.test/shop/Page.html'],
            'www' => [[], ['seiger.settings.sSeo.manage_www' => 2], 'http://www.example.test/shop/Page.html'],
            'query fidelity' => [['REQUEST_URI' => '/shop/Page?token=AbC%2F+X&x=1&x=2&srsltid=remove'], [], 'http://example.test/shop/Page.html?token=AbC%2F+X&x=1&x=2'],
            'subdirectory front controller' => [['REQUEST_URI' => '/shop/index.php?q=a//b'], [], 'http://example.test/shop/?q=a//b'],
            'front controller path info' => [['REQUEST_URI' => '/shop/index.php/News'], [], 'http://example.test/shop/News.html'],
            'query with URL' => [['REQUEST_URI' => '/shop/About//Us?next=https://site.test/Test&SRSLTID=xyz&token=AbC+index.php%2F'], [], 'http://example.test/shop/About/Us.html?next=https://site.test/Test&token=AbC+index.php%2F'],
            'double slash path' => [['REQUEST_URI' => '//shop//Page'], [], 'http://example.test/shop/Page.html'],
            'HEAD' => [['REQUEST_METHOD' => 'HEAD'], [], 'http://example.test/shop/Page.html'],
            'encoded header data is query text' => [['REQUEST_URI' => '/shop/Page?x=%0d%0aLocation%3Aevil'], [], 'http://example.test/shop/Page.html?x=%0d%0aLocation%3Aevil'],
        ];
    }

    /**
     * A rejected authority or exempt navigation must never reach either header call.
     *
     * @param array $server Request overrides.
     * @param array $settings Package settings overrides.
     * @since 1.4.0
     */
    #[DataProvider('noRedirects')]
    public function testNoHeaderForRejectedOrExemptRequests(array $server, array $settings): void
    {
        $_SERVER = array_replace($_SERVER, $server);
        Context::$settings = $settings;
        $this->assertSame([null], Event::dispatch('evolution.OnLoadSettings', [[]]));
        $this->assertSame([], Context::$headers);
    }

    /**
     * Exercise the authorization gate plus existing method/API exclusions.
     *
     * @return array<string, array{array, array}> Nonredirecting cases.
     * @since 1.4.0
     */
    public static function noRedirects(): array
    {
        return [
            'unknown host' => [['HTTP_HOST' => 'evil.test'], []],
            'host userinfo' => [['HTTP_HOST' => 'example.test@evil.test'], []],
            'host CRLF' => [['HTTP_HOST' => "example.test\r\nX: injected"], []],
            'missing host' => [['HTTP_HOST' => null], []],
            'host spoof via untrusted proxy' => [['HTTP_HOST' => 'evil.test', 'HTTP_X_FORWARDED_HOST' => 'example.test'], []],
            'invalid explicit configuration' => [[], ['seiger.settings.sSeo.redirect_trusted_origins' => 'https://example.test']],
            'unknown explicit configuration' => [[], ['seiger.settings.sSeo.redirect_trusted_origins' => ['https://other.test']]],
            'path-safe target' => [['REQUEST_URI' => '@evil.test'], []],
            'URI CRLF' => [['REQUEST_URI' => "/shop/Page\r\nX: injected"], []],
            'POST' => [['REQUEST_METHOD' => 'POST'], []],
            'PUT' => [['REQUEST_METHOD' => 'PUT'], []],
            'DELETE' => [['REQUEST_METHOD' => 'DELETE'], []],
            'API' => [['REQUEST_URI' => '/shop/api/Page'], []],
            'configured API' => [['REQUEST_URI' => '/shop/mcp/Page'], ['seiger.settings.sSeo.redirect_skip_prefixes' => ['mcp']]],
            'root' => [['REQUEST_URI' => '/?q=a//b'], []],
            'subdirectory root' => [['REQUEST_URI' => '/shop/?q=a//b'], []],
            'image' => [['REQUEST_URI' => '/shop/photos/A.JPG?v=ABC'], []],
            'script' => [['REQUEST_URI' => '/shop/assets/App.js?next=https://site.test/'], []],
            'stylesheet' => [['REQUEST_URI' => '/shop/assets/main.css'], []],
            'font' => [['REQUEST_URI' => '/shop/fonts/title.woff2'], []],
            'sitemap' => [['REQUEST_URI' => '/shop/sitemap.xml'], []],
            'API via index' => [['REQUEST_URI' => '/shop/index.php/api/test'], []],
            'callback via index' => [['REQUEST_URI' => '/shop/index.php/payment-callback/AbC?Srsltid=keep'], []],
            'index in filename' => [['REQUEST_URI' => '/shop/assets/index.php.js'], []],
            'already canonical' => [['REQUEST_URI' => '/shop/page.html'], []],
        ];
    }

    /**
     * A legacy entry point can trigger a 404 before the HTTP request is bound.
     *
     * @since 2.0.0
     */
    public function testNotFoundBeforeHttpBootstrapSkipsRedirectRules(): void
    {
        Context::$settings['seiger.settings.sSeo.redirects_enabled'] = 1;
        self::assertFalse(Context::$container->bound('request'));
        self::assertSame([null], Event::dispatch('evolution.OnPageNotFound', [[]]));
        self::assertSame([], Context::$headers);
        self::assertSame([], Context::$redirects);
    }

    /**
     * Polluted site_url cannot become an implicit allowlist entry at the listener.
     *
     * @since 1.4.0
     */
    public function testNoRegisteredOriginIgnoresSiteUrl(): void
    {
        Context::$core = $this->core(['valid_hostnames' => '', 'site_url' => 'http://example.test/']);
        Event::dispatch('evolution.OnLoadSettings', [[]]);
        $this->assertSame([], Context::$headers);
    }

    /**
     * Spoofed forwarded proto cannot suppress a configured TLS upgrade.
     *
     * @since 1.4.0
     */
    public function testUntrustedProtoDoesNotSuppressUpgrade(): void
    {
        Context::$core = $this->core(['server_protocol' => 'https']);
        $_SERVER['HTTP_X_FORWARDED_PROTO'] = 'https';
        $_SERVER['REQUEST_URI'] = '/shop/page.html';
        try {
            Event::dispatch('evolution.OnLoadSettings', [[]]);
            $this->fail('An untrusted header suppressed the TLS redirect.');
        } catch (RedirectObserved $observed) {
            $this->assertSame('https://example.test/shop/page.html', $observed->getMessage());
        }
    }

    /**
     * Trusted TLS termination avoids loops while retaining the origin allowlist.
     *
     * @since 1.4.0
     */
    public function testTrustedProtoDoesNotLoop(): void
    {
        Context::$core = $this->core(['server_protocol' => 'https']);
        Request::setTrustedProxies(['198.51.100.2'], Request::HEADER_X_FORWARDED_PROTO);
        $_SERVER['HTTP_X_FORWARDED_PROTO'] = 'https';
        $_SERVER['REQUEST_URI'] = '/shop/page.html';
        Event::dispatch('evolution.OnLoadSettings', [[]]);
        $this->assertSame([], Context::$headers);
    }

    /**
     * Preserve opaque token paths/query while still canonicalizing WWW and TLS.
     *
     * @since 1.4.0
     */
    public function testTokenRouteAndConfiguredPrefixRemainOpaque(): void
    {
        $router = new Router(new Dispatcher(Context::$container), Context::$container);
        $router->domain('www.example.test')->get('gift/{token}', static fn () => throw new \LogicException('Route dispatched'));
        Context::$container->instance('router', $router);
        Context::$settings = ['seiger.settings.sSeo.manage_www' => 2,
            'seiger.settings.sSeo.redirect_trusted_origins' => ['https://example.test'],
            'seiger.settings.sSeo.redirect_preserve_prefixes' => ['partner/return']];
        foreach (['gift', 'payment-callback', 'partner/return', 'index.php/payment-callback'] as $path) {
            Context::$headers = [];
            Context::$redirects = [];
            $_SERVER['REQUEST_URI'] = '/shop/' . $path . '/AbC123?token=AbC%2F&x=1&x=2&srsltid=keep';
            try {
                Event::dispatch('evolution.OnLoadSettings', [[]]);
                $this->fail('The expected origin change was not emitted.');
            } catch (RedirectObserved $observed) {
                $this->assertSame('https://www.example.test' . $_SERVER['REQUEST_URI'], $observed->getMessage());
            }
        }
    }

    /**
     * Provide static CMS settings without loading any configuration file or DB.
     *
     * @param array $overrides Site configuration overrides.
     * @return Core Constructor-free CMS double.
     * @since 1.4.0
     */
    private function core(array $overrides = []): Core
    {
        $settings = $overrides + ['valid_hostnames' => 'example.test', 'server_protocol' => 'http',
            'friendly_urls' => true, 'friendly_url_suffix' => '.html'];
        $core = $this->createMock(Core::class);
        $core->method('sendRedirect')->willReturnCallback('Seiger\\sSeo\\Tests\\Fixtures\\OriginRedirect\\observeRedirect');
        $core->method('getConfig')->willReturnCallback(function (string $key, mixed $default = null) use ($settings): mixed {
            $this->assertNotSame('site_url', $key);
            return $settings[$key] ?? $default;
        });
        return $core;
    }
}
