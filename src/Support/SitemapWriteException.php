<?php

namespace Seiger\sSeo\Support;

/**
 * Propagate a failed sitemap publication without reporting a partial file as saved.
 *
 * The previous exception retains server-side I/O diagnostics; callers must handle
 * the failure separately from a resource save that may already have completed.
 *
 * @since 1.4.0
 */
class SitemapWriteException extends \RuntimeException
{
}
