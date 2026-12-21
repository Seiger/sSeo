<?php

namespace Seiger\sSeo\Support;

/**
 * Reject an oversized generated sitemap before any file publication starts.
 *
 * This write-side exception is distinct from reader traversal limits. The old
 * sitemap remains untouched; callers must not treat a prefix as successful XML.
 *
 * @since 1.4.0
 */
final class SitemapWriteLimitExceeded extends SitemapWriteException
{
    /**
     * Identify a fixed output-budget key without reflecting sitemap content.
     *
     * @param string $limit max_urls or max_bytes for the rejected document.
     * @since 1.4.0
     */
    public function __construct(public readonly string $limit)
    {
        parent::__construct('Sitemap write limit exceeded: ' . $limit);
    }
}
