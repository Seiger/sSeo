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
