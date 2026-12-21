<?php

namespace Seiger\sSeo\Tests\Unit;

use EvolutionCMS\Core;
use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Seiger\sSeo\Controllers\sSeoController;
use Seiger\sSeo\Support\SettingsFileWriter;
use Seiger\sSeo\Tests\Fixtures\ResourceSeo\Context;
use Seiger\sSeo\Tests\Fixtures\TemplateTransport\Context as Transport;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

require_once dirname(__DIR__) . '/Fixtures/ResourceSeoContext.php';
require_once dirname(__DIR__) . '/Fixtures/TemplateTransport.php';

/**
 * Exercise direct controller guards and authorized config I/O in disposable storage.
 *
 * Identity and response transport are inert doubles. Separate-process writer cases
 * use the real serializer, reader and saveSettings against temporary files only.
 * No CMS application, site database, session backend or HTTP server is started.
 *
 * @since 1.4.0
 */
class SettingsControllerAccessTest extends TestCase
{
    private array $previous;

    /**
     * Save shared fixture state and reset package settings/flash for each request.
     *
     * @since 1.4.0
     */
    protected function setUp(): void
    {
        $this->previous = [Context::$core, Context::$request, Transport::$settings, Transport::$flash, Transport::$diagnostics];
        Context::$request = Request::create('/sseo/configure', 'GET');
        Transport::$settings = [];
        Transport::$flash = [];
        Transport::$diagnostics = [];
    }

    /**
     * Restore identity, request and transport even after a denied or failed request.
     *
     * @since 1.4.0
     */
    protected function tearDown(): void
    {
        [Context::$core, Context::$request, Transport::$settings, Transport::$flash, Transport::$diagnostics] = $this->previous;
    }

    /**
     * Refuse every direct entry before request coercion, site queries or file writing.
     *
     * Poisoned input would warn if parsed first. The Core double forbids configuration
     * and cache calls; rendering and the complete persistent writer must stay untouched.
     *
     * @param bool $loggedIn Whether mgr authentication succeeds.
     * @param mixed $id Session manager identity.
     * @param list<string> $permissions Effective manager permissions.
     * @since 1.4.0
     */
    #[DataProvider('deniedContexts')]
    public function testDirectControllerDenialHasNoEffects(bool $loggedIn, mixed $id, array $permissions): void
    {
        $core = $this->core($loggedIn, $id, $permissions);
        $core->expects(self::never())->method('getConfig');
        $core->expects(self::never())->method('setConfig');
        $core->expects(self::never())->method('clearCache');
        Context::$core = $core;
        Context::$request = Request::create('/sseo/configure', 'POST', [
            'meta_tags_mode' => ['invalid'], 'gtm_container_id' => ['invalid'],
        ]);
        $controller = $this->getMockBuilder(sSeoController::class)->onlyMethods(['view', 'saveSettings', 'settingsSnapshot'])->getMock();
        $controller->expects(self::never())->method('view');
        $controller->expects(self::never())->method('saveSettings');
        $controller->expects(self::never())->method('settingsSnapshot');
        foreach (['configure', 'analytics', 'updateConfigure', 'updateAnalytics'] as $method) {
            try {
                $controller->{$method}();
                self::fail('A direct settings call bypassed its permission check: ' . $method);
            } catch (AccessDeniedHttpException $exception) {
                self::assertSame(403, $exception->getStatusCode());
            }
        }
        self::assertSame([], Transport::$flash);
    }

    /**
     * Keep ordinary CMS/file/template/resource rights and numeric admin identity independent.
     *
     * @return array<string, array{bool, mixed, list<string>}>
     * @since 1.4.0
     */
    public static function deniedContexts(): array
    {
        return [
            'anonymous' => [false, 42, ['access_permissions', 'sseo.manage_settings']],
            'CLI no ID' => [true, false, ['access_permissions', 'sseo.manage_settings']],
            'overflow ID' => [true, str_repeat('9', 40), ['access_permissions', 'sseo.manage_settings']],
            'manager only' => [true, 42, ['access_permissions']],
            'no mgr access' => [true, 42, ['sseo.manage_settings']],
            'CMS settings only' => [true, 42, ['access_permissions', 'settings']],
            'file right only' => [true, 42, ['access_permissions', 'sseo.manage_files']],
            'template right only' => [true, 42, ['access_permissions', 'sseo.manage_templates']],
            'resource only' => [true, 42, ['access_permissions', 'edit_document', 'save_document']],
            'admin ID no grant' => [true, 1, ['access_permissions', 'settings']],
        ];
    }

    /**
     * Approved managers can still open both editors without a PRO entitlement.
     *
     * Only final rendering is replaced; analytics ID parsing and controller data
     * mapping are real, while multisite is disabled to avoid any external model I/O.
     *
     * @since 1.4.0
     */
    public function testAuthorizedEditorsRetainTheirData(): void
    {
        $core = $this->core(true, 42, ['access_permissions', 'sseo.manage_settings']);
        $core->method('getConfig')->willReturnCallback(static fn($key, $default = null) =>
            $key === 'check_sMultisite' || $key === 'sseo_pro' ? false : $default
        );
        $core->expects(self::never())->method('clearCache');
        Context::$core = $core;
        Context::$request = Request::create('/sseo/configure', 'GET');
        Transport::$settings = [
            'seiger.settings.sSeo.gtm_container_id' => 'GTM-ABC123',
            'seiger.settings.sSeo.ga4_measurement_id' => 'G-ABC123',
        ];
        $controller = $this->getMockBuilder(sSeoController::class)->onlyMethods(['view', 'settingsSnapshot'])->getMock();
        $controller->method('settingsSnapshot')->willReturn(['gtm_container_id' => 'GTM-ABC123', 'ga4_measurement_id' => 'G-ABC123']);
        $controller->method('view')->willReturnCallback(static fn(string $view, array $data): array => [$view, $data]);
        [$view, $data] = $controller->configure();
        self::assertSame('configureTab', $view);
        self::assertSame('sSeo::global.configure', $data['tabName']);
        [$view, $data] = $controller->analytics();
        self::assertSame('analyticsTab', $view);
        self::assertSame(['single' => 'GTM-ABC123'], $data['gtmBySite']);
        self::assertSame(['single' => ['GTM-ABC123']], $data['gtmActiveBySite']);
        self::assertSame(['single' => ['G-ABC123']], $data['ga4ActiveBySite']);
    }

    /**
     * Authorized POSTs reach the atomic config writer and preserve server-only policy keys.
     *
     * EVO_CORE_PATH is isolated in a child process and points exclusively to a new
     * temporary directory. Cache invalidation is recorded only after the real file
     * write, and the existing redirect helper records success without a session.
     *
     * @param string $method Existing public save endpoint.
     * @param array $payload Valid editor input.
     * @param array $expectedUpdates Expected persisted fields.
     * @since 1.4.0
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    #[DataProvider('allowedWrites')]
    public function testAuthorizedWritesUseOnlyTemporaryConfig(string $method, array $payload, array $expectedUpdates): void
    {
        self::assertFalse(defined('EVO_CORE_PATH'), 'The fixture must never use an installed CMS path.');
        $root = tempnam(sys_get_temp_dir(), 'sseo-settings-acl-');
        self::assertNotFalse($root);
        unlink($root);
        mkdir($root);
        $directories = ['custom', 'custom/config', 'custom/config/seiger', 'custom/config/seiger/settings'];
        $path = $root . '/custom/config/seiger/settings/sSeo.php';
        try {
            foreach ($directories as $directory) { mkdir($root . '/' . $directory); }
            define('EVO_CORE_PATH', $root . '/');
            $initial = [
                'redirect_trusted_origins' => ['https://example.test'],
                'template_snippet_allowlist' => ['SeoTitle'], 'custom_marker' => '$literal',
                'redirects_enabled' => 0, 'generate_sitemap' => 0,
            ];
            file_put_contents($path, '<?php return ' . var_export($initial, true) . ';');
            $core = $this->core(true, 42, ['access_permissions', 'sseo.manage_settings']);
            $core->method('getConfig')->willReturnCallback(static fn($key, $default = null) =>
                $key === 'check_sMultisite' || $key === 'sseo_pro' ? false : $default
            );
            $core->expects(self::once())->method('clearCache')->with('full')->willReturnCallback(
                static function () use ($path, $initial, $expectedUpdates): void {
                    $saved = require $path;
                    foreach (array_replace($initial, $expectedUpdates) as $key => $value) {
                        self::assertSame($value, $saved[$key]);
                    }
                }
            );
            Context::$core = $core;
            $editor = $method === 'updateConfigure' ? 'configure' : 'analytics';
            $payload['_sseo_settings_versions'] = \Seiger\sSeo\Support\SettingsFormState::capture($editor, require $path, require dirname(__DIR__, 2) . '/config/sSeoSettings.php', array_keys($expectedUpdates))['versions'];
            Context::$request = Request::create('/sseo/configure', 'POST', $payload);
            (new sSeoController())->{$method}();
            $saved = require $path;
            self::assertCount(count($initial + $expectedUpdates), $saved);
            foreach (array_replace($initial, $expectedUpdates) as $key => $value) { self::assertSame($value, $saved[$key]); }
            self::assertSame(['success' => 'sSeo::global.success_updated'], Transport::$flash);
        } finally {
            if (is_file($path)) { unlink($path); }
            if (is_file($path . '.lock')) { unlink($path . '.lock'); }
            foreach (array_reverse($directories) as $directory) {
                if (is_dir($root . '/' . $directory)) { rmdir($root . '/' . $directory); }
            }
            rmdir($root);
        }
    }

    /**
     * Supply valid Configure enums/form values and strict, deduplicated analytics IDs.
     *
     * @return array<string, array{string, array, array}>
     * @since 1.4.0
     */
    public static function allowedWrites(): array
    {
        return [
            'configure' => ['updateConfigure', [
                'meta_tags_mode' => 'fill', 'manage_www' => 1, 'paginates_get' => 'p',
                'noindex_get' => ' search, filter ', 'redirects_enabled' => 1, 'generate_sitemap' => 1,
                'product_attribute_aliases' => ' color, size ',
            ], [
                'meta_tags_mode' => 'fill', 'manage_www' => 1, 'paginates_get' => 'p',
                'noindex_get' => ['search', 'filter'], 'redirects_enabled' => 1, 'generate_sitemap' => 1,
                'product_attribute_aliases' => ['color', 'size'],
            ]],
            'analytics' => ['updateAnalytics', [
                'gtm_container_id' => 'GTM-ABC123, GTM-ABC123', 'ga4_measurement_id' => 'G-ABC123',
            ], ['gtm_container_id' => 'GTM-ABC123', 'ga4_measurement_id' => 'G-ABC123']],
        ];
    }

    /**
     * Both editor endpoints report an actual failed replacement without clearing cache.
     *
     * The real writer reads and stages a disposable config; only rename is forced
     * to fail. Existing data and server-only keys must remain byte-for-byte intact.
     *
     * @param string $method Authorized public endpoint.
     * @param array $payload Valid mapped editor input.
     * @param array $expectedUpdates Existing provider data, unused for this failure case.
     * @since 1.4.0
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    #[DataProvider('allowedWrites')]
    public function testFailedReplacementReportsErrorWithoutCacheClear(string $method, array $payload, array $expectedUpdates): void
    {
        self::assertFalse(defined('EVO_CORE_PATH'));
        $root = sys_get_temp_dir() . '/sseo-failed-save-' . bin2hex(random_bytes(12));
        $directory = $root . '/custom/config/seiger/settings';
        mkdir($directory, 0700, true);
        $path = $directory . '/sSeo.php';
        $original = '<?php return ["server_only" => "keep"];';
        file_put_contents($path, $original);
        define('EVO_CORE_PATH', $root . '/');
        try {
            $core = $this->core(true, 42, ['access_permissions', 'sseo.manage_settings']);
            $core->method('getConfig')->willReturnCallback(static fn($key, $default = null) =>
                $key === 'check_sMultisite' ? false : $default
            );
            $core->expects(self::never())->method('clearCache');
            Context::$core = $core;
            $editor = $method === 'updateConfigure' ? 'configure' : 'analytics';
            $payload['_sseo_settings_versions'] = \Seiger\sSeo\Support\SettingsFormState::capture($editor, require $path, require dirname(__DIR__, 2) . '/config/sSeoSettings.php', array_keys($expectedUpdates))['versions'];
            Context::$request = Request::create('/sseo/configure', 'POST', $payload);
            $controller = $this->getMockBuilder(sSeoController::class)->onlyMethods(['settingsWriter'])->getMock();
            $controller->method('settingsWriter')->willReturn(new class extends SettingsFileWriter {
                /**
                 * Refuse only publication, leaving the real read, render and stage path intact.
                 *
                 * @param string $function Native filesystem operation.
                 * @param mixed ...$arguments Native arguments.
                 * @return mixed False for rename, actual native result otherwise.
                 * @since 1.4.0
                 */
                protected function io(string $function, mixed ...$arguments): mixed
                {
                    return $function === 'rename' ? false : parent::io($function, ...$arguments);
                }
            });
            $controller->{$method}();
            self::assertSame(['error' => 'sSeo::global.settings_save_failed'], Transport::$flash);
            self::assertSame(['sSeo settings save failed: Cannot replace settings.'], Transport::$diagnostics);
            self::assertSame($original, file_get_contents($path));
            self::assertSame([], glob($directory . '/.sSeo.php.*.tmp'));
        } finally {
            unlink($path);
            if (is_file($path . '.lock')) { unlink($path . '.lock'); }
            foreach (['custom/config/seiger/settings', 'custom/config/seiger', 'custom/config', 'custom', ''] as $part) {
                rmdir($root . ($part === '' ? '' : '/' . $part));
            }
        }
    }

    /**
     * Supply manager credentials only, without constructing or mutating the CMS.
     *
     * @param bool $loggedIn mgr login state.
     * @param mixed $id Manager session identity.
     * @param list<string> $permissions Explicit effective manager rights.
     * @return Core Constructor-free CMS double.
     * @since 1.4.0
     */
    private function core(bool $loggedIn, mixed $id, array $permissions): Core
    {
        $core = $this->createMock(Core::class);
        $core->method('isLoggedIn')->with('mgr')->willReturn($loggedIn);
        $core->method('getLoginUserID')->with('mgr')->willReturn($id);
        $core->method('hasPermission')->willReturnCallback(static function (string $key, string $context) use ($permissions): int {
            self::assertSame('mgr', $context);
            return (int)in_array($key, $permissions, true);
        });
        return $core;
    }
}
