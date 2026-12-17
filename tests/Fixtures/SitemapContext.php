<?php

namespace Seiger\sSeo\Tests\Fixtures\Sitemap {
    use Seiger\sSeo\Support\Sitemaper;

    /**
     * Supply server config and record actual local-content open attempts in memory.
     *
     * @since 1.4.0
     */
    final class Context
    {
        public static mixed $directories = [];
        public static array $opened = [];
        public static array $streams = [];
        public static bool $xmlReader = true;
        public static array $wrapperAttempts = [];
    }

    /**
     * Exercise both real parser branches while observing their shared I/O boundary.
     *
     * @since 1.4.0
     */
    final class Probe extends Sitemaper
    {
        /**
         * Record approved paths before the unchanged local file/gzip opener runs.
         *
         * @param string $path Canonical path admitted by production policy.
         * @return resource|false Real local stream or failure.
         * @since 1.4.0
         */
        protected static function openLocal(string $path)
        {
            Context::$opened[] = $path;
            $stream = parent::openLocal($path);
            if (is_resource($stream)) {
                Context::$streams[] = $stream;
            }
            return $stream;
        }

        /**
         * Force the regex fallback without changing installed PHP extensions.
         *
         * @return bool Fixture parser selection.
         * @since 1.4.0
         */
        protected static function useXmlReader(): bool { return Context::$xmlReader; }
    }

    /**
     * Record forbidden wrapper probes without contacting any network or filesystem.
     *
     * @since 1.4.0
     */
    final class Wrapper
    {
        public mixed $context;

        /**
         * Fail any attempted open and retain proof of the unexpected boundary call.
         *
         * @param string $path Requested URI.
         * @param string $mode Open mode.
         * @param int $options PHP stream flags.
         * @param mixed $openedPath PHP output path parameter.
         * @return bool Always false; no I/O is performed.
         * @since 1.4.0
         */
        public function stream_open(string $path, string $mode, int $options, mixed &$openedPath): bool
        {
            Context::$wrapperAttempts[] = $path;
            return false;
        }

        /**
         * Detect forbidden metadata probes as well as content reads.
         *
         * @param string $path Requested URI.
         * @param int $flags PHP stat flags.
         * @return false No resource exists in this inert wrapper.
         * @since 1.4.0
         */
        public function url_stat(string $path, int $flags): false
        {
            Context::$wrapperAttempts[] = $path;
            return false;
        }
    }
}

namespace Seiger\sSeo\Support {
    /**
     * Supply only the sitemap server policy without constructing a CMS application.
     *
     * @param string $key Production configuration key.
     * @param mixed $default Unchanged default forwarded for unrelated support code.
     * @return mixed In-memory directory policy.
     * @since 1.4.0
     */
    function config(string $key, mixed $default = null): mixed
    {
        return $key === 'seiger.settings.sSeo.sitemap_allowed_directories'
            ? \Seiger\sSeo\Tests\Fixtures\Sitemap\Context::$directories : \config($key, $default);
    }
}
