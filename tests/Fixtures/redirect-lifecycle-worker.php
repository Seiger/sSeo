<?php

namespace EvolutionCMS {
    /**
     * Capture Core transport without SAPI headers; its session and exit paths remain real.
     *
     * @param string $header Core status/Location line.
     * @return void
     * @since 1.4.0
     */
    function header(string $header): void
    {
        $GLOBALS['lifecycle']['events'][] = ['header', $header];
        $GLOBALS['lifecycle']['at_headers'][] = [
            count($GLOBALS['sessionWrites']),
            (new \ReflectionProperty(\EvoSessionProxy::class, 'cookieEmitted'))->getValue(),
        ];
    }
}

namespace {
    use EvolutionCMS\Core;
    use Illuminate\Config\Repository;
    use Illuminate\Container\Container;
    use Illuminate\Database\ConnectionResolver;
    use Illuminate\Database\Eloquent\Model;
    use Illuminate\Database\SQLiteConnection;
    use Illuminate\Events\Dispatcher;
    use Illuminate\Http\Request;
    use Illuminate\Session\Store;
    use Illuminate\Support\Facades\Event;
    use Seiger\sSeo\Tests\Fixtures\OriginRedirect\Context;

    /**
     * Resolve the isolated session/container without the CMS global evo() bootstrap.
     *
     * @param string|null $name Service key or the container itself.
     * @return mixed Fixture service.
     * @since 1.4.0
     */
    function app(?string $name = null): mixed
    {
        $container = Container::getInstance();
        return $name === null ? $container : $container->make($name);
    }

    /**
     * Supply actual session configuration from the inert container.
     *
     * @param string $key Session configuration key.
     * @param mixed $default Fallback for optional native settings.
     * @return mixed Controlled configuration.
     * @since 1.4.0
     */
    function config(string $key, mixed $default = null): mixed { return app('config')->get($key, $default); }

    // CLI only: no CMS constructor/bootstrap, native session files or network servers.
    [$script, $scenario, $target, $status, $session, $worker] = $argv;
    define('IN_MANAGER_MODE', false);
    define('EVO_SESSION', $session === '1');
    define('EVO_SITE_URL', 'http://example.test/shop/');
    require dirname(__DIR__) . '/bootstrap.php';
    require __DIR__ . '/OriginRedirect.php';
    $coreRoot = dirname((new ReflectionClass(Core::class))->getFileName(), 2);
    require $coreRoot . '/functions/session_proxy.php';
    $runtime = $coreRoot . '/includes/worker.runtime.php';
    $activeWorker = $worker === '1' && is_file($runtime);
    if ($activeWorker) {
        require $runtime;
        \EvolutionCMS\Runtime\WorkerRuntime::begin();
    }
    $GLOBALS['lifecycle'] = ['events' => [], 'at_headers' => [], 'continued' => false,
        'worker' => $activeWorker, 'worker_survived' => false, 'worker_cleaned' => false,
        'worker_next_request' => false, 'later_listener' => false, 'rejected' => false];
    $GLOBALS['sessionWrites'] = [];
    $GLOBALS['storedConnection'] = null;
    $GLOBALS['fileFixture'] = null;
    if (in_array($scenario, ['file-robots', 'file-llms', 'file-sitemap', 'file-part'], true)) {
        $directory = tempnam(sys_get_temp_dir(), 'sseo-legacy-file-');
        if ($directory === false || !unlink($directory) || !mkdir($directory)) {
            throw new RuntimeException('Cannot allocate a legacy file fixture.');
        }

        $filename = match ($scenario) {
            'file-robots' => 'robots.txt', 'file-llms' => 'llms.txt', 'file-sitemap' => 'sitemap.xml',
            'file-part' => 'sitemap-' . str_repeat('a', 32) . '-1.xml',
        };
        $body = 'fixture ' . $filename;
        $file = $directory . '/' . $filename;
        if (file_put_contents($file, $body) !== strlen($body)) {
            throw new RuntimeException('Cannot write the legacy file fixture.');
        }
        $GLOBALS['fileFixture'] = compact('directory', 'filename', 'file', 'body');
        define('EVO_BASE_PATH', $directory . '/');
        define('EVO_STORAGE_PATH', $directory . '/');
        ob_start();
    }

    /**
     * Retain session payloads in memory instead of writing to a site backend.
     *
     * @since 1.4.0
     */
    final class LifecycleSessionHandler implements SessionHandlerInterface, SessionIdInterface, SessionUpdateTimestampHandlerInterface
    {
        /**
         * Open no external backend.
         *
         * @return bool The in-memory store is available.
         * @since 1.4.0
         */
        public function open(string $path, string $name): bool { return true; }
        /**
         * Close no persistent resources.
         *
         * @return bool Cleanup succeeded.
         * @since 1.4.0
         */
        public function close(): bool { return true; }
        /**
         * Start with an empty payload in the actual Laravel Store.
         *
         * @return string A new fixture session.
         * @since 1.4.0
         */
        public function read(string $id): string { return ''; }
        /**
         * Record actual Store saves and their ordering relative to Core headers.
         *
         * @param string $id Fixture session identifier.
         * @param string $data Actual serialized Store payload.
         * @return bool Successful in-memory persistence.
         * @since 1.4.0
         */
        public function write(string $id, string $data): bool
        {
            $GLOBALS['sessionWrites'][] = $data;
            $GLOBALS['lifecycle']['events'][] = ['save'];
            return true;
        }
        /**
         * Keep session destruction inside the disposable process.
         *
         * @return bool No backend data needs removal.
         * @since 1.4.0
         */
        public function destroy(string $id): bool { return true; }
        /**
         * Collect no external session rows.
         *
         * @return int Zero expired records.
         * @since 1.4.0
         */
        public function gc(int $max_lifetime): int { return 0; }
        /**
         * Provide a valid isolated identifier for PHP 8.6 session handler contracts.
         *
         * @return string Random fixture session ID.
         * @since 1.4.0
         */
        public function create_sid(): string { return bin2hex(random_bytes(16)); }
        /**
         * Accept only non-empty in-process IDs; no external lookup is performed.
         *
         * @param string $id Fixture session ID.
         * @return bool Whether an ID was supplied.
         * @since 1.4.0
         */
        public function validateId(string $id): bool { return $id !== ''; }
        /**
         * Keep timestamp updates in memory without adding a second Store save.
         *
         * @param string $id Fixture session ID.
         * @param string $data Existing payload.
         * @return bool The update needs no external I/O.
         * @since 1.4.0
         */
        public function updateTimestamp(string $id, string $data): bool { return true; }
    }

    /**
     * Give native sendRedirect/validators a constructor-free configuration and error boundary.
     *
     * @since 1.4.0
     */
    final class LifecycleCore extends Core
    {
        /**
         * Initialize no CMS services, site database or providers.
         *
         * @since 1.4.0
         */
        public function __construct() {}
        /**
         * Supply registered origins, path behavior and the owned file fixture context.
         *
         * @param mixed $name CMS setting name.
         * @param mixed $default Fallback for unrelated settings.
         * @return mixed Fixed test value.
         * @since 1.4.0
         */
        public function getConfig($name = '', $default = null)
        {
            return ['valid_hostnames' => 'example.test', 'server_protocol' => 'http',
                'check_sMultisite' => $GLOBALS['fileFixture'] !== null, 'site_key' => 'fixture',
                'friendly_urls' => true, 'friendly_url_suffix' => '.html'][$name] ?? $default;
        }
        /**
         * Keep a native target rejection observable without booting the CMS exception renderer.
         *
         * @param mixed $name Core service requested by sendRedirect.
         * @return object Inert terminal exception service.
         * @since 1.4.0
         */
        public function getService($name)
        {
            if ($name !== 'ExceptionHandler') { throw new LogicException('Unexpected service.'); }
            return new class {
                /**
                 * Abort before session persistence or redirect headers on native policy rejection.
                 *
                 * @param string $message Native core diagnostic, kept inside this process.
                 * @return never Terminal fixture rejection.
                 * @since 1.4.0
                 */
                public function messageQuit(string $message): never { throw new DomainException($message); }
            };
        }
    }

    $app = new Container();
    Container::setInstance($app);
    $app->instance('config', new Repository(['session' => ['cookie' => 'sseo_fixture_session', 'path' => '/shop/',
        'secure' => false, 'http_only' => true, 'same_site' => 'lax', 'lifetime' => 120]]));
    $store = new Store('sseo_fixture_session', new LifecycleSessionHandler());
    $app->instance('session', $store);
    $_SESSION = [];
    $_COOKIE = [];
    if (EVO_SESSION) {
        EvoSessionProxy::init();
        $_SESSION['native.marker'] = 'preserved';
        $store->put('laravel_marker', 'preserved');
        $store->flash('notice', 'saved');
    }
    // Core exits in classic mode. This runs after the proxy's real shutdown callback.
    register_shutdown_function(static function () use ($store): void {
        $result = $GLOBALS['lifecycle'];
        $result['saves'] = count($GLOBALS['sessionWrites']);
        $result['payload'] = $GLOBALS['sessionWrites'] ? unserialize($GLOBALS['sessionWrites'][0], ['allowed_classes' => false]) : [];
        $result['native_headers'] = Context::$headers;
        $connection = $GLOBALS['storedConnection'];
        $result['stored_target'] = $connection === null ? null : base64_encode((string)$connection->table('s_redirects')->value('new_url'));
        $result['stored_count'] = $connection === null ? 0 : $connection->table('s_redirects')->count();
        if (($fixture = $GLOBALS['fileFixture']) !== null) {
            $result['file_output'] = ob_get_clean();
            $result['file_unchanged'] = file_get_contents($fixture['file']) === $fixture['body'];
            unlink($fixture['file']);
            rmdir($fixture['directory']);
        }
        echo json_encode($result, JSON_THROW_ON_ERROR);
    });
    Context::$core = new LifecycleCore();
    Context::$container = $app;
    Context::$settings = ['seiger.settings.sSeo.redirects_enabled' => $scenario === 'disabled' ? 0 : 1];
    Event::swap(new Dispatcher($app));
    $_SERVER = ['HTTP_HOST' => 'example.test', 'REQUEST_METHOD' => 'GET', 'REQUEST_URI' => $target,
        'SERVER_PORT' => 80, 'REMOTE_ADDR' => '198.51.100.2'];
    if ($scenario === 'canonical') {
        Context::$settings['seiger.settings.sSeo.manage_www'] = (int)$status;
    } else {
        $path = $GLOBALS['fileFixture']['filename'] ?? 'missing';
        $app->instance('request', Request::create('http://example.test/' . $path));
        $connection = new SQLiteConnection(new PDO('sqlite::memory:'));
        $GLOBALS['storedConnection'] = $connection;
        $resolver = new ConnectionResolver(['fixture' => $connection]);
        $resolver->setDefaultConnection('fixture');
        Model::setConnectionResolver($resolver);
        $connection->statement('CREATE TABLE s_redirects (id INTEGER PRIMARY KEY, old_url TEXT, new_url TEXT, type INTEGER, site_key TEXT)');
        $connection->table('s_redirects')->insert(['old_url' => $scenario === 'nomatch' ? 'other' : $path, 'new_url' => $target, 'type' => (int)$status, 'site_key' => 'all']);
        $_SERVER['REQUEST_URI'] = '/' . $path;
    }
    eval('namespace Seiger\\sSeo\\Tests\\Fixtures\\OriginRedirect; ' . substr(file_get_contents(dirname(__DIR__, 2) . '/plugins/sSeoPlugin.php'), 5));
    $event = $scenario === 'canonical' ? 'evolution.OnLoadSettings' : 'evolution.OnPageNotFound';
    Event::listen($event, static function (): void { $GLOBALS['lifecycle']['later_listener'] = true; });
    try {
        if ($scenario === 'direct') {
            \Seiger\sSeo\Support\FrontendRedirect::send(Context::$core, $target, (int)$status, (string)EVO_SITE_URL);
        } else {
            Event::dispatch($event, [[]]);
        }
        $GLOBALS['lifecycle']['continued'] = true;
    } catch (\EvolutionCMS\Runtime\RequestTerminated $exception) {
        $GLOBALS['lifecycle']['worker_survived'] = true;
    } catch (DomainException $exception) {
        $GLOBALS['lifecycle']['rejected'] = true;
    } finally {
        if ($activeWorker) {
            \EvolutionCMS\Runtime\WorkerRuntime::terminate();
            $GLOBALS['lifecycle']['worker_cleaned'] = !\EvolutionCMS\Runtime\WorkerRuntime::active();
            \EvolutionCMS\Runtime\WorkerRuntime::begin();
            \EvolutionCMS\Runtime\WorkerRuntime::defer(static function (): void {
                $GLOBALS['lifecycle']['worker_next_request'] = true;
            });
            \EvolutionCMS\Runtime\WorkerRuntime::terminate();
        }
    }
}
