<?php

namespace Seiger\sSeo {
    /**
     * Supply the bound request to canonical metadata without resolving a CMS singleton.
     *
     * Identity/config and package config use the existing restorable shared fixtures.
     *
     * @return \Illuminate\Http\Request Current isolated frontend/backend request.
     * @since 1.4.0
     */
    function request(): \Illuminate\Http\Request
    {
        return Tests\Fixtures\ResourceSeo\Context::$request;
    }
}

namespace Seiger\sSeo\Support {
    /** Provide the head rendering mode without loading a site configuration. @since 2.0.0 */
    function config(string $key, mixed $default = null): mixed
    {
        return \Seiger\sSeo\config($key, $default);
    }
}
