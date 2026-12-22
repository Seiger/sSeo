<?php

namespace Seiger\sSeo\Tests\Fixtures\OriginRedirect;

use EvolutionCMS\Core;
use Illuminate\Container\Container;
use RuntimeException;

const IN_MANAGER_MODE = false;
const EVO_BASE_URL = '/shop/';
const EVO_SITE_URL = 'http://example.test/shop/';

/**
 * Supply only inert configuration/container state to the real plugin listener.
 *
 * @since 1.4.0
 */
final class Context
{
    public static ?Core $core = null;
    public static ?Container $container = null;
    public static array $settings = [];
    public static array $headers = [];
    public static array $redirects = [];
}

/**
 * Stop the listener at the CMS redirect boundary without headers or termination.
 *
 * @since 1.4.0
 */
final class RedirectObserved extends RuntimeException {}

/**
 * Capture exact Core::sendRedirect arguments and stand in for its terminal behavior.
 *
 * @param string $url Target passed by production code.
 * @param int $attempts Loop-counter policy.
 * @param string $type Core redirect transport.
 * @param string|int $status Existing rule/canonical response code.
 * @param bool $external Explicit core external-target mode.
 * @return never Simulated successful terminal redirect.
 * @since 1.4.0
 */
function observeRedirect(string $url, int $attempts, string $type, string|int $status, bool $external): never
{
    Context::$redirects[] = [$url, $attempts, $type, $status, $external];
    throw new RedirectObserved($url);
}

/**
 * Resolve the controlled manager-free frontend fixture without CMS construction.
 *
 * @return Core Constructor-free CMS double.
 * @since 1.4.0
 */
function evo(): Core { return Context::$core; }

/**
 * Supply static package settings, never request headers or an installed site file.
 *
 * @param string $key Package configuration key.
 * @param mixed $default Default requested by the listener.
 * @return mixed Controlled setting.
 * @since 1.4.0
 */
function config(string $key, mixed $default = null): mixed { return Context::$settings[$key] ?? $default; }

/**
 * Keep environment lookup local to the fixture's default API prefix.
 *
 * @param string $key Environment name, unused in the fixture.
 * @param mixed $default Default API prefix.
 * @return mixed The supplied default.
 * @since 1.4.0
 */
function env(string $key, mixed $default = null): mixed { return $default; }

/**
 * Resolve an inert router container; route matching never dispatches a handler.
 *
 * @param string|null $name Container binding, or null for the container itself.
 * @return mixed Controlled router/container.
 * @since 1.4.0
 */
function app(?string $name = null): mixed { return $name === null ? Context::$container : Context::$container->make($name); }

/** Return the worker's bound request without bootstrapping an Evolution site. @since 2.0.0 */
function request(): \Illuminate\Http\Request
{
    return app('request');
}

/**
 * Record real listener header arguments without sending an HTTP response.
 *
 * @param string $header Production header line.
 * @param bool $replace Standard header argument, unused by these calls.
 * @param int $responseCode Standard header argument, unused by these calls.
 * @return void
 * @throws RedirectObserved After the actual Location argument is captured.
 * @since 1.4.0
 */
function header(string $header, bool $replace = true, int $responseCode = 0): void
{
    Context::$headers[] = $header;
    if (str_starts_with($header, 'Location: ')) {
        throw new RedirectObserved(substr($header, strlen('Location: ')));
    }
}
