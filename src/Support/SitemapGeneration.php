<?php

namespace Seiger\sSeo\Support;

use InvalidArgumentException;

/**
 * Bind one admitted sitemap generation to its canonical file and coordination stamp.
 *
 * Register before collecting resource data. The token is an internal concurrency
 * handle, never an HTTP parameter or an authorization credential. A newer admitted
 * attempt supersedes it permanently, including when that newer attempt fails.
 *
 * @since 1.4.0
 */
final class SitemapGeneration
{
    /**
     * Carry the writer-issued immutable identity between collection and publication.
     *
     * @param string $file Canonical fixed sitemap destination.
     * @param string $stamp Opaque 64-character lowercase hex generation stamp.
     * @since 1.4.0
     */
    public function __construct(public readonly string $file, public readonly string $stamp)
    {
        if ($file === '' || !preg_match('/\A[0-9a-f]{64}\z/', $stamp)) {
            throw new InvalidArgumentException('Invalid sitemap generation handle.');
        }
    }
}
