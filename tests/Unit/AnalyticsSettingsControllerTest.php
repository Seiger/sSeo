<?php

namespace Seiger\sSeo\Tests\Unit;

use EvolutionCMS\Core;
use Illuminate\Http\Request;
use Illuminate\Routing\Redirector;
use Illuminate\Routing\Route;
use Illuminate\Routing\RouteCollection;
use Illuminate\Routing\UrlGenerator;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Collection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Seiger\sSeo\Controllers\sSeoController;
use Seiger\sSeo\Tests\Fixtures\ResourceSeo\Context;
use Seiger\sSeo\Tests\Fixtures\TemplateTransport\Context as Transport;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

require_once dirname(__DIR__) . '/Fixtures/ResourceSeoContext.php';
require_once dirname(__DIR__) . '/Fixtures/TemplateTransport.php';

/** Exercise actual Analytics validation, navigation and atomic saves without CMS or site DB startup. @since 1.4.0 */
class AnalyticsSettingsControllerTest extends TestCase
{
    private array $previous;
    private Store $store;

    /** Bind only explicit manager credentials and an array-backed session/route. @since 1.4.0 */
    protected function setUp(): void
    {
        $this->previous = [Context::$core, Context::$request, Transport::$redirector, Transport::$flash, Transport::$diagnostics];
        Transport::$flash = []; Transport::$diagnostics = [];
        Context::$core = $this->core();
        $this->request([]);
    }

    /** Restore shared fixture services after every request. @since 1.4.0 */
    protected function tearDown(): void
    {
        [Context::$core, Context::$request, Transport::$redirector, Transport::$flash, Transport::$diagnostics] = $this->previous;
    }

    /** A malformed body cannot reach config persistence, navigation or cache clearing. @since 1.4.0 */
    #[DataProvider('invalidPosts')]
    public function testShapeFailureHasNoEffects(array $body, array $sites): void
    {
        $this->request($body);
        $controller = $this->controller($sites, ['saveSettings', 'settingsWriter', 'editorRedirect']);
        foreach (['saveSettings', 'settingsWriter', 'editorRedirect'] as $method) { $controller->expects(self::never())->method($method); }
        try { $controller->updateAnalytics(); self::fail('Expected invalid Analytics input'); }
        catch (UnprocessableEntityHttpException $exception) {
            self::assertSame(422, $exception->getStatusCode());
            self::assertSame('sSeo::global.analytics_invalid_input', $exception->getMessage());
        }
        self::assertSame([], $this->store->all()); self::assertSame([], Transport::$diagnostics);
    }

    /** @return iterable<string,array{array,array}> Known/unknown keys and all uncoercible field types. @since 1.4.0 */
    public static function invalidPosts(): iterable
    {
        yield 'empty' => [[], []]; yield 'token only' => [['_token' => 'token'], []];
        foreach (['gtm_container_id', 'ga4_measurement_id'] as $field) {
            foreach ([null, [], true, 12, 1.5, "\xff", "GTM-A\0"] as $index => $value) { yield "$field type $index" => [[$field => $value], []]; }
        }
        yield 'server key' => [['gtm_container_id' => 'GTM-A', 'template_snippet_allowlist' => ['Other']], []];
        yield 'configure key' => [['gtm_container_id' => 'GTM-A', 'manage_www' => 1], []];
        yield 'unregistered' => [['alpha_gtm_container_id' => 'GTM-A', 'beta_ga4_measurement_id' => 'G-B'], ['alpha']];
        yield 'wrong editor' => [['gtm_container_id' => 'GTM-A'], ['alpha']];
        yield 'malformed stored key' => [['gtm_container_id' => 'GTM-A'], [null]];
    }

    /** Only submitted and normalized POST keys reach the writer, independent of query values. @since 1.4.0 */
    public function testPartialBodyAndQueryIsolation(): void
    {
        $this->request(['alpha_gtm_container_id' => 'gtm-a, GTM-A'], '?alpha_gtm_container_id=bad&beta_ga4_measurement_id=G-B');
        $controller = $this->controller(['alpha', 'beta'], ['saveSettings']);
        $controller->expects(self::once())->method('saveSettings')->with(['alpha_gtm_container_id' => 'GTM-A'], 'sSeo.analytics');
        $controller->updateAnalytics();
    }

    /** Query fields cannot turn a token-only POST into an Analytics update. @since 1.4.0 */
    public function testQueryCannotSupplyMissingBody(): void
    {
        $this->request(['_token' => 'token'], '?gtm_container_id=GTM-A');
        $controller = $this->controller([], ['saveSettings']); $controller->expects(self::never())->method('saveSettings');
        $this->expectException(UnprocessableEntityHttpException::class); $controller->updateAnalytics();
    }

    /** Invalid string IDs return one named GET303 with known POST-only old input and no save. @since 1.4.0 */
    #[DataProvider('badIdPosts')]
    public function testBadIdsPreserveFormError(array $body, array $sites): void
    {
        $this->request($body + ['_token' => 'token'], '?gtm_container_id=GTM-QUERY&return_url=https://other.test/');
        $controller = $this->controller($sites, ['saveSettings']); $controller->expects(self::never())->method('saveSettings');
        $response = $controller->updateAnalytics();
        self::assertSame(303, $response->getStatusCode()); self::assertSame('/sseo/analytics', $response->getTargetUrl());
        self::assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        self::assertSame('sSeo::global.analytics_invalid_ids', $this->store->get('error'));
        self::assertSame(['sseo_settings_draft' => ['analytics' => $body]], $this->store->getOldInput());
        self::assertSame(['_old_input', 'error'], $this->store->get('_flash.new'));
    }

    /** @return array<string,array{array,array}> Literal zero and invalid sibling/site IDs must block the entire save. @since 1.4.0 */
    public static function badIdPosts(): array
    {
        return ['zero' => [['gtm_container_id' => '0'], []],
            'mixed' => [['gtm_container_id' => 'GTM-A', 'ga4_measurement_id' => 'invalid'], []],
            'multisite mixed' => [['alpha_gtm_container_id' => 'GTM-A', 'beta_ga4_measurement_id' => 'bad'], ['alpha', 'beta']]];
    }

    /** Denial happens before request parsing or site discovery. @since 1.4.0 */
    public function testDeniedBeforeRegistry(): void
    {
        Context::$core = $this->core(false); $this->request(['gtm_container_id' => []]);
        $controller = $this->getMockBuilder(sSeoController::class)->onlyMethods(['analyticsSiteKeys', 'saveSettings'])->getMock();
        $controller->expects(self::never())->method('analyticsSiteKeys'); $controller->expects(self::never())->method('saveSettings');
        $this->expectException(AccessDeniedHttpException::class); $controller->updateAnalytics();
    }

    /** Real server adapter supports disabled/empty multisite and all registered rows without key coercion. @since 1.4.0 */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testServerRegistryAdapter(): void
    {
        self::assertFalse(class_exists('Seiger\\sMultisite\\Models\\sMultisite', false));
        class_alias(AnalyticsRegistry::class, 'Seiger\\sMultisite\\Models\\sMultisite');
        $core = $this->core(); $core->method('getConfig')->with('check_sMultisite', false)->willReturn(true); Context::$core = $core;
        $method = new \ReflectionMethod(sSeoController::class, 'analyticsSiteKeys');
        AnalyticsRegistry::$rows = []; self::assertSame([], $method->invoke(new sSeoController()));
        $this->request(['gtm_container_id' => 'gtm-a']);
        $controller = $this->getMockBuilder(sSeoController::class)->onlyMethods(['saveSettings'])->getMock();
        $controller->expects(self::once())->method('saveSettings')->with(['gtm_container_id' => 'GTM-A'], 'sSeo.analytics');
        $controller->updateAnalytics();
        AnalyticsRegistry::$rows = [(object)['key' => 'alpha', 'active' => 1], (object)['key' => 'beta', 'active' => 0]];
        self::assertSame(['alpha', 'beta'], $method->invoke(new sSeoController()));
        $this->request(['beta_ga4_measurement_id' => 'g-b']);
        $controller = $this->getMockBuilder(sSeoController::class)->onlyMethods(['saveSettings'])->getMock();
        $controller->expects(self::once())->method('saveSettings')->with(['beta_ga4_measurement_id' => 'G-B'], 'sSeo.analytics');
        $controller->updateAnalytics();
        foreach ([(object)['key' => null], (object)[]] as $row) {
            AnalyticsRegistry::$rows = [$row]; $this->request(['gtm_container_id' => 'GTM-A']);
            try { (new sSeoController())->updateAnalytics(); self::fail('Expected malformed registry rejection'); }
            catch (UnprocessableEntityHttpException $exception) { self::assertSame(422, $exception->getStatusCode()); }
        }
    }

    /** Real config I/O keeps all old bytes on shape/ID failure and preserves omitted sites on partial/clear saves. @since 1.4.0 */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    #[DataProvider('contexts')]
    public function testRealConfigRetention(array $sites, string $gtm, string $ga4): void
    {
        self::assertFalse(defined('EVO_CORE_PATH'));
        $root = sys_get_temp_dir() . '/sseo-analytics-input-' . bin2hex(random_bytes(12));
        $directory = $root . '/custom/config/seiger/settings'; mkdir($directory, 0700, true);
        define('EVO_CORE_PATH', $root . '/'); $file = $directory . '/sSeo.php';
        $initial = [$gtm => 'GTM-OLD', $ga4 => 'G-OLD', 'beta_gtm_container_id' => 'GTM-B',
            'template_snippet_allowlist' => ['SeoTitle'], 'custom_marker' => '$literal', 'manage_www' => 2];
        $bytes = '<?php return ' . var_export($initial, true) . ';'; file_put_contents($file, $bytes);
        try {
            $core = $this->core(true, false);
            $core->method('getConfig')->willReturnCallback(static fn($key, $default = null) => $default);
            $core->expects(self::exactly(2))->method('clearCache')->with('full'); Context::$core = $core;
            $this->request([$gtm => 'GTM-A', $ga4 => []]);
            try { $this->controller($sites)->updateAnalytics(); self::fail('Expected shape refusal'); }
            catch (UnprocessableEntityHttpException) { self::assertSame($bytes, file_get_contents($file)); }
            self::assertFileDoesNotExist($file . '.lock');
            $this->request([$gtm => 'GTM-A', $ga4 => '0']); $this->controller($sites)->updateAnalytics();
            self::assertSame($bytes, file_get_contents($file)); self::assertFileDoesNotExist($file . '.lock');
            $this->request([$gtm => 'gtm-a, GTM-A', '_sseo_settings_versions' => \Seiger\sSeo\Support\SettingsFormState::capture('analytics', require $file, require dirname(__DIR__, 2) . '/config/sSeoSettings.php', [$gtm])['versions']]); $this->controller($sites)->updateAnalytics();
            $expected = array_replace($initial, [$gtm => 'GTM-A']); $saved = require $file;
            ksort($expected); ksort($saved); self::assertSame($expected, $saved);
            self::assertSame('sSeo::global.success_updated', $this->store->get('success'));
            $this->request([$gtm => '', '_sseo_settings_versions' => \Seiger\sSeo\Support\SettingsFormState::capture('analytics', require $file, require dirname(__DIR__, 2) . '/config/sSeoSettings.php', [$gtm])['versions']]); $this->controller($sites)->updateAnalytics();
            $expected[$gtm] = ''; $saved = require $file; ksort($expected); ksort($saved); self::assertSame($expected, $saved);
            self::assertSame([], Transport::$diagnostics); self::assertSame([], glob($directory . '/.sSeo.php.*.tmp'));
        } finally {
            foreach (glob($directory . '/.sSeo.php.*.tmp') as $path) { unlink($path); }
            foreach ([$file, $file . '.lock'] as $path) { if (is_file($path)) { unlink($path); } }
            foreach (['custom/config/seiger/settings', 'custom/config/seiger', 'custom/config', 'custom', ''] as $part) {
                rmdir($root . ($part === '' ? '' : '/' . $part));
            }
        }
    }

    /** @return array<string,array{array,string,string}> Single-site fallback and registered-site persistence. @since 1.4.0 */
    public static function contexts(): array
    {
        return ['single' => [[], 'gtm_container_id', 'ga4_measurement_id'], 'multi' => [['alpha', 'beta'], 'alpha_gtm_container_id', 'alpha_ga4_measurement_id']];
    }

    /** Bind safe GET navigation and a new array session to a controlled body/query request. @since 1.4.0 */
    private function request(array $body, string $query = ''): void
    {
        Context::$request = Request::create('https://poisoned.test/sseo/analytics' . $query, 'POST', $body);
        $this->store = new Store('sseo-analytics-input', new ArraySessionHandler(120)); Context::$request->setLaravelSession($this->store);
        $routes = new RouteCollection(); $route = new Route(['GET'], '/sseo/analytics', static fn() => null); $route->name('sSeo.analytics'); $routes->add($route);
        Transport::$redirector = new Redirector(new UrlGenerator($routes, Context::$request)); Transport::$redirector->setSession($this->store);
    }

    /** Replace only registry discovery while keeping actual validation and optional persistence. @since 1.4.0 */
    private function controller(array $sites, array $methods = []): sSeoController
    {
        $controller = $this->getMockBuilder(sSeoController::class)->onlyMethods(['analyticsSiteKeys', ...$methods])->getMock();
        $controller->method('analyticsSiteKeys')->willReturn($sites); return $controller;
    }

    /** Supply explicit manager credentials with forbidden cache effects for boundary cases. @since 1.4.0 */
    private function core(bool $allowed = true, bool $noCache = true): Core
    {
        $core = $this->createMock(Core::class); $core->method('isLoggedIn')->with('mgr')->willReturn($allowed);
        $core->method('getLoginUserID')->with('mgr')->willReturn(42); $core->method('hasPermission')->willReturn(1);
        if ($noCache) { $core->expects(self::never())->method('clearCache'); }
        return $core;
    }
}

/** Inert server-site collection for a separate-process adapter check. @since 1.4.0 */
class AnalyticsRegistry
{
    public static array $rows = [];
    /** Return registered rows without constructing sMultisite or opening a database. @since 1.4.0 */
    public static function all(): Collection { return new Collection(self::$rows); }
}
