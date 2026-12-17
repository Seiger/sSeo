<?php

namespace Seiger\sSeo\Tests\Unit;

use EvolutionCMS\Core;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\SQLiteConnection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Seiger\sSeo\Support\TrustedOrigin;
use Symfony\Component\HttpFoundation\Request;

/**
 * Verify the origin boundary with real HttpFoundation and memory-only registrations.
 *
 * Request metadata is inert data; DNS, HTTP, CMS bootstrap and a site DB are unused.
 *
 * @since 1.4.0
 */
class TrustedOriginTest extends TestCase
{
    private array $proxies;
    private int $headers;

    /**
     * Isolate the host application's static proxy configuration for each test.
     *
     * @since 1.4.0
     */
    protected function setUp(): void
    {
        $this->proxies = Request::getTrustedProxies();
        $this->headers = Request::getTrustedHeaderSet();
        Request::setTrustedProxies([], 0);
    }

    /**
     * Restore proxy trust without changing application or session state.
     *
     * @since 1.4.0
     */
    protected function tearDown(): void
    {
        Request::setTrustedProxies($this->proxies, $this->headers);
    }

    /**
     * Resolve configured origins while retaining WWW, TLS, IDN and port semantics.
     *
     * @param array $server Request overrides.
     * @param array $origins Registered canonical origins.
     * @param int $www WWW setting.
     * @param string $expected Canonical origin.
     * @param bool $redirect Whether the origin itself needs a redirect.
     * @since 1.4.0
     */
    #[DataProvider('accepted')]
    public function testRegisteredOrigins(array $server, array $origins, int $www, string $expected, bool $redirect): void
    {
        $server += ['HTTP_HOST' => 'example.test', 'REQUEST_URI' => '/page', 'SERVER_PORT' => 80];
        $before = $server;
        $result = TrustedOrigin::resolve($server, $origins, $www);
        $this->assertNotNull($result);
        $this->assertSame($expected, $result['origin']);
        $this->assertSame($redirect, $result['redirect']);
        $this->assertSame($before, $server);
    }

    /**
     * Supply exact registered authorities and their permitted WWW counterparts.
     *
     * @return array<string, array{array, array, int, string, bool}> Accepted origins.
     * @since 1.4.0
     */
    public static function accepted(): array
    {
        return [
            'HTTP' => [[], ['http://example.test'], 0, 'http://example.test', false],
            'TLS upgrade' => [[], ['https://example.test'], 0, 'https://example.test', true],
            'TLS already' => [['HTTPS' => 'on'], ['https://example.test'], 0, 'https://example.test', false],
            'case' => [['HTTP_HOST' => 'EXAMPLE.TEST'], ['HTTP://Example.Test/'], 0, 'http://example.test', false],
            'remove www with world' => [['HTTP_HOST' => 'WWW.WORLD.TEST'], ['http://www.world.test'], 1, 'http://world.test', true],
            'add www' => [[], ['http://example.test'], 2, 'http://www.example.test', true],
            'registered www permits bare counterpart' => [[], ['http://www.example.test'], 2, 'http://www.example.test', true],
            'registered bare permits www counterpart' => [['HTTP_HOST' => 'www.example.test'], ['http://example.test'], 1, 'http://example.test', true],
            'keep registered www' => [['HTTP_HOST' => 'www.example.test'], ['http://www.example.test'], 0, 'http://www.example.test', false],
            'default HTTP port' => [['HTTP_HOST' => 'example.test:80'], ['http://example.test:80'], 0, 'http://example.test', false],
            'default HTTPS port' => [['HTTP_HOST' => 'example.test:443', 'HTTPS' => 'on'], ['https://example.test:443'], 0, 'https://example.test', false],
            'HTTP port to HTTPS default' => [['HTTP_HOST' => 'example.test:80'], ['https://example.test'], 0, 'https://example.test', true],
            'custom port' => [['HTTP_HOST' => 'example.test:8080'], ['http://example.test:8080'], 0, 'http://example.test:8080', false],
            'custom TLS port' => [['HTTP_HOST' => 'example.test:8443', 'HTTPS' => 'on'], ['https://example.test:8443'], 0, 'https://example.test:8443', false],
            'zero padded port' => [['HTTP_HOST' => 'example.test:00080'], ['http://example.test'], 0, 'http://example.test', false],
            'IPv4 without www' => [['HTTP_HOST' => '192.0.2.1'], ['http://192.0.2.1'], 2, 'http://192.0.2.1', false],
            'IPv6 normalized' => [['HTTP_HOST' => '[2001:0db8::1]:8443', 'HTTPS' => 'on'], ['https://[2001:db8::1]:8443'], 2, 'https://[2001:db8::1]:8443', false],
            'localhost' => [['HTTP_HOST' => 'localhost:8080'], ['http://localhost:8080'], 0, 'http://localhost:8080', false],
            'IDN request' => [['HTTP_HOST' => 'bücher.example'], ['http://xn--bcher-kva.example'], 0, 'http://xn--bcher-kva.example', false],
            'IDN registration' => [['HTTP_HOST' => 'xn--bcher-kva.example'], ['http://bücher.example'], 0, 'http://xn--bcher-kva.example', false],
            'nontransitional IDNA' => [['HTTP_HOST' => 'xn--zca.example'], ['http://ß.example'], 0, 'http://xn--zca.example', false],
            'multiple sites' => [['HTTP_HOST' => 'shop.test'], ['https://example.test', 'https://shop.test'], 0, 'https://shop.test', true],
            'duplicate normalization' => [[], ['https://EXAMPLE.test:443/', 'https://example.test'], 0, 'https://example.test', true],
            'server TLS metadata' => [['REQUEST_SCHEME' => 'https'], ['https://example.test'], 0, 'https://example.test', false],
            'encoded query stays inert' => [['REQUEST_URI' => '/page?next=%0d%0aLocation%3Ahttps%3A%2F%2Fevil.test'], ['http://example.test'], 0, 'http://example.test', false],
        ];
    }

    /**
     * Refuse malformed, unregistered and browser-ambiguous Host values.
     *
     * @param mixed $host Untrusted Host value.
     * @since 1.4.0
     */
    #[DataProvider('rejectedHosts')]
    public function testInvalidOrUnknownHosts(mixed $host): void
    {
        $this->assertNull(TrustedOrigin::resolve(['HTTP_HOST' => $host, 'REQUEST_URI' => '/page'], ['http://example.test']));
    }

    /**
     * Include suffix tricks, userinfo, separators, controls and noncanonical IPs.
     *
     * @return array<string, array{mixed}> Host boundary cases.
     * @since 1.4.0
     */
    public static function rejectedHosts(): array
    {
        $values = [
            'unknown' => 'evil.test', 'suffix' => 'example.test.evil.test', 'userinfo' => 'example.test@evil.test',
            'reverse userinfo' => 'evil.test@example.test', 'scheme' => 'https://example.test',
            'slash' => 'example.test/path', 'backslash' => 'example.test\\evil.test',
            'query' => 'example.test?next=evil', 'fragment' => 'example.test#evil',
            'percent encoding' => 'example%2etest', 'space' => ' example.test', 'tab' => "example.test\t",
            'CRLF' => "example.test\r\nLocation: https://evil.test", 'NUL' => "example.test\0",
            'empty port' => 'example.test:', 'zero port' => 'example.test:0', 'overflow port' => 'example.test:65536',
            'non-numeric port' => 'example.test:8e3', 'negative port' => 'example.test:-1',
            'unregistered port' => 'example.test:8080', 'trailing dot' => 'example.test.',
            'list' => 'evil.test,example.test', 'underscore' => 'some_host.example',
            'compact IPv4' => '127.1', 'octal IPv4' => '0177.0.0.1', 'hexadecimal IPv4' => '0x7f000001',
            'IPv6 zone' => '[fe80::1%25eth0]', 'unbracketed IPv6' => '2001:db8::1',
            'invalid IPv6' => '[not-an-IP]', 'bad UTF8' => "exam\xffple.test", 'missing' => null,
            'array' => ['example.test'], 'integer' => 42, 'empty' => '', 'oversized' => str_repeat('a', 1025),
        ];
        return array_map(static fn (mixed $host): array => [$host], $values);
    }

    /**
     * Untrusted configuration cannot supply a repaired or ambiguous destination.
     *
     * @param array $origins Operator configuration under validation.
     * @since 1.4.0
     */
    #[DataProvider('badRegistrations')]
    public function testInvalidOrigins(array $origins): void
    {
        $this->assertNull(TrustedOrigin::resolve(['HTTP_HOST' => 'example.test', 'REQUEST_URI' => '/'], $origins));
    }

    /**
     * Reject non-HTTP schemes, paths and conflicting canonical scheme choices.
     *
     * @return array<string, array{array}> Invalid origin sets.
     * @since 1.4.0
     */
    public static function badRegistrations(): array
    {
        return ['none' => [[]], 'FTP' => [['ftp://example.test']], 'schemeless' => [['//example.test']],
            'path' => [['https://example.test/shop/']], 'query' => [['https://example.test?x=1']],
            'fragment' => [['https://example.test#x']], 'userinfo' => [['https://user@example.test']],
            'wildcard' => [['https://*.example.test']], 'whitespace' => [[' https://example.test']],
            'nested' => [[['https://example.test'], null, 42]],
            'ambiguous' => [['http://example.test', 'https://example.test']],
            'invalid scheme' => [['javascript:example.test']]];
    }

    /**
     * A request target must remain a header-safe path, never userinfo or a URL.
     *
     * @param mixed $uri Raw target value.
     * @since 1.4.0
     */
    #[DataProvider('badTargets')]
    public function testInvalidRequestTargets(mixed $uri): void
    {
        $this->assertNull(TrustedOrigin::resolve(['HTTP_HOST' => 'example.test', 'REQUEST_URI' => $uri], ['http://example.test']));
    }

    /**
     * Supply literal unsafe targets; encoded query data is tested separately.
     *
     * @return array<array{mixed}> Invalid raw targets.
     * @since 1.4.0
     */
    public static function badTargets(): array
    {
        return [['@evil.test'], ['https://evil.test/path'], ["/page\r\nX: value"], ['/a b'], ['/\\evil'], [''], [null], [[]]];
    }

    /**
     * Only the configured proxy IP and header mask may change effective origin.
     *
     * @since 1.4.0
     */
    public function testProxyTrustAndHeaderMask(): void
    {
        $server = ['HTTP_HOST' => 'example.test', 'REQUEST_URI' => '/', 'REMOTE_ADDR' => '192.0.2.10',
            'HTTP_X_FORWARDED_PROTO' => 'https', 'HTTP_X_FORWARDED_HOST' => 'evil.test'];
        $origins = ['https://example.test'];
        $this->assertTrue(TrustedOrigin::resolve($server, $origins)['redirect']);
        Request::setTrustedProxies(['192.0.2.0/24'], Request::HEADER_X_FORWARDED_PROTO);
        $this->assertFalse(TrustedOrigin::resolve($server, $origins)['redirect']);
        Request::setTrustedProxies(['198.51.100.1'], Request::HEADER_X_FORWARDED_PROTO);
        $this->assertTrue(TrustedOrigin::resolve($server, $origins)['redirect']);
        Request::setTrustedProxies(['192.0.2.10'], 0);
        $this->assertTrue(TrustedOrigin::resolve($server, $origins)['redirect']);
        Request::setTrustedProxies(['192.0.2.10'], Request::HEADER_X_FORWARDED_HOST | Request::HEADER_X_FORWARDED_PROTO);
        $this->assertNull(TrustedOrigin::resolve($server, $origins));
    }

    /**
     * A properly trusted external host/port replaces a reverse proxy's internal host.
     *
     * @since 1.4.0
     */
    public function testTrustedForwardedHostPortAndConflicts(): void
    {
        $mask = Request::HEADER_X_FORWARDED_HOST | Request::HEADER_X_FORWARDED_PROTO | Request::HEADER_X_FORWARDED_PORT;
        Request::setTrustedProxies(['192.0.2.10'], $mask);
        $server = ['HTTP_HOST' => 'backend.internal:8080', 'REQUEST_URI' => '/', 'REMOTE_ADDR' => '192.0.2.10',
            'HTTP_X_FORWARDED_HOST' => 'example.test', 'HTTP_X_FORWARDED_PROTO' => 'https', 'HTTP_X_FORWARDED_PORT' => '443'];
        $result = TrustedOrigin::resolve($server, ['https://example.test']);
        $this->assertSame('https://example.test', $result['origin']);
        $this->assertFalse($result['redirect']);
        $server['HTTP_X_FORWARDED_PORT'] = '8443';
        $this->assertNull(TrustedOrigin::resolve($server, ['https://example.test']));
        Request::setTrustedProxies(['192.0.2.10'], $mask | Request::HEADER_FORWARDED);
        $server['HTTP_FORWARDED'] = 'host=evil.test;proto=http';
        $this->assertNull(TrustedOrigin::resolve($server, ['https://example.test']));
    }

    /**
     * Standard Forwarded follows the same trusted proxy/IP boundary as X headers.
     *
     * @since 1.4.0
     */
    public function testStandardForwardedHeaderRequiresTrust(): void
    {
        $server = ['HTTP_HOST' => 'backend.internal:8080', 'REQUEST_URI' => '/', 'REMOTE_ADDR' => '192.0.2.10',
            'HTTP_FORWARDED' => 'for=198.51.100.20;proto=https;host="example.test:443"'];
        $this->assertNull(TrustedOrigin::resolve($server, ['https://example.test']));
        Request::setTrustedProxies(['192.0.2.10'], Request::HEADER_FORWARDED);
        $result = TrustedOrigin::resolve($server, ['https://example.test']);
        $this->assertSame('https://example.test', $result['origin']);
        $this->assertFalse($result['redirect']);
    }

    /**
     * Derived WWW names must still fit the DNS authority validation limits.
     *
     * @since 1.4.0
     */
    public function testWwwDoesNotCreateAnOverlongHost(): void
    {
        $host = str_repeat('a', 63) . '.' . str_repeat('b', 63) . '.' . str_repeat('c', 63) . '.' . str_repeat('d', 61);
        $server = ['HTTP_HOST' => $host, 'REQUEST_URI' => '/'];
        $this->assertNotNull(TrustedOrigin::resolve($server, ['http://' . $host]));
        $this->assertNull(TrustedOrigin::resolve($server, ['http://' . $host], 2));
    }

    /**
     * Request-derived site_url must never fill an empty trust registry.
     *
     * @since 1.4.0
     */
    public function testAutomaticSourcesExcludeRequestDerivedSiteUrl(): void
    {
        $core = $this->core(['site_url' => 'https://evil.test/', 'server_protocol' => 'https']);
        $this->assertSame([], TrustedOrigin::configured($core->getConfig(...), []));
        $core = $this->core(['valid_hostnames' => ' example.test, www.example.test:8443 ', 'server_protocol' => 'https']);
        $this->assertSame(['https://example.test', 'https://www.example.test:8443'], TrustedOrigin::configured($core->getConfig(...), []));
        $this->assertSame([], TrustedOrigin::configured($core->getConfig(...), 'https://evil.test'));
        $core->expects($this->never())->method('getConfig');
        $this->assertSame(['http://explicit.test'], TrustedOrigin::configured($core->getConfig(...), ['http://explicit.test']));
    }

    /**
     * Active persisted multisite domains supplement the configured CMS hosts only.
     *
     * @since 1.4.0
     */
    public function testMultisiteRegistrationsAndMissingTable(): void
    {
        $db = DB::getFacadeRoot();
        $schema = Schema::getFacadeRoot();
        $connection = new SQLiteConnection(new PDO('sqlite::memory:'), '', 'origin_test_');
        DB::swap($connection);
        Schema::swap($connection->getSchemaBuilder());
        try {
            $core = $this->core(['check_sMultisite' => true, 'server_protocol' => 'https']);
            $this->assertSame([], TrustedOrigin::configured($core->getConfig(...), []));
            Schema::create('s_multisites', static function (Blueprint $table): void {
                $table->integer('active');
                $table->string('domain');
            });
            DB::table('s_multisites')->insert([
                ['active' => 1, 'domain' => 'shop.test'], ['active' => 0, 'domain' => 'disabled.test'],
            ]);
            $this->assertSame(['https://shop.test'], TrustedOrigin::configured($core->getConfig(...), []));
            $this->assertSame(['http://explicit.test'], TrustedOrigin::configured($core->getConfig(...), ['http://explicit.test']));
        } finally {
            $connection->disconnect();
            DB::swap($db);
            Schema::swap($schema);
        }
    }

    /**
     * Supply static CMS settings without constructing or bootstrapping the CMS.
     *
     * @param array $settings Operator-controlled configuration fixture.
     * @return Core Constructor-free settings double.
     * @since 1.4.0
     */
    private function core(array $settings): Core
    {
        $core = $this->createMock(Core::class);
        $core->method('getConfig')->willReturnCallback(function (string $key, mixed $default = null) use ($settings): mixed {
            $this->assertNotSame('site_url', $key);
            return $settings[$key] ?? $default;
        });
        return $core;
    }
}
