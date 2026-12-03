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
    define('EVO_BASE_URL', '/');
    $GLOBALS['seoApp'] = new Illuminate\Container\Container();
    $container = app();
    $container->instance('config', new Illuminate\Config\Repository([]));
    $GLOBALS['seoFixture'] = new class($_SERVER['HTTP_X_SUFFIX']) {
        private string $suffix;
        public function __construct(string $suffix) { $this->suffix = $suffix; }
        public function getConfig($key, $default = null) {
            return ['server_protocol' => 'http', 'friendly_urls' => 1, 'friendly_url_suffix' => $this->suffix][$key] ?? $default;
        }
    };
    $dispatcher = new Illuminate\Events\Dispatcher($container);
    $container->instance('events', $dispatcher);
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
function fetch(int $port, string $target, string $suffix): array
{
    $socket = fsockopen('127.0.0.1', $port);
    fwrite($socket, "GET {$target} HTTP/1.0\r\nHost: site.test\r\nX-Suffix: {$suffix}\r\n\r\n");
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
        ['/', '/About//us?next=https://site.test/page', 'http://site.test/about/us/?next=https://site.test/page'],
        ['.html', '/About//us?next=https://site.test/page', 'http://site.test/about/us.html?next=https://site.test/page'],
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
    echo 'PASS ' . count($cases) . " canonical redirect cases (actual listener, built-in server)\n";
} finally {
    proc_terminate($server);
    proc_close($server);
}
