<?php namespace Seiger\sSeo;

/** Map publishable configuration to a test prefix without touching the host. @since 2.0.0 */
function config_path(string $path, bool $custom): string
{
    return ($custom ? 'custom/' : '') . $path;
}

/** Identify public assets in the provider's publish registry. @since 2.0.0 */
function public_path(string $path): string
{
    return 'public/' . $path;
}
