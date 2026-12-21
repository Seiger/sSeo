<?php

namespace Seiger\sSeo\Tests\Unit;

use EvolutionCMS\Core;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Seiger\sSeo\Support\CanonicalUrl;
use Symfony\Component\HttpFoundation\Request;

/**
 * Execute the owning Core's pure site-URL bootstrap excerpt without booting a CMS.
 *
 * Each child owns its constants and synthetic SAPI metadata. Only the Host/scheme
 * calculation block is evaluated, with is_cli replaced to exercise its web branch.
 * This proves code provenance, not production configuration or exploitability.
 *
 * @since 1.4.0
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
class CanonicalProvenanceTest extends TestCase
{
    /**
     * Show when Core site_url can reflect a request and why metadata must validate separately.
     *
     * @param string $hostnames Operator hostname list.
     * @param string $host Synthetic raw Host.
     * @param string|null $forwarded Synthetic untrusted forwarded scheme.
     * @param string $expectedSiteUrl Actual Core excerpt result.
     * @param string|null $expectedOrigin Separately registered canonical result.
     * @since 1.4.0
     */
    #[DataProvider('contexts')]
    public function testActualCoreBootstrapProvenance(string $hostnames, string $host, ?string $forwarded, string $expectedSiteUrl, ?string $expectedOrigin): void
    {
        self::assertFalse(defined('EVO_SITE_URL'));
        define('EVO_SITE_HOSTNAMES', $hostnames);
        define('EVO_BASE_URL', '/shop/');
        define('HTTPS_PORT', 443);
        $_SERVER = ['HTTP_HOST' => $host, 'SERVER_PORT' => 80, 'HTTPS' => 'off', 'REQUEST_URI' => '/shop/Page'];
        if ($forwarded !== null) { $_SERVER['HTTP_X_FORWARDED_PROTO'] = $forwarded; }
        $root = dirname((new ReflectionClass(Core::class))->getFileName(), 2);
        $source = file_get_contents($root . '/includes/define.inc.php');
        $start = strpos($source, "if (!defined('EVO_SITE_URL')) {");
        self::assertNotFalse($start);
        $endMarker = "\nunset(\$site_url);";
        $end = strpos($source, $endMarker, $start);
        self::assertNotFalse($end);
        $block = substr($source, $start, $end + strlen($endMarker) - $start);
        eval('namespace Seiger\\sSeo\\Tests\\Fixtures\\CanonicalBootstrap; function is_cli(): bool { return false; } ' . $block);
        self::assertSame($expectedSiteUrl, EVO_SITE_URL);

        Request::setTrustedProxies([], 0);
        $request = Request::create('http://' . $host . '/shop/Page', server: $_SERVER);
        $registrations = $hostnames === '' ? [] : ['http://' . $hostnames];
        self::assertSame($expectedOrigin, CanonicalUrl::ownOrigin($request, $registrations, 0, false, '/shop/Page'));
    }

    /**
     * Cover unregistered request authority, pinned fallback and raw forwarded-scheme provenance.
     *
     * @return array<string, array{string, string, string|null, string, string|null}>
     * @since 1.4.0
     */
    public static function contexts(): array
    {
        return [
            'no registration' => ['', 'foreign.test:9080', null, 'http://foreign.test:9080/shop/', null],
            'registered fallback' => ['registered.test', 'foreign.test:9080', null, 'http://registered.test/shop/', null],
            'raw forwarded scheme' => ['registered.test', 'registered.test', 'https', 'https://registered.test/shop/', 'http://registered.test'],
        ];
    }
}
