<?php

namespace Seiger\sSeo\Tests\Fixtures\Directories;

use EvolutionCMS\Core;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * Isolate controller directory callers from site models, translation and response transport.
 *
 * @since 1.4.0
 */
final class Context
{
    public static ?array $navigation = null;
    public static ?Core $core = null;
    public static ?Request $request = null;
    public static array $sites = [];
    public static array $flash = [];
    public static array $oldInput = [];
    public static array $diagnostics = [];
    public static mixed $sitemapWriteLimits = [];
}

/**
 * Return controlled sites without loading an optional package or a site database.
 *
 * @since 1.4.0
 */
final class SiteRegistry
{
    /**
     * Supply the selected site list for robots and llms iterations.
     *
     * @return Collection<int, object> Inert site records.
     * @since 1.4.0
     */
    public static function all(): Collection { return new Collection(Context::$sites); }

    /**
     * Start the controlled sitemap site lookup without database access.
     *
     * @param int $root Selected resource root.
     * @return self Lookup fixture.
     * @since 1.4.0
     */
    public static function whereResource(int $root): self { return new self(); }

    /**
     * Retain the existing active-site query shape.
     *
     * @param int $active Requested active state.
     * @return self Lookup fixture.
     * @since 1.4.0
     */
    public function whereActive(int $active): self { return $this; }

    /**
     * Return the selected site without emulating optional-package authorization.
     *
     * @return object Controlled non-empty site.
     * @since 1.4.0
     */
    public function first(): object { return Context::$sites[0]; }
}

/**
 * Supply an empty resource set before the real sitemap directory/write boundary.
 *
 * @since 1.4.0
 */
final class EmptyContent
{
    /**
     * Start an inert query; generation tests concern directory publication only.
     *
     * @param mixed ...$arguments Existing query builder arguments.
     * @return self Empty query fixture.
     * @since 1.4.0
     */
    public static function leftJoin(mixed ...$arguments): self { return new self(); }

    /**
     * Accept the paged generator query chain and return no rows at the lazy boundary.
     *
     * @param string $method Query builder method.
     * @param array $arguments Existing query arguments.
     * @return self|array Empty result or current chain.
     * @since 1.4.0
     */
    public function __call(string $method, array $arguments): self|array
    {
        if ($method === 'lazy') { return []; }
        if (in_array($method, ['where', 'whereIn', 'wherePublished', 'whereDeleted', 'orderBy', 'select'], true)) { return $this; }
        throw new \LogicException('Unexpected fixture query: ' . $method);
    }
}

/**
 * Keep a controlled sitemap origin literal without optional multisite boot.
 *
 * @since 1.4.0
 */
final class SiteUrl
{
    /**
     * Retain the supplied test origin; no URL is ever fetched.
     *
     * @param string $url Controlled origin.
     * @return string Unchanged test value.
     * @since 1.4.0
     */
    public static function scheme(string $url): string { return $url; }
}

/**
 * Capture a manager back response with no HTTP or session backend.
 *
 * @since 1.4.0
 */
final class Redirect
{
    /**
     * Preserve the production back-navigation chain inside the fixture.
     *
     * @return self Inert response builder.
     * @since 1.4.0
     */
    public function back(): self { return $this; }

    /** Keep named-editor navigation inside this filesystem-only fixture. @since 1.4.0 */
    public function away(string $path, int $status = 302, array $headers = []): self
    {
        Context::$navigation = ['path' => $path, 'status' => $status, 'headers' => $headers];
        return $this;
    }

    /**
     * Record exactly the production success/error message channel.
     *
     * @param string $key Flash channel.
     * @param string $value Translated key fixture.
     * @return self Inert response builder.
     * @since 1.4.0
     */
    public function with(string $key, string $value): self { Context::$flash[$key] = $value; return $this; }

    /** Record only the controller's scoped draft payload, without a session backend. @since 1.4.0 */
    public function withInput(array $input): self { Context::$oldInput = $input; return $this; }
}

/**
 * Return a constructor-free Core double with controlled configuration only.
 *
 * @return Core Test identity/config provider.
 * @since 1.4.0
 */
function evo(): Core { return Context::$core; }

/**
 * Return actual Illuminate input handling without binding a CMS application request.
 *
 * @return Request Controlled POST payload.
 * @since 1.4.0
 */
function request(): Request { return Context::$request; }

/**
 * Preserve the message key without a translator or CMS boot.
 *
 * @param string $key Fixed production message key.
 * @return string Unchanged key.
 * @since 1.4.0
 */
function trans(string $key): string { return $key; }

/**
 * Preserve settings-writer message keys without translating untrusted diagnostics.
 *
 * @param string $key Fixed production message key.
 * @return string Unchanged key.
 * @since 1.4.0
 */
function __(string $key): string { return $key; }

/**
 * Keep final navigation out of the application HTTP/session lifecycle.
 *
 * @return Redirect Recorded response only.
 * @since 1.4.0
 */
function redirect(): Redirect { return new Redirect(); }

/** Resolve only fixed package route names without constructing an application router. @since 1.4.0 */
function route(string $name, array $parameters = [], bool $absolute = true): string
{
    return '/sseo/' . substr($name, strlen('sSeo.'));
}

/**
 * Keep native failure diagnostics visible to assertions instead of a shared server log.
 *
 * @param string $message Server-only diagnostic.
 * @return bool The diagnostic was recorded.
 * @since 1.4.0
 */
function error_log(string $message): bool { Context::$diagnostics[] = $message; return true; }

/** Supply only the writer config seam without constructing a CMS application. @since 1.4.0 */
function config(string $key, mixed $default = null): mixed
{
    if ($key === 'seiger.settings.sSeo.sitemap_split_limits') { return []; }
    if ($key !== 'seiger.settings.sSeo.sitemap_write_limits') { throw new \LogicException('Unexpected fixture config key'); }
    return Context::$sitemapWriteLimits;
}
