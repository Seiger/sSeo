<?php

namespace Seiger\sSeo\Tests\Fixtures\TemplateParser {
    /**
     * Supply package configuration to the real frontend renderer without CMS startup.
     *
     * @since 1.4.0
     */
    final class Context
    {
        public static array $settings = [];
    }
}

namespace Seiger\sSeo {
    /**
     * Read only fixture package configuration; no request, site DB or filesystem.
     *
     * @param string $key Exact production package configuration path.
     * @param mixed $default Fallback when the option is absent.
     * @return mixed Controlled configuration value.
     * @since 1.4.0
     */
    function config(string $key, mixed $default = null): mixed
    {
        return Tests\Fixtures\TemplateParser\Context::$settings[$key] ?? $default;
    }
}
