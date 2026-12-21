<?php

use EvolutionCMS\Core;
use EvolutionCMS\Middleware\SessionProxy;
use EvolutionCMS\Middleware\VerifyCsrfToken;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Session\SessionManager;
use Illuminate\Events\Dispatcher;
use Illuminate\Routing\Router;
use Illuminate\Routing\Redirector;
use Illuminate\Routing\UrlGenerator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Route;
use Seiger\sSeo\Controllers\sSeoController;
use Seiger\sSeo\Facades\sSeo;
use Seiger\sSeo\Tests\Fixtures\ResourceSeo\Context;
use Seiger\sSeo\Tests\Fixtures\TemplateTransport\Context as Settings;

/** Resolve this child's session/config services without constructing the CMS. @since 1.4.0 */
function app(?string $name = null): mixed
{
    return $name === null ? Container::getInstance() : Container::getInstance()->make($name);
}

/** Provide only the child's explicit session configuration. @since 1.4.0 */
function config(string $name, mixed $default = null): mixed { return app('config')->get($name, $default); }

/** Supply only this child's Core double to the real Core route helper. @since 1.4.0 */
function evo(): Core { return Context::$core; }

require dirname(__DIR__) . '/bootstrap.php';
require __DIR__ . '/ResourceSeoContext.php';
require __DIR__ . '/TemplateTransport.php';
require dirname((new ReflectionClass(Core::class))->getFileName(), 2) . '/functions/session_proxy.php';
require_once dirname((new ReflectionClass(Core::class))->getFileName(), 2) . '/functions/laravel.php';
define('EVO_MANAGER_URL', 'https://configuration.test/shop/Backend/');
define('IN_MANAGER_MODE', true);
if (!defined('EVO_SANITIZE_SEED')) { define('EVO_SANITIZE_SEED', '__sseo_fixture_seed__'); }

$container = new Container();
Container::setInstance($container);
Facade::setFacadeApplication($container);
$container->instance('config', new Repository(['session' => [
    'driver' => 'recording', 'cookie' => 'sseo_return_fixture', 'lifetime' => 120,
    'lottery' => [0, 100], 'path' => '/shop/', 'domain' => null, 'secure' => true,
    'http_only' => true, 'same_site' => 'lax', 'expire_on_close' => false,
]]));
$handler = new class(120) extends ArraySessionHandler {
    public int $saves = 0;
    public string $payload = '';

    /** Record the real middleware save while keeping persistence in memory. @since 1.4.0 */
    public function write($sessionId, $data): bool
    {
        $this->saves++;
        $this->payload = $data;
        $GLOBALS['returnEvents'][] = 'save';
        return parent::write($sessionId, $data);
    }
};
$manager = new SessionManager($container);
$manager->extend('recording', static fn () => $handler);
$store = $manager->driver();
$container->instance('session', $store);
$store->put('mgrValidated', true);
$store->put('_token', 'fixture-current-token');
$store->put('_previous.url', 'https://example.test/shop/Backend/index.php?a=27&id=42');
$_SESSION = [];
$_COOKIE = [];
$GLOBALS['returnEvents'] = [];

$database = new Manager($container);
$database->addConnection(['driver' => 'sqlite', 'database' => ':memory:']);
Model::setConnectionResolver($database->getDatabaseManager());
DB::swap($database->getDatabaseManager());
DB::statement('CREATE TABLE site_content (id INTEGER PRIMARY KEY, privatemgr INTEGER, deleted INTEGER)');
DB::table('site_content')->insert(['id' => 42, 'privatemgr' => 0, 'deleted' => 0]);
Context::$core = new class extends Core {
    /** Avoid every Core constructor/provider/database side effect. @since 1.4.0 */
    public function __construct() {}
    /** Supply only the resource identity needed by the existing authorization policy. @since 1.4.0 */
    public function getLoginUserID($context = '') { return 42; }
    /** Admit only the fixture manager context. @since 1.4.0 */
    public function isLoggedIn(string $context = ''): bool { return $context === 'mgr'; }
    /** Keep permission transport controlled while actual resource queries still execute. @since 1.4.0 */
    public function hasPermission($permission, $context = '') { return (int)in_array($permission, ['access_permissions', 'edit_document', 'save_document', 'sseo.manage_settings', 'sseo.manage_templates'], true); }
    /** Avoid installed-site configuration reads. @since 1.4.0 */
    public function getConfig($name = '', $default = null)
    {
        if ($name === 'sseo_pro' && ($GLOBALS['returnMode'] ?? '') === 'templates-conflict') { return true; }
        return $name === 'friendly_url_suffix' ? '.html' : $default;
    }
};
Settings::$settings = ['seiger.settings.sSeo.redirect_trusted_origins' => ['https://example.test']];
sSeo::swap(new class {
    /** Mark the admitted save in native session state; actual SQL writes have separate coverage. @since 1.4.0 */
    public function updateSeoFields($data): void
    {
        $GLOBALS['returnEvents'][] = 'controller';
        $_SESSION['module.saved'] = $data['resource_id'];
        app('session')->flash('notice', 'saved');
    }
});
$mode = $argv[1] ?? '';
$editor = str_starts_with($mode, 'editor-') ? substr($mode, strlen('editor-')) : null;
$referer = $mode === 'external' || $editor !== null || in_array($mode, ['analytics-invalid', 'templates-conflict'], true) ? 'https://other.test/shop/Backend/index.php' : null;
$payload = [
    '_token' => 'fixture-current-token', 'sseo' => ['resource_id' => 42],
    'gtm_container_id' => 'invalid-id', 'ga4_measurement_id' => 'G-ABC123',
];
if ($mode === 'analytics-invalid') { unset($payload['sseo']); }
if ($mode === 'templates-conflict') {
    DB::statement('CREATE TABLE system_settings (setting_name TEXT PRIMARY KEY, setting_value TEXT)');
    $title = 'sseo_meta_title_document_base';
    DB::table('system_settings')->insert(['setting_name' => $title, 'setting_value' => 'Concurrent title']);
    $versions = \Seiger\sSeo\Support\SettingsFormState::capture('templates', [$title => 'Original title'], [], [$title])['versions'];
    $payload = ['_token' => 'fixture-current-token', $title => 'Draft title', '_sseo_settings_versions' => $versions];
}

$request = Request::create('https://example.test/shop/sseo/modulesave', 'POST', $payload,
    [], [], ['SCRIPT_NAME' => '/shop/index.php', 'SCRIPT_FILENAME' => '/fixture/index.php']);
if ($referer !== null) { $request->headers->set('referer', $referer); }
$container->instance('request', $request);
Context::$request = $request;
$router = new Router(new Dispatcher($container), $container);
$container->instance('router', $router);
Route::swap($router);
require dirname(__DIR__, 2) . '/src/Http/routes.php';
$router->getRoutes()->refreshNameLookups();
$urls = new UrlGenerator($router->getRoutes(), $request);
$container->instance('url', $urls);
Settings::$redirector = new Redirector($urls);
Settings::$redirector->setSession($store);
$GLOBALS['editorMode'] = $editor;
$GLOBALS['returnMode'] = $mode;
$GLOBALS['coreRoutePath'] = $editor !== null || in_array($mode, ['analytics-invalid', 'templates-conflict'], true)
    ? parse_url(\route('sSeo.' . ($editor ?? ($mode === 'templates-conflict' ? 'templates' : 'analytics')), [], true), PHP_URL_PATH) : null;
$response = (new StartSession($manager))->handle($request, static function ($request) {
    return (new SessionProxy())->handle($request, static function ($request) {
        return (new VerifyCsrfToken())->handle($request, static function () {
            if ($GLOBALS['editorMode'] !== null) {
                $GLOBALS['returnEvents'][] = 'controller';
                $response = (new ReflectionMethod(sSeoController::class, 'editorRedirect'))->invoke(new sSeoController(), 'sSeo.' . $GLOBALS['editorMode']);
                $response->with('success', 'editor saved');
            } elseif ($GLOBALS['returnMode'] === 'templates-conflict') {
                $GLOBALS['returnEvents'][] = 'controller';
                $response = (new sSeoController())->updateTemplates();
            } elseif ($GLOBALS['returnMode'] === 'analytics-invalid') {
                $GLOBALS['returnEvents'][] = 'controller';
                $response = (new sSeoController())->updateAnalytics();
            } else {
                $response = (new sSeoController())->updateModuleFields();
            }
            $GLOBALS['returnEvents'][] = 'after-controller';
            return $response;
        });
    });
});
$GLOBALS['returnEvents'][] = 'after-middleware';
// Registered after the actual proxy's shutdown callback, to detect a second save.
register_shutdown_function(static function () use ($handler, $response): void {
    $cookies = $response->headers->getCookies();
    $payload = unserialize($handler->payload, ['allowed_classes' => false]);
    echo json_encode(['events' => $GLOBALS['returnEvents'], 'saves' => $handler->saves,
        'status' => $response->getStatusCode(), 'location' => $response->headers->get('Location'),
        'cookies' => count($cookies), 'cookie_path' => $cookies[0]->getPath() ?? null,
        'saved' => $payload['module.saved'] ?? null, 'notice' => $payload['notice'] ?? null,
        'success' => $payload['success'] ?? null, 'error' => $payload['error'] ?? null,
        'template_saved' => $GLOBALS['returnMode'] === 'templates-conflict' ? DB::table('system_settings')->where('setting_name', 'sseo_meta_title_document_base')->value('setting_value') : null,
        'old_input' => $payload['_old_input'] ?? null, 'core_route_path' => $GLOBALS['coreRoutePath'],
        'flash_new' => $payload['_flash']['new'] ?? [], 'flash_old' => $payload['_flash']['old'] ?? [],
        'native_session_status' => session_status()], JSON_THROW_ON_ERROR);
});
