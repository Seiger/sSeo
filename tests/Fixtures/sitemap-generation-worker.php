<?php

namespace Seiger\sSeo\Tests\Fixtures\Generation;

require dirname(__DIR__) . '/bootstrap.php';

use EvolutionCMS\Core;
use Seiger\sSeo\Support\SitemapFileWriter;
use Seiger\sSeo\Support\SitemapGeneration;

/** Keep all worker inputs, barriers and diagnostics inside the parent's owned root. @since 1.4.0 */
final class Context
{
    public static string $root;
    public static string $job;
    public static string $mode;
    public static array $diagnostics = [];
}

/** Supply only generator settings, without constructing the CMS application. @since 1.4.0 */
class BareCore extends Core
{
    /** Avoid every parent startup side effect. @since 1.4.0 */
    public function __construct() {}
    /** Return fixed local generator configuration only. @since 1.4.0 */
    public function getConfig($name = '', $default = null)
    {
        return match ($name) {
            'site_url' => 'https://example.test/',
            'site_start' => 1,
            'check_sLang', 'check_sCommerce', 'check_sArticles' => false,
            default => $default,
        };
    }
}

/** Hold a resource read after registration so another process can finish first. @since 1.4.0 */
final class Query
{
    /** Start an inert resource query; no database is opened. @since 1.4.0 */
    public static function leftJoin(mixed ...$arguments): self { return new self(); }
    /** Preserve query chaining and return one controlled row at the lazy boundary. @since 1.4.0 */
    public function __call(string $method, array $arguments): mixed
    {
        if ($method !== 'lazy') { return $this; }
        $stamp = file_get_contents(Context::$root . '/sitemap.xml.lock');
        if (!preg_match('/\Asseo-generation-v1:[0-9a-f]{64}\n\z/', $stamp)) { throw new \RuntimeException('Resource read preceded registration'); }
        file_put_contents(Context::$root . '/' . Context::$job . '-ready', $stamp);
        $release = Context::$root . '/release-' . Context::$job;
        $deadline = hrtime(true) + 10_000_000_000;
        while (!is_file($release)) {
            if (hrtime(true) >= $deadline) { throw new \RuntimeException('Generation fixture barrier timed out'); }
            usleep(1000);
            clearstatcache(true, $release);
        }
        if (Context::$mode === 'query') { throw new \RuntimeException('Controlled resource read failure'); }
        return [(object)['id' => 42, 'lang' => 'base', 'last_modified' => '2026-12-21 10:00:00',
            'editedon' => '2026-12-21 10:00:00', 'changefreq' => 'weekly', 'priority' => '0.5']];
    }
}

/** Native file publisher with an optional failed rename; metadata remains real. @since 1.4.0 */
class Writer extends SitemapFileWriter
{
    /** Exercise the real staged write before returning a controlled rename failure. @since 1.4.0 */
    protected function io(string $function, mixed ...$arguments): mixed
    {
        return $function === 'rename' && Context::$mode === 'rename' ? false : parent::io($function, ...$arguments);
    }
}

/** Provide only a constructor-free Core object. @since 1.4.0 */
function evo(): Core { static $core; return $core ??= new BareCore(); }
/** Supply only the output budget seam without a container. @since 1.4.0 */
function config(string $key, mixed $default = null): mixed
{
    return $key === 'seiger.settings.sSeo.sitemap_write_limits' && Context::$mode === 'budget' ? ['max_bytes' => 1] : $default;
}
/** Model the URL generator with literal fixture data; it never dispatches/fetches a URL. @since 1.4.0 */
function url(mixed $id): string { return 'https://example.test/' . Context::$job; }
/** Retain server diagnostics for parent assertions instead of expected stderr. @since 1.4.0 */
function error_log(string $message): bool { Context::$diagnostics[] = $message; return true; }

Context::$root = $argv[1]; Context::$job = $argv[2]; Context::$mode = $argv[3];
if (!in_array(Context::$job, ['A', 'B'], true) || !in_array(Context::$mode, ['success', 'query', 'budget', 'rename'], true)) {
    throw new \InvalidArgumentException('Unknown generation fixture mode');
}
define('EVO_BASE_PATH', Context::$root . '/');
define('EVO_STORAGE_PATH', Context::$root . '/storage/');
$source = file_get_contents(dirname(__DIR__, 2) . '/src/Controllers/sSeoController.php');
$source = str_replace(['namespace Seiger\\sSeo\\Controllers;', 'use EvolutionCMS\\Models\\SiteContent;'],
    ['namespace Seiger\\sSeo\\Tests\\Fixtures\\Generation;', 'use Seiger\\sSeo\\Tests\\Fixtures\\Generation\\Query as SiteContent;'], $source);
$copy = Context::$root . '/controller-' . Context::$job . '.php';
file_put_contents($copy, $source);
require $copy;
$controller = new class extends sSeoController {
    public ?bool $published = null;
    /** Use only the parent's owned filesystem roots. @since 1.4.0 */
    protected function sitemapWriter(): SitemapFileWriter { return new Writer(EVO_BASE_PATH, EVO_STORAGE_PATH); }
    /** Record the actual production fenced result, without replacing its behavior. @since 1.4.0 */
    protected function publishSitemapDocument(string $file, \Seiger\sSeo\Support\SitemapDocument $document, ?SitemapGeneration $generation = null): bool
    {
        return $this->published = parent::publishSitemapDocument($file, $document, $generation);
    }
};
$failure = null;
try { $controller->generateSitemap(); }
catch (\Throwable $exception) { $failure = get_class($exception); }
fwrite(STDOUT, json_encode(['published' => $controller->published, 'failure' => $failure, 'diagnostics' => Context::$diagnostics], JSON_THROW_ON_ERROR));
