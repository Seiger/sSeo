<?php

namespace Seiger\sSeo\Tests\Unit;

use Illuminate\Http\Request;
use Illuminate\Routing\Redirector;
use Illuminate\Routing\RouteCollection;
use Illuminate\Routing\UrlGenerator;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Seiger\sSeo\Support\ManagerReturnTarget;

/**
 * Check actual back() provenance and manager-only returns without any application.
 *
 * Requests and session stores are memory-only; proxy trust is restored per test.
 * No HTTP, DNS, native session handler or installed site configuration is used.
 *
 * @since 1.4.0
 */
class ManagerReturnTargetTest extends TestCase
{
    private array $proxyState;

    /** Install isolated proxy trust without changing an application's policy. @since 1.4.0 */
    protected function setUp(): void
    {
        $this->proxyState = [Request::getTrustedProxies(), Request::getTrustedHeaderSet()];
        Request::setTrustedProxies([], 0);
    }

    /** Restore the exact global HttpFoundation proxy policy. @since 1.4.0 */
    protected function tearDown(): void
    {
        Request::setTrustedProxies(...$this->proxyState);
    }

    /**
     * Preserve safe path/query/fragment bytes while emitting no URL authority.
     *
     * @param mixed $referer Browser header candidate, or null for session fallback.
     * @param mixed $previous Memory session candidate, including malformed values.
     * @param string $expected Relative manager Location.
     * @since 1.4.0
     */
    #[DataProvider('returns')]
    public function testManagerReturn(mixed $referer, mixed $previous, string $expected): void
    {
        $request = $this->request($referer, $previous);
        self::assertSame($expected, ManagerReturnTarget::resolve($request,
            'https://request-derived-or-configured.test/shop/Backend/', ['https://example.test']));
    }

    /**
     * Cover native precedence, directory boundaries, entities and path reinterpretation.
     *
     * @return iterable<string, array{mixed, mixed, string}> Offline return candidates.
     * @since 1.4.0
     */
    public static function returns(): iterable
    {
        $root = '/shop/Backend/';
        foreach (['/shop/Backend/', '/shop/Backend',
            '/shop/Backend/index.php?a=27&id=42#Seo',
            '/shop/Backend/index.php?a=112&id=7&get=sseoproduct&i=42&_token=fixture',
            '/shop/Backend/index.php?q=Ab%2F+Y&q=2#Part',
            '/shop/Backend/index.php?q=&amp;other=1&#13;literal',
            '/shop/Backend/custom%2ephp?q=1'] as $path) {
            yield 'relative ' . $path => [$path, null, $path];
            yield 'absolute ' . $path => ['https://EXAMPLE.TEST:443' . $path, null, $path];
        }
        yield 'session previous' => [null, 'https://example.test/shop/Backend/index.php?a=27', '/shop/Backend/index.php?a=27'];
        yield 'empty referer uses session' => ['', '/shop/Backend/index.php?a=27', '/shop/Backend/index.php?a=27'];
        yield 'header wins over session' => ['/shop/Backend/header', '/shop/Backend/session', '/shop/Backend/header'];
        yield 'bad header does not use session' => ['https://other.test/shop/Backend/header', '/shop/Backend/session', $root];
        yield 'no candidates' => [null, null, $root];
        yield 'array session' => [null, ['/shop/Backend/'], $root];
        yield 'numeric session' => [null, 42, $root];
        foreach (['https://other.test/shop/Backend/index.php', 'http://example.test/shop/Backend/',
            'https://example.test:444/shop/Backend/', '//other.test/shop/Backend/',
            'https://example.test@other.test/shop/Backend/', 'https://user@example.test/shop/Backend/',
            '/shop/Backend.evil/index.php', '/shop/backend/index.php', '/Backend/index.php',
            '/shop/Backend/../outside', '/shop/Backend/x/../../outside', '/shop/Backend/./index.php',
            '/shop/Backend/%2e%2e/outside', '/shop/Backend/%2E./outside',
            '/shop/Backend/%252e%252e/outside', '/shop/Backend/%2foutside', '/shop/Backend/%5coutside',
            '/shop/Backend/%3fquery', '/shop/Backend/%23fragment',
            '/shop/Backend/\\outside', '/shop/Backend/index.php?x=%0d%0a', '/shop/Backend/bad%',
            '/shop/sseo/modulesave', '/public/page', '/', '?a=27', 'index.php?a=27', '#section',
            'javascript:marker', 'https&colon;//other.test/shop/Backend/', "\n/shop/Backend/", ' /shop/Backend/ '] as $candidate) {
            yield 'reject ' . $candidate => [$candidate, null, $root];
        }
    }

    /**
     * Fallback is safe even with no session or origin registrations; relative paths need no Host.
     *
     * @since 1.4.0
     */
    public function testMissingRegistrationsOrUnknownHost(): void
    {
        $request = $this->request('https://example.test/shop/Backend/index.php', null);
        self::assertSame('/shop/Backend/', ManagerReturnTarget::resolve($request, '/shop/Backend/', []));
        self::assertSame('/shop/Backend/', ManagerReturnTarget::resolve($request, '/shop/Backend/', ['https://other.test']));
        $request->headers->set('referer', '/shop/Backend/index.php');
        self::assertSame('/shop/Backend/index.php', ManagerReturnTarget::resolve($request, '/shop/Backend/', []));
        self::assertSame('/shop/Backend/', ManagerReturnTarget::resolve(Request::create('/sseo/modulesave', 'POST'), '/shop/Backend/', []));
    }

    /**
     * A sibling registration does not authorize leaving the current manager origin.
     *
     * @since 1.4.0
     */
    public function testRegisteredSiblingAndWwwOrigins(): void
    {
        $request = $this->request('https://other.test/shop/Backend/index.php', null);
        self::assertSame('/shop/Backend/', ManagerReturnTarget::resolve($request, '/shop/Backend/',
            ['https://example.test', 'https://other.test']));
        $request->server->set('HTTP_HOST', 'www.example.test');
        $request->headers->set('referer', 'https://www.example.test/shop/Backend/index.php');
        self::assertSame('/shop/Backend/index.php', ManagerReturnTarget::resolve($request, '/shop/Backend/', ['https://example.test'], 1));
        $request->headers->set('referer', 'https://example.test/shop/Backend/index.php');
        self::assertSame('/shop/Backend/', ManagerReturnTarget::resolve($request, '/shop/Backend/', ['https://example.test'], 1));
    }

    /**
     * Use existing forwarded-header trust, without registering it inside the policy.
     *
     * @since 1.4.0
     */
    public function testTrustedProxyOrigin(): void
    {
        $request = $this->request('https://example.test/shop/Backend/index.php', null);
        $request->server->set('HTTPS', 'off');
        $request->server->set('SERVER_PORT', 80);
        $request->server->set('HTTP_X_FORWARDED_PROTO', 'https');
        $request->server->set('REMOTE_ADDR', '192.0.2.10');
        self::assertSame('/shop/Backend/', ManagerReturnTarget::resolve($request, '/shop/Backend/', ['https://example.test']));
        Request::setTrustedProxies(['192.0.2.10'], Request::HEADER_X_FORWARDED_PROTO);
        self::assertSame('/shop/Backend/index.php', ManagerReturnTarget::resolve($request, '/shop/Backend/', ['https://example.test']));
    }

    /**
     * The real Redirector prioritizes Referer over session, then uses a request-root fallback.
     *
     * @since 1.4.0
     */
    public function testActualBackSourceAndUnsafeRequestRootFallback(): void
    {
        $request = $this->request('https://other.test/Page', '/shop/Backend/session');
        $generator = new UrlGenerator(new RouteCollection(), $request);
        $generator->setSessionResolver(fn () => $request->session());
        $redirector = new Redirector($generator);
        self::assertSame('https://other.test/Page', $redirector->back()->getTargetUrl());
        $request->headers->remove('referer');
        self::assertSame('/shop/Backend/session', $redirector->back()->getTargetUrl());
        $request->session()->forget('_previous');
        self::assertSame('https://example.test', $redirector->back()->getTargetUrl());
        self::assertSame('/shop/Backend/', ManagerReturnTarget::resolve($request, '/shop/Backend/', []));
    }

    /**
     * Refuse unusable Core configuration rather than constructing a fallback from Host.
     *
     * @param mixed $root Malformed manager configuration.
     * @since 1.4.0
     */
    #[DataProvider('badRoots')]
    public function testInvalidManagerConfiguration(mixed $root): void
    {
        $this->expectException(InvalidArgumentException::class);
        ManagerReturnTarget::resolve($this->request(null, null), $root, []);
    }

    /**
     * Require a non-root, bounded directory without repaired/encoded traversal.
     *
     * @return array<array{mixed}> Invalid manager constants.
     * @since 1.4.0
     */
    public static function badRoots(): array
    {
        return [[null], [[]], [''], ['/'], ['manager/'], ['//other.test/manager/'],
            ['https://user@other.test/manager/'], ['https://example.test/manager'],
            ['/shop/../manager/'], ['/shop/%2e%2e/manager/'], ['/shop%2fmanager/'],
            ['/manager/?a=1'], ['/manager/#fragment'], ["/manager/\n"]];
    }

    /**
     * Assemble native request and session candidates without starting any handler.
     *
     * @param mixed $referer Header value supplied by the test.
     * @param mixed $previous Session previous URL; not assumed to have a valid type.
     * @return Request In-process POST with a memory-only Store.
     * @since 1.4.0
     */
    private function request(mixed $referer, mixed $previous): Request
    {
        $request = Request::create('https://example.test/shop/sseo/modulesave', 'POST');
        if ($referer !== null) { $request->headers->set('referer', $referer); }
        $session = new Store('sseo-return-fixture', new ArraySessionHandler(120));
        $session->put('_previous.url', $previous);
        $request->setLaravelSession($session);
        return $request;
    }
}
