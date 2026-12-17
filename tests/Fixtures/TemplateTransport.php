<?php

namespace Seiger\sSeo\Tests\Fixtures\TemplateTransport {
    /**
     * Capture only manager navigation and package config without a CMS response.
     *
     * @since 1.4.0
     */
    final class Context
    {
        public static array $settings = [];
        public static array $flash = [];
        public static array $diagnostics = [];
    }

    /**
     * Replace back-navigation/session transport while real controller SQL runs.
     *
     * @since 1.4.0
     */
    final class Redirect
    {
        /**
         * Keep navigation inside this in-process fixture.
         *
         * @return self Inert back-response builder.
         * @since 1.4.0
         */
        public function back(): self { return $this; }

        /**
         * Record the controller's success message without a session backend.
         *
         * @param string $key Flash channel.
         * @param mixed $value Message value.
         * @return self Inert response.
         * @since 1.4.0
         */
        public function with(string $key, mixed $value): self
        {
            Context::$flash[$key] = $value;
            return $this;
        }
    }
}

namespace Seiger\sSeo\Controllers {
    use Seiger\sSeo\Tests\Fixtures\TemplateTransport\Context;
    use Seiger\sSeo\Tests\Fixtures\TemplateTransport\Redirect;

    /**
     * Avoid constructing a translator when exercising controller boundaries.
     *
     * @param string $key Fixed production lexicon key.
     * @return string The key as a deterministic message.
     * @since 1.4.0
     */
    function __(string $key): string { return $key; }

    /**
     * Supply package configuration only; no installed site settings are read.
     *
     * @param string $key Configuration name.
     * @param mixed $default Requested default.
     * @return mixed Fixture value.
     * @since 1.4.0
     */
    function config(string $key, mixed $default = null): mixed { return Context::$settings[$key] ?? $default; }

    /**
     * Replace only the final HTTP/session response after the real writer finishes.
     *
     * @return Redirect Inert transport adapter.
     * @since 1.4.0
     */
    function redirect(): Redirect { return new Redirect(); }

    /**
     * Record settings transaction diagnostics without writing to a shared server log.
     *
     * @param string $message Internal filesystem failure detail.
     * @return bool The diagnostic was captured by the isolated fixture.
     * @since 1.4.0
     */
    function error_log(string $message): bool
    {
        Context::$diagnostics[] = $message;
        return true;
    }
}
