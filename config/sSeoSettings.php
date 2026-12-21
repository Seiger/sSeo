<?php return [
    "meta_tags_mode" => "replace",
    "manage_www" => 0,
    "paginates_get" => "page",
    "noindex_get" => [
        "",
    ],
    "redirects_enabled" => 1,
    "redirect_skip_prefixes" => [],
    "redirect_preserve_prefixes" => [],
    // Shared automatic redirect/canonical and absolute manager-return origins; explicit canonical targets remain independent.
    "redirect_trusted_origins" => [],
    // Correct case only for verified public CMS aliases. Custom routes keep their URI.
    "force_lowercase" => false,
    "generate_sitemap" => 1,
    // Empty selects defined CMS base/storage directories; a nonempty list replaces them.
    "sitemap_allowed_directories" => [],
    "sitemap_limits" => [
        "max_depth" => 8,
        "max_files" => 64,
        "max_bytes" => 33554432,
        "max_uncompressed_bytes" => 67108864,
        "max_time_ms" => 2000,
    ],
    // Output limits: positive native integers, bounded by Sitemap protocol maxima.
    "sitemap_write_limits" => [
        "max_urls" => 50000,
        "max_bytes" => 52428800,
    ],
    // Aggregate bounds for automatic splitting; per-file limits remain above.
    "sitemap_split_limits" => [
        "max_parts" => 1000,
        "max_total_urls" => 1000000,
    ],
    "product_attribute_aliases" => [],
    // Only these exact snippet names may run from original SEO fallback templates.
    "template_snippet_allowlist" => [],
    "gtm_container_id" => "",
    "ga4_measurement_id" => "",
];
