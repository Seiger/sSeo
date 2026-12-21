<?php

namespace Seiger\sSeo\Support;

use RuntimeException;
use Throwable;

/**
 * Keep robots/llms content, path and exception contracts on the shared publisher.
 *
 * The inherited transport validates UTF-8 text and trusted local roots, then
 * performs checked per-file publication. Sitemap filenames remain unavailable.
 *
 * @since 1.4.0
 */
class SeoTextFileWriter extends AtomicSeoFileWriter
{
    /** @return list<string> The two existing public text editors only. @since 1.4.0 */
    protected function filenames(): array { return ['robots.txt', 'llms.txt']; }

    /**
     * Retain the existing manager catch/flash contract for native write failures.
     *
     * @param Throwable $cause Original publication diagnostic.
     * @return RuntimeException Text-specific exception retaining its cause.
     * @since 1.4.0
     */
    protected function writeFailure(Throwable $cause): RuntimeException
    {
        return new SeoTextWriteException('Cannot save SEO text file.', 0, $cause);
    }
}
