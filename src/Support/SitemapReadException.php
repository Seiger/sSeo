<?php namespace Seiger\sSeo\Support;

/**
 * Report an incomplete sitemap operation instead of returning/caching a partial count.
 *
 * The reason is a fixed machine-readable category, never a source path or payload.
 * Generator consumers must discard values already received when this is thrown.
 *
 * @since 1.4.0
 */
class SitemapReadException extends \RuntimeException
{
    /**
     * Carry a stable failure category for integrations and the manager dashboard.
     *
     * @param string $reason Fixed read/configuration failure category.
     * @since 1.4.0
     */
    public function __construct(public readonly string $reason)
    {
        parent::__construct('Sitemap reading did not complete: ' . $reason);
    }
}
