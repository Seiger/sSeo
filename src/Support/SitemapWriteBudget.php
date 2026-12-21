<?php

namespace Seiger\sSeo\Support;

use InvalidArgumentException;

/**
 * Count accepted URL elements and exact UTF-8 XML bytes from serialized entry sizes.
 *
 * Protocol maxima are hard ceilings. This bounds accepted output, not upstream
 * query arrays, a single serializer allocation, elapsed time or exact PHP heap use.
 *
 * @since 1.4.0
 */
final class SitemapWriteBudget
{
    public const DEFAULTS = ['max_urls' => 50000, 'max_bytes' => 52428800];
    private array $limits;
    private int $urls = 0;
    private int $bytes;

    /**
     * Validate strict partial overrides and reserve the complete document envelope.
     *
     * @param mixed $configured sitemap_write_limits; missing config supplies [].
     * @param int $envelopeBytes Actual declaration, opening and closing tags/newlines.
     * @throws InvalidArgumentException On invalid keys/types/ranges or envelope size.
     * @throws SitemapWriteLimitExceeded When even an empty document cannot fit.
     * @since 1.4.0
     */
    public function __construct(mixed $configured = [], int $envelopeBytes = 0)
    {
        if (!is_array($configured) || $envelopeBytes < 0) {
            throw new InvalidArgumentException('Invalid sitemap write limits.');
        }
        $this->limits = self::DEFAULTS;
        foreach ($configured as $name => $value) {
            if (!array_key_exists($name, self::DEFAULTS) || !is_int($value)
                || $value < 1 || $value > self::DEFAULTS[$name]) {
                throw new InvalidArgumentException('Invalid sitemap write limits.');
            }
            $this->limits[$name] = $value;
        }
        $this->bytes = $envelopeBytes;
        if ($this->bytes > $this->limits['max_bytes']) { throw new SitemapWriteLimitExceeded('max_bytes'); }
    }

    /**
     * Check one already-serialized, normalized and deduplicated entry before append.
     *
     * Rejected entries never update counters. Subtraction avoids overflowing byte
     * totals; a boundary-equal document is valid, while the next byte/URL fails.
     *
     * @param string $entry Complete encoded url element including its whitespace.
     * @return void When both finite budgets still admit the entry.
     * @throws SitemapWriteLimitExceeded Before accepting an oversized entry.
     * @since 1.4.0
     */
    public function accept(string $entry): void
    {
        $this->acceptBytes(strlen($entry));
    }

    /**
     * Admit one serialized entry by its exact length without materializing it again.
     *
     * @param int $bytes Nonnegative UTF-8 XML byte length, including entry whitespace.
     * @throws InvalidArgumentException On an invalid internal byte count.
     * @throws SitemapWriteLimitExceeded Before accepting URL or byte overflow.
     * @since 1.4.0
     */
    public function acceptBytes(int $bytes): void
    {
        if ($bytes < 0) { throw new InvalidArgumentException('Invalid sitemap entry size.'); }
        if ($this->urls >= $this->limits['max_urls']) { throw new SitemapWriteLimitExceeded('max_urls'); }
        if ($bytes > $this->limits['max_bytes'] - $this->bytes) { throw new SitemapWriteLimitExceeded('max_bytes'); }
        $this->urls++;
        $this->bytes += $bytes;
    }
}
