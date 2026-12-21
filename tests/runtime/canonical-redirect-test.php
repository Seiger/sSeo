<?php

/** Exercise the real canonical URL listener through the built-in server, since CLI drops the Location header. */
/**
 * Resolve services from the isolated SEO fixture container.
 *
 * @since 1.4.0
 */
function app($name = null)
{
    return $name === null ? $GLOBALS['seoApp'] : $GLOBALS['seoApp']->make($name);
}
/**
 * Read fixture settings without loading site configuration.
 *
 * @since 1.4.0
 */
function config($key, $default = null)
{
    return app('config')->get($key, $default);
}
/**
 * Expose only the CMS settings required by the canonical URL listener.
 *
 * @since 1.4.0
 */
function evo()
{
    return $GLOBALS['seoFixture'];
}

require __DIR__ . '/bootstrap.php';
if (PHP_SAPI === 'cli-server') {
    define('IN_MANAGER_MODE', false);
    define('EVO_BASE_URL', $_SERVER['HTTP_X_BASE'] ?? '/');
    define('EVO_SITE_URL', 'http://site.test' . EVO_BASE_URL);
    $GLOBALS['seoApp'] = new Illuminate\Container\Container();
    $container = app();
    $container->instance('config', new Illuminate\Config\Repository([
        'seiger' => ['settings' => ['sSeo' => [
            'manage_www' => (int)($_SERVER['HTTP_X_WWW'] ?? 0),
            'force_lowercase' => ($_SERVER['HTTP_X_FORCE_LOWERCASE'] ?? '') === '1',
            'redirect_skip_prefixes' => ['mcp'],
            'redirect_preserve_prefixes' => ['/partner/return/'],
        ]]],
    ]));
    /** Supply fixed registered hosts, independently of the request's Host header. */
    $GLOBALS['seoFixture'] = new class($_SERVER['HTTP_X_SUFFIX']) extends \EvolutionCMS\Core {
        private string $suffix;
        public function __construct(string $suffix) { $this->suffix = $suffix; }
        /**
         * Return controlled site settings, including the canonicalization allowlist.
         *
         * @param string $key CMS setting name.
         * @param mixed $default Fallback for unconfigured settings.
         * @return mixed Fixture configuration value, without a CMS lookup.
         */
        public function getConfig($key = '', $default = null) {
            return ['valid_hostnames' => 'site.test,winter.test', 'server_protocol' => $_SERVER['HTTP_X_PROTOCOL'] ?? 'http', 'friendly_urls' => 1, 'friendly_url_suffix' => $this->suffix][$key] ?? $default;
        }
        /**
         * Supply HTTP transport only; native Core/session behavior has offline unit coverage.
         *
         * @param string $url Captured production redirect target.
         * @param int $count_attempts Unused fixture loop policy.
         * @param string $type Unused fixture transport selector.
         * @param string|int $responseCode Existing canonical status.
         * @param bool $allowExternal Unused fixture target policy.
         * @return never Finish only the disposable HTTP fixture request.
         * @since 1.4.0
         */
        public function sendRedirect(string $url, int $count_attempts = 0, string $type = '', string|int $responseCode = '', bool $allowExternal = false): never
        {
            http_response_code((int)$responseCode);
            header('Location: ' . $url);
            exit;
        }
    };
    if (config('seiger.settings.sSeo.force_lowercase')) {
        // Keep Core::getDocument(), including its publication and access checks.
        $database = new Illuminate\Database\Capsule\Manager();
        $database->addConnection(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => 'evo_']);
        $database->bootEloquent();
        $connection = $database->getConnection();
        $connection->statement('CREATE TABLE evo_site_content (
            id INTEGER PRIMARY KEY, alias TEXT COLLATE NOCASE, published INTEGER, deleted INTEGER, privateweb INTEGER
        )');
        $connection->statement("INSERT INTO evo_site_content VALUES
            (10, 'ExampleBrand', 1, 0, 0), (20, 'OtherBrand', 1, 0, 0), (30, 'otherbrand', 1, 0, 0),
            (40, 'catalog', 1, 0, 0), (50, 'draft', 0, 0, 0), (60, 'private', 1, 0, 1),
            (70, 'deleted', 1, 1, 0), (80, 'abc', 1, 0, 0), (90, 'mixedalias', 1, 0, 0)");
        evo()->documentListing = [
            'ExampleBrand' => 10, 'OtherBrand' => 20, 'otherbrand' => 30, 'catalog' => 40,
            'draft' => 50, 'private' => 60, 'deleted' => 70, 'product/abc' => 80,
            'mcp/abc' => 80, 'partner/return/abc' => 80, 'store/abc' => 80, 'mixedalias' => 90,
        ];
    }
    $dispatcher = new Illuminate\Events\Dispatcher($container);
    $container->instance('events', $dispatcher);
    // As in Evo, routes exist before processRoutes() binds the request.
    $router = new Illuminate\Routing\Router($dispatcher, $container);
    if (!isset($_SERVER['HTTP_X_NO_ROUTER'])) {
        $container->instance('router', $router);
    }
    $neverDispatch = static fn () => throw new RuntimeException('SEO must not dispatch routes');
    $router->get('gift-card/Help', $neverDispatch);
    $router->get('gift-card/{token}', $neverDispatch);
    $router->get('pay/{token?}', $neverDispatch);
    $router->get('t/{token}', $neverDispatch)->where('token', '[A-Za-z0-9]+');
    $router->get('product/{slug}', $neverDispatch);
    $router->get('preview/{tokenId}', $neverDispatch);
    $router->domain('www.winter.test')->get('voucher/{token}', $neverDispatch);
    $router->post('post-only/{token}', $neverDispatch);
    $router->fallback($neverDispatch);
    Illuminate\Support\Facades\Facade::setFacadeApplication($container);
    require dirname(__DIR__, 2) . '/plugins/sSeoPlugin.php';
    $dispatcher->dispatch('evolution.OnLoadSettings', [[]]);
    echo 'CONTINUED';
    return;
}

/**
 * Send one raw request so the request target reaches the listener exactly as written.
 *
 * @since 1.4.0
 */
function fetch(int $port, string $target, string $suffix, string $method = 'GET', array $headers = []): array
{
    $socket = fsockopen('127.0.0.1', $port);
    $request = "{$method} {$target} HTTP/1.0\r\n";
    foreach ($headers + ['Host' => 'site.test', 'X-Suffix' => $suffix] as $key => $value) {
        $request .= "{$key}: {$value}\r\n";
    }
    fwrite($socket, $request . "\r\n");
    [$head, $body] = explode("\r\n\r\n", stream_get_contents($socket), 2);
    fclose($socket);
    preg_match('#^HTTP/\S+ (\d+)#', $head, $status);
    preg_match('#^Location: (.*)$#mi', $head, $location);
    return [(int)$status[1], trim($location[1] ?? ''), $body];
}

$probe = stream_socket_server('tcp://127.0.0.1:0');
$port = (int)substr(strrchr(stream_socket_get_name($probe, false), ':'), 1);
fclose($probe);
$server = proc_open([PHP_BINARY, '-S', "127.0.0.1:{$port}", __FILE__],
    [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
try {
    for ($i = 0; $i < 50 && !@fsockopen('127.0.0.1', $port); $i++) {
        usleep(100000);
    }
    $cases = [
        ['/', '//?q=a//b', 'http://site.test/?q=a//b'],
        ['.html', '//?q=a//b', 'http://site.test/?q=a//b'],
        ['/', '/About//us?next=https://site.test/page', 'http://site.test/About/us/?next=https://site.test/page'],
        ['.html', '/About//us?next=https://site.test/page', 'http://site.test/About/us.html?next=https://site.test/page'],
        ['.html', '/Catalog?token=AbC+index.php%2F&SRSltid=xyz&x=1&x=2', 'http://site.test/Catalog.html?token=AbC+index.php%2F&x=1&x=2'],
        ['.html', '/voucher/AbC123', 'http://site.test/voucher/AbC123.html'],
        ['.html', '/post-only/ABC', 'http://site.test/post-only/ABC.html'],
        ['.html', '/t/Not-A-Token', 'http://site.test/t/Not-A-Token.html'],
        ['.html', '/partner/returns/ABC', 'http://site.test/partner/returns/ABC.html'],
        ['.html', '/payment-callbacks/ABC', 'http://site.test/payment-callbacks/ABC.html'],
    ];
    foreach ($cases as [$suffix, $target, $expected]) {
        [$status, $location] = fetch($port, $target, $suffix);
        if ($status !== 301 || $location !== $expected) {
            throw new RuntimeException("Canonical redirect for {$target} with suffix {$suffix}: {$status} {$location}");
        }
        $canonical = substr($expected, strlen('http://site.test'));
        [$status, $location, $body] = fetch($port, $canonical, $suffix);
        if ($status !== 200 || $body !== 'CONTINUED') {
            throw new RuntimeException("Canonical URL {$canonical} with suffix {$suffix} redirected again: {$status} {$location}");
        }
    }
    [$status, $location] = fetch($port, '/MixedAlias', '.html', 'GET', ['X-Force-Lowercase' => '1']);
    if ($status !== 301 || $location !== 'http://site.test/mixedalias.html') {
        throw new RuntimeException("Explicit lowercase opt-in failed: {$status} {$location}");
    }
    $query = '?token=AbC%2F+index.php&x=1&x=2&srsltid=keep&next=https://site.test/A';
    $targets = [
        '/t/AbC123', '/gift-card/AbC123', '/gift-card/A%2BB', '/pay/AbC123', '/pay/lowercase',
        '/product/Metal', '/gift-card/Help', '/preview/AbC123',
        '/payment-callback', '/payment-callback/Stripe/AbC123', '/partner/return/AbC123',
    ];
    $checks = 0;
    foreach (['/', '/shop/'] as $base) {
        foreach (['GET', 'HEAD'] as $method) {
            foreach ($targets as $path) {
                $target = rtrim($base, '/') . $path . $query;
                foreach (['/', '.html'] as $suffix) {
                    [$status, $location] = fetch($port, $target, $suffix, $method, ['X-Base' => $base]);
                    if ($status !== 200 || $location !== '') {
                        throw new RuntimeException("Unexpected redirect for {$method} {$target}: {$status} {$location}");
                    }
                    $checks++;
                }
                $headers = ['X-Base' => $base, 'X-Protocol' => 'https', 'X-WWW' => '2'];
                [$status, $location] = fetch($port, $target, '.html', $method, $headers);
                if ($status !== 301 || $location !== 'https://www.site.test' . $target) {
                    throw new RuntimeException("Origin redirect changed {$target}: {$status} {$location}");
                }
                $checks++;
            }
        }
    }
    $skip = ['X-Base' => '/shop/', 'X-Protocol' => 'https', 'X-WWW' => '2'];
    foreach (['payment-callback', 'partner/return'] as $prefix) {
        $target = "/shop/{$prefix}/AbC123" . $query;
        [$status, $location] = fetch($port, $target, '.html', 'GET', $skip + ['X-No-Router' => '1']);
        if ($status !== 301 || $location !== 'https://www.site.test' . $target) {
            throw new RuntimeException("Prefix without a router changed: {$status} {$location}");
        }
        $checks++;
    }
    foreach ([['www.winter.test', 1, 'winter.test'], ['winter.test', 2, 'www.winter.test']] as [$from, $www, $to]) {
        $headers = ['Host' => $from, 'X-WWW' => $www];
        [$status, $location] = fetch($port, '/voucher/AbC123' . $query, '.html', 'GET', $headers);
        if ($status !== 301 || $location !== "http://{$to}/voucher/AbC123" . $query) {
            throw new RuntimeException("Domain-specific token route changed: {$status} {$location}");
        }
        $checks++;
    }
    foreach ([['GET', 'api'], ['HEAD', 'mcp'], ['POST', 'pay'], ['PUT', 'catalog'], ['DELETE', 'catalog']] as [$method, $prefix]) {
        [$status, $location] = fetch($port, "/shop/{$prefix}/AbC123", '.html', $method, $skip);
        if ($status !== 200 || $location !== '') {
            throw new RuntimeException("Unexpected redirect for {$method} {$prefix}: {$status} {$location}");
        }
        $checks++;
    }
    $caseChecks = [
        ['/ExampleBrand', '/ExampleBrand/'], ['/ExampleBrand/', null], ['/OtherBrand/', null],
        ['/Catalog?key=XyZ', '/catalog/?key=XyZ'], ['/Store/ABC/', '/store/abc/'],
        ['/Draft/', null], ['/Private/', null], ['/Deleted/', null],
        ['/PRODUCT/ABC/', null], ['/MCP/ABC/', null], ['/PARTNER/return/ABC/', null],
    ];
    foreach ($caseChecks as [$target, $expected]) {
        [$status, $location, $body] = fetch($port, $target, '/', 'GET', ['X-Force-Lowercase' => '1']);
        if ($expected === null
            ? ($status !== 200 || $location !== '' || $body !== 'CONTINUED')
            : ($status !== 301 || $location !== 'http://site.test' . $expected)) {
            throw new RuntimeException("Alias case check for {$target}: {$status} {$location} {$body}");
        }
    }
    echo 'PASS ' . count($cases) . " document redirects, {$checks} route checks and " . count($caseChecks)
        . " alias case checks (actual listener, built-in server)\n";
} finally {
    proc_terminate($server);
    proc_close($server);
}
