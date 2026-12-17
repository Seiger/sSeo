<?php namespace Seiger\sSeo\Support;

/**
 * Identify which traversal-wide finite limit stopped sitemap processing.
 *
 * No partial result is successful; callers may distinguish limits from read failures.
 *
 * @since 1.4.0
 */
final class SitemapLimitExceeded extends SitemapReadException
{
    /**
     * Expose the configured limit name without reflecting source data.
     *
     * @param string $limit Fixed sitemap_limits key that was exceeded.
     * @since 1.4.0
     */
    public function __construct(public readonly string $limit)
    {
        parent::__construct('limit:' . $limit);
    }
}
