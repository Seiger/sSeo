<?php

namespace Seiger\sSeo\Support;

use ErrorException;
use RuntimeException;
use Throwable;

/**
 * Spool serialized entries to a private temporary file instead of retaining the XML in PHP.
 *
 * Only normalized URL keys, offsets and lengths remain in memory. Generator mode
 * preserves last metadata for an identical raw URL while retaining the first raw
 * spelling of a normalized URL. Direct prepared rows remain first-entry-wins.
 * Temporary disk use can grow with duplicate replacements; it is not a disk quota.
 *
 * @since 1.4.0
 */
class SitemapDocument
{
    private const HEADER = '<?xml version="1.0" encoding="UTF-8"?>' . PHP_EOL
        . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . PHP_EOL;
    private const FOOTER = '</urlset>' . PHP_EOL;
    private mixed $stream = null;
    private array $offsets = [];
    private array $lengths = [];
    private array $origins = [];
    private ?SitemapWriteBudget $countBudget = null;
    private bool $closed = false;

    /** Bind raw output limits without opening a file or reading generator resources. @since 1.4.0 */
    public function __construct(private mixed $limits = [], private bool $replaceExact = false) {}

    /**
     * Serialize one admitted row, retaining only its last required disk position.
     *
     * The controller supplies validated raw and normalized loc text. Optional
     * metadata validation stays in SitemapXml. Unique URL overflow stops collection;
     * byte overflow is checked against final replacements before publication.
     *
     * @param string $rawLoc Original URL spelling before controller normalization.
     * @param string $loc Normalized URL used as the deduplication key.
     * @param array<string,mixed> $row Metadata from one resource or prepared row.
     * @since 1.4.0
     */
    public function add(string $rawLoc, string $loc, array $row): void
    {
        $this->assertOpen();
        if (isset($this->offsets[$loc]) && (!$this->replaceExact || $this->origins[$loc] !== $rawLoc)) { return; }
        $entry = SitemapXml::entry(['loc' => $loc] + $row);
        if ($entry === null) { return; }
        if (!AtomicSeoFileWriter::accepts($entry)) { throw new \InvalidArgumentException('Invalid sitemap XML text.'); }
        $this->countBudget ??= new SitemapWriteBudget($this->limits, strlen(self::HEADER) + strlen(self::FOOTER));
        if (!isset($this->offsets[$loc])) { $this->countBudget->acceptBytes(0); }
        try {
            if ($this->stream === null) {
                $this->stream = $this->io('tmpfile');
                if ($this->stream === false) { throw new RuntimeException('Cannot create sitemap spool.'); }
            }
            if ($this->io('fseek', $this->stream, 0, SEEK_END) !== 0) { throw new RuntimeException('Cannot seek sitemap spool.'); }
            $offset = $this->io('ftell', $this->stream);
            if (!is_int($offset) || $offset < 0) { throw new RuntimeException('Cannot locate sitemap spool entry.'); }
            $length = strlen($entry);
            for ($position = 0; $position < $length; $position += $written) {
                $chunk = substr($entry, $position, 8192);
                $written = $this->io('fwrite', $this->stream, $chunk);
                if (!is_int($written) || $written <= 0 || $written > strlen($chunk)) { throw new RuntimeException('Incomplete sitemap spool write.'); }
            }
            $this->offsets[$loc] = $offset;
            $this->lengths[$loc] = $length;
            if ($this->replaceExact) { $this->origins[$loc] = $rawLoc; }
        } catch (Throwable $exception) { throw new SitemapWriteException('Cannot spool sitemap XML.', 0, $exception); }
    }

    /** Check exact final URL/byte totals, including the envelope, before selecting a publisher. @since 1.4.0 */
    public function validate(): void
    {
        $this->assertOpen();
        $budget = new SitemapWriteBudget($this->limits, strlen(self::HEADER) + strlen(self::FOOTER));
        foreach ($this->lengths as $length) { $budget->acceptBytes($length); }
    }

    /**
     * Yield validated XML in bounded chunks from the same owned spool.
     *
     * May be replayed after a failed publication. Caller must not mutate/close the
     * document while consuming this iterator; no source queries are repeated.
     *
     * @return \Generator<string> Complete document, with chunks of at most 8192 bytes.
     * @since 1.4.0
     */
    public function chunks(): \Generator
    {
        $this->validate();
        yield self::HEADER;
        try {
            foreach ($this->offsets as $loc => $offset) {
                if ($this->io('fseek', $this->stream, $offset) !== 0) { throw new RuntimeException('Cannot read sitemap spool position.'); }
                for ($remaining = $this->lengths[$loc]; $remaining > 0; $remaining -= strlen($chunk)) {
                    $chunk = $this->io('fread', $this->stream, min(8192, $remaining));
                    if (!is_string($chunk) || $chunk === '') { throw new RuntimeException('Incomplete sitemap spool read.'); }
                    yield $chunk;
                }
            }
        } catch (Throwable $exception) { throw new SitemapWriteException('Cannot read sitemap spool.', 0, $exception); }
        yield self::FOOTER;
    }

    /** Close/delete the owned temporary file and release URL indexes on every exit path. @since 1.4.0 */
    public function close(): void
    {
        if (is_resource($this->stream)) { fclose($this->stream); }
        $this->stream = null;
        $this->offsets = $this->lengths = $this->origins = [];
        $this->closed = true;
    }

    /** Release an abandoned document without requiring a long-lived process to exit. @since 1.4.0 */
    public function __destruct() { $this->close(); }

    /** Refuse reuse after explicit cleanup rather than silently publishing an empty file. @since 1.4.0 */
    private function assertOpen(): void
    {
        if ($this->closed) { throw new SitemapWriteException('Sitemap document is closed.'); }
    }

    /** Convert native spool warnings to checked failures, leaving other diagnostics visible. @since 1.4.0 */
    protected function io(string $function, mixed ...$arguments): mixed
    {
        $previous = null;
        $previous = set_error_handler(static function (int $severity, string $message, string $file, int $line) use (&$previous) {
            if ($severity === E_WARNING) { throw new ErrorException($message, 0, $severity, $file, $line); }
            return $previous !== null ? $previous($severity, $message, $file, $line) : false;
        });
        try { return $function(...$arguments); }
        finally { restore_error_handler(); }
    }
}
