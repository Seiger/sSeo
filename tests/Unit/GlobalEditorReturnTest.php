<?php

namespace Seiger\sSeo\Tests\Unit;

use EvolutionCMS\Core;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Events\Dispatcher;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Redirector;
use Illuminate\Routing\Router;
use Illuminate\Routing\UrlGenerator;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Seiger\sSeo\Controllers\sSeoController;
use Seiger\sSeo\Support\SettingsFileWriter;
use Seiger\sSeo\Tests\Fixtures\ResourceSeo\Context;
use Seiger\sSeo\Tests\Fixtures\TemplateTransport\Context as Transport;

require_once dirname(__DIR__) . '/Fixtures/ResourceSeoContext.php';
require_once dirname(__DIR__) . '/Fixtures/TemplateTransport.php';

/**
 * Execute global editor writes with real named-route redirects and session flashes.
 *
 * Each child owns SQLite memory, constants and a temporary config/file tree.
 * Identity, translations and cache calls are doubles; no CMS or HTTP server runs.
 *
 * @since 1.4.0
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
class GlobalEditorReturnTest extends TestCase
{
    private string $root;
    private string $configPath;
    private Manager $database;

    /** Allocate only disposable files and the real production route collection. @since 1.4.0 */
    protected function setUp(): void
    {
        $this->root = tempnam(sys_get_temp_dir(), 'sseo-editor-return-');
        self::assertTrue(unlink($this->root));
        self::assertTrue(mkdir($this->root));
        mkdir($this->root . '/public');
        mkdir($this->root . '/custom/config/seiger/settings', 0700, true);
        $this->configPath = $this->root . '/custom/config/seiger/settings/sSeo.php';
        file_put_contents($this->configPath, '<?php return ["server_only" => "keep"];');
        define('EVO_CORE_PATH', $this->root . '/');
        define('EVO_BASE_PATH', $this->root . '/public/');
        define('EVO_SANITIZE_SEED', '__fixture_seed__');
        $container = new Container();
        Facade::setFacadeApplication($container);
        $this->database = new Manager($container);
        $this->database->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
        DB::swap($this->database->getDatabaseManager());
        DB::statement('CREATE TABLE system_settings (setting_name TEXT PRIMARY KEY, setting_value TEXT)');
        $router = new Router(new Dispatcher($container), $container);
        Route::swap($router);
        require dirname(__DIR__, 2) . '/src/Http/routes.php';
        $router->getRoutes()->refreshNameLookups();
        Transport::$flash = [];
        Transport::$diagnostics = [];
        Transport::$settings = [];
    }

    /** Remove known child-owned files, including the writer's persistent lock. @since 1.4.0 */
    protected function tearDown(): void
    {
        Transport::$redirector = null;
        $this->database->getConnection()->disconnect();
        foreach ([$this->configPath, $this->configPath . '.lock', $this->root . '/public/robots.txt', $this->root . '/public/llms.txt', $this->root . '/public/robots.txt.lock', $this->root . '/public/llms.txt.lock'] as $file) {
            if (is_file($file)) { unlink($file); }
        }
        foreach (['custom/config/seiger/settings', 'custom/config/seiger', 'custom/config', 'custom', 'public', ''] as $directory) {
            rmdir($this->root . ($directory === '' ? '' : '/' . $directory));
        }
    }

    /**
     * Success and failure always return to the selected editor and keep its flash/input.
     *
     * @param string $editor Named GET destination suffix.
     * @param string $scenario Success, validation failure, or controlled writer failure.
     * @param string $source Untrusted navigation source to ignore.
     * @since 1.4.0
     */
    #[DataProvider('edits')]
    public function testEditorResponse(string $editor, string $scenario, string $source): void
    {
        $payload = match ($editor) {
            'templates' => ['sseo_meta_title_document_base' => 'Saved template'],
            'configure' => ['paginates_get' => 'Page'],
            'analytics' => ['gtm_container_id' => $scenario === 'invalid' ? 'not-an-id' : 'GTM-ABC123', 'ga4_measurement_id' => 'G-ABC123'],
            'robots', 'llms' => [$editor => $scenario === 'invalid' ? '' : 'saved file'],
        };
        if ($editor === 'templates') {
            $keys = array_keys($payload);
            $payload['_sseo_settings_versions'] = \Seiger\sSeo\Support\SettingsFormState::capture('templates', [], \Seiger\sSeo\Support\TemplateSettings::defaults($keys), $keys)['versions'];
        }
        $payload['_token'] = 'fixture-current-token';
        if (in_array($editor, ['configure', 'analytics'], true)) {
            $payload['_sseo_settings_versions'] = \Seiger\sSeo\Support\SettingsFormState::capture($editor, require $this->configPath, require dirname(__DIR__, 2) . '/config/sSeoSettings.php', array_values(array_diff(array_keys($payload), ['_token'])))['versions'];
        }
        if (in_array($editor, ['robots', 'llms'], true)) {
            $payload['_sseo_versions'] = [$editor => (new \Seiger\sSeo\Support\SeoTextFileWriter())
                ->snapshot(EVO_BASE_PATH, $editor . '.txt', null, EVO_BASE_PATH)['version']];
        }
        $request = Request::create('https://poisoned.test/shop/sseo/' . $editor . '?a=6&return_url=https://other.test/',
            'POST', $payload, [], [], ['SCRIPT_NAME' => '/shop/index.php', 'SCRIPT_FILENAME' => '/fixture/index.php']);
        $store = new Store('sseo-editor-return', new ArraySessionHandler(120));
        if ($source === 'header') { $request->headers->set('referer', 'https://other.test/should-not-return'); }
        if ($source === 'session') { $store->setPreviousUrl('https://other.test/session-return'); }
        $request->setLaravelSession($store);
        Context::$request = $request;
        $urls = new UrlGenerator(Route::getRoutes(), $request);
        Transport::$redirector = new Redirector($urls);
        Transport::$redirector->setSession($store);
        $core = $this->createMock(Core::class);
        $core->method('isLoggedIn')->willReturn(true);
        $core->method('getLoginUserID')->willReturn(42);
        $core->method('hasPermission')->willReturn(1);
        $core->method('getConfig')->willReturnCallback(static fn ($key, $default = null) => $key === 'sseo_pro' ? true : $default);
        $core->expects($scenario === 'success' && in_array($editor, ['templates', 'configure', 'analytics'], true) ? self::once() : self::never())->method('clearCache');
        Context::$core = $core;
        $controller = new sSeoController();
        if ($scenario === 'failure') {
            $controller = $this->getMockBuilder(sSeoController::class)->onlyMethods(['settingsWriter'])->getMock();
            $controller->method('settingsWriter')->willReturn(new class extends SettingsFileWriter {
                /** Fail only publication; keep real parsing, staging and cleanup. @since 1.4.0 */
                protected function io(string $function, mixed ...$arguments): mixed
                {
                    return $function === 'rename' ? false : parent::io($function, ...$arguments);
                }
            });
        }
        $method = 'update' . ucfirst($editor);
        $response = $controller->{$method}();
        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertSame(303, $response->getStatusCode());
        self::assertSame('/shop/sseo/' . $editor, $response->getTargetUrl());
        self::assertSame('/shop/sseo/' . $editor, $response->headers->get('Location'));
        self::assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $channel = $scenario === 'success' ? 'success' : 'error';
        $message = $scenario === 'success' ? 'success_updated'
            : ($scenario === 'failure' ? 'settings_save_failed' : ($editor === 'analytics' ? 'analytics_invalid_ids' : $editor . '_text_empty'));
        self::assertSame('sSeo::global.' . $message, $store->get($channel));
        self::assertSame($scenario === 'invalid' && $editor === 'analytics' ? ['_old_input', 'error'] : [$channel], $store->get('_flash.new'));
        if ($scenario === 'invalid' && $editor === 'analytics') {
            $expectedInput = $payload; unset($expectedInput['_token'], $expectedInput['_sseo_settings_versions']);
            $expectedInput = ['sseo_settings_draft' => ['analytics' => $expectedInput]];
            self::assertSame($expectedInput, $store->getOldInput());
            self::assertSame(['_old_input', 'error'], $store->get('_flash.new'));
        }
        if ($scenario === 'failure') {
            self::assertSame('<?php return ["server_only" => "keep"];', file_get_contents($this->configPath));
            self::assertCount(1, Transport::$diagnostics);
        }
        if (in_array($editor, ['robots', 'llms'], true)) {
            self::assertSame($scenario === 'success', is_file(EVO_BASE_PATH . $editor . '.txt'));
        }
        if ($editor === 'templates') {
            self::assertSame('Saved template', DB::table('system_settings')->where('setting_name', 'sseo_meta_title_document_base')->value('setting_value'));
        }
        if (in_array($editor, ['configure', 'analytics'], true) && $scenario === 'success') {
            $settings = require $this->configPath;
            self::assertSame('keep', $settings['server_only']);
            self::assertSame($editor === 'configure' ? 'Page' : 'GTM-ABC123', $settings[$editor === 'configure' ? 'paginates_get' : 'gtm_container_id']);
        }
    }

    /**
     * Cover all editor destinations with missing, foreign-header and foreign-session sources.
     *
     * @return iterable<string, array{string, string, string}> Controller flows.
     * @since 1.4.0
     */
    public static function edits(): iterable
    {
        foreach (['templates' => ['success'], 'configure' => ['success', 'failure'],
            'analytics' => ['success', 'invalid', 'failure'], 'robots' => ['success', 'invalid'], 'llms' => ['success', 'invalid']] as $editor => $scenarios) {
            foreach ($scenarios as $scenario) {
                foreach (['missing', 'header', 'session'] as $source) {
                    yield "$editor/$scenario/$source" => [$editor, $scenario, $source];
                }
            }
        }
    }

    /**
     * Route paths must keep rewritten mount and explicit front-controller prefixes.
     *
     * @param string $prefix Public prefix in the request URI.
     * @param string $script Front-controller server path.
     * @since 1.4.0
     */
    #[DataProvider('basePaths')]
    public function testRoutePathKeepsDeploymentPrefix(string $prefix, string $script): void
    {
        $request = Request::create('https://poisoned.test' . $prefix . '/sseo/configure', 'POST', [], [], [],
            ['SCRIPT_NAME' => $script, 'SCRIPT_FILENAME' => '/fixture/index.php']);
        $request->setLaravelSession(new Store('sseo-prefix', new ArraySessionHandler(120)));
        Context::$request = $request;
        Transport::$redirector = new Redirector(new UrlGenerator(Route::getRoutes(), $request));
        Transport::$redirector->setSession($request->session());
        foreach (['templates', 'configure', 'analytics', 'robots', 'llms'] as $editor) {
            $response = (new \ReflectionMethod(sSeoController::class, 'editorRedirect'))->invoke(new sSeoController(), 'sSeo.' . $editor);
            self::assertSame($prefix . '/sseo/' . $editor, $response->headers->get('Location'));
        }
    }

    /**
     * Model ordinary rewriting and deployments that expose index.php in URLs.
     *
     * @return array<array{string, string}> Public URI and script prefixes.
     * @since 1.4.0
     */
    public static function basePaths(): array
    {
        return [['', '/index.php'], ['/shop', '/shop/index.php'], ['/index.php', '/index.php'], ['/shop/index.php', '/shop/index.php']];
    }

    /**
     * Internal navigation cannot be repurposed to a POST-only or unrelated route.
     *
     * @param string $name Unapproved route name.
     * @since 1.4.0
     */
    #[DataProvider('unapprovedRoutes')]
    public function testOnlyEditorGetRoutes(string $name): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new \ReflectionMethod(sSeoController::class, 'editorRedirect'))->invoke(new sSeoController(), $name);
    }

    /**
     * Reject POST names, unrelated tabs and caller-supplied URLs before generation.
     *
     * @return array<array{string}> Invalid internal names.
     * @since 1.4.0
     */
    public static function unapprovedRoutes(): array
    {
        return [['sSeo.uconfigure'], ['sSeo.modulesave'], ['sSeo.redirects'], ['https://other.test/'], ['sSeo.robots?return_url=other']];
    }
}
