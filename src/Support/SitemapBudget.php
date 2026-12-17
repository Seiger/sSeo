<?php namespace Seiger\sSeo\Support;

use Closure;

/**
 * Share depth, file, input/output byte and cooperative time limits across a traversal.
 *
 * Accounting is monotonic and overflow-safe. Clock injection permits deterministic
 * unit tests without sleeps; production supplies a monotonic high-resolution clock.
 *
 * @since 1.4.0
 */
final class SitemapBudget
{
    public const DEFAULTS = [
        'max_depth' => 8,
        'max_files' => 64,
        'max_bytes' => 33554432,
        'max_uncompressed_bytes' => 67108864,
        'max_time_ms' => 2000,
    ];

    private array $limits;
    private Closure $clock;
    private float $deadline;
    private int $files = 0;
    private int $bytes = 0;
    private int $uncompressed = 0;

    /**
     * Merge partial server config with finite defaults; malformed settings fail closed.
     *
     * Depth zero admits only the root. Every other value must be a positive native
     * integer; zero, numeric strings, unknown keys and nonarrays never disable caps.
     *
     * @param mixed $configured Server sitemap_limits overrides.
     * @param callable(): float $clock Monotonic seconds, including caller processing time.
     * @throws SitemapReadException For invalid configuration or clock failure.
     * @since 1.4.0
     */
    public function __construct(mixed $configured, callable $clock)
    {
        if (!is_array($configured)) {
            throw new SitemapReadException('configuration');
        }
        $this->limits = self::DEFAULTS;
        foreach ($configured as $name => $value) {
            if (!is_string($name) || !array_key_exists($name, self::DEFAULTS) || !is_int($value)
                || $value < ($name === 'max_depth' ? 0 : 1)) {
                throw new SitemapReadException('configuration');
            }
            $this->limits[$name] = $value;
        }
        $this->clock = Closure::fromCallable($clock);
        $this->deadline = $this->now() + $this->limits['max_time_ms'] / 1000;
    }

    /**
     * Stop at checkpoints before/after I/O, decompression, parsing and iterator work.
     *
     * This cannot interrupt a single blocking OS/library call; it is a cooperative
     * deadline, not a process or filesystem timeout.
     *
     * @return void
     * @throws SitemapLimitExceeded At or after the shared deadline.
     * @since 1.4.0
     */
    public function checkTime(): void
    {
        if ($this->now() >= $this->deadline) {
            throw new SitemapLimitExceeded('max_time_ms');
        }
    }

    /**
     * Admit one unique authorized source before opening it; root depth is zero.
     *
     * @param int $depth Number of index edges from the root.
     * @return void
     * @throws SitemapLimitExceeded When depth, file count or elapsed time exceeds its cap.
     * @since 1.4.0
     */
    public function enterFile(int $depth): void
    {
        $this->checkTime();
        if ($depth > $this->limits['max_depth']) {
            throw new SitemapLimitExceeded('max_depth');
        }
        if ($this->files >= $this->limits['max_files']) {
            throw new SitemapLimitExceeded('max_files');
        }
        $this->files++;
    }

    /**
     * Bound each source read, allowing only one lookahead byte to detect overflow.
     *
     * @param int $chunk Maximum native input chunk size.
     * @return int Positive read length without integer overflow.
     * @since 1.4.0
     */
    public function readLength(int $chunk = 1024): int
    {
        $remaining = $this->limits['max_bytes'] - $this->bytes;
        return $remaining >= $chunk ? $chunk : $remaining + 1;
    }

    /**
     * Charge actual raw file bytes, including compressed gzip input and index files.
     *
     * @param int $length Bytes just read, never retained if they exceed the remaining cap.
     * @return void
     * @throws SitemapLimitExceeded On aggregate input-byte or elapsed-time overflow.
     * @since 1.4.0
     */
    public function consumeBytes(int $length): void
    {
        $this->checkTime();
        if ($length < 0 || $length > $this->limits['max_bytes'] - $this->bytes) {
            throw new SitemapLimitExceeded('max_bytes');
        }
        $this->bytes += $length;
    }

    /**
     * Charge XML output for plain files and every gzip member before staging it.
     *
     * Native inflate may produce one chunk before its length is known; that chunk
     * is rejected before it can be retained by the staging stream or parser.
     *
     * @param int $length Decoded XML bytes produced by one bounded input chunk.
     * @return void
     * @throws SitemapLimitExceeded On aggregate decoded-byte or elapsed-time overflow.
     * @since 1.4.0
     */
    public function consumeUncompressed(int $length): void
    {
        $this->checkTime();
        if ($length < 0 || $length > $this->limits['max_uncompressed_bytes'] - $this->uncompressed) {
            throw new SitemapLimitExceeded('max_uncompressed_bytes');
        }
        $this->uncompressed += $length;
    }

    /**
     * Prevent counts completed under broader limits from crossing configuration changes.
     *
     * @return string Stable normalized limit identity for cache keys.
     * @since 1.4.0
     */
    public function fingerprint(): string
    {
        return hash('sha256', serialize($this->limits));
    }

    /**
     * Validate a clock reading rather than silently abandoning the time budget.
     *
     * @return float Finite monotonic seconds.
     * @throws SitemapReadException When the supplied clock fails.
     * @since 1.4.0
     */
    private function now(): float
    {
        $time = ($this->clock)();
        if ((!is_int($time) && !is_float($time)) || !is_finite((float)$time)) {
            throw new SitemapReadException('clock');
        }
        return (float)$time;
    }
}
