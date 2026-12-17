<?php namespace Seiger\sSeo\Support;

/**
 * Stage a complete, budgeted XML stream from one already-authorized local handle.
 *
 * Fixed-size input chunks prevent whole-archive inflation. Decoded chunks are
 * charged before retention; the owned temp stream spills after one MiB. No
 * source URI, wrapper or path is opened by this helper.
 *
 * @since 1.4.0
 */
final class SitemapInput
{
    /**
     * Read and optionally inflate every gzip member under the same traversal budget.
     *
     * Input closes on success/failure; callers own the returned rewound stream.
     * Truncated members or trailing non-gzip data fail instead of accepting a prefix.
     *
     * @param resource $source Authorized local raw stream, transferred to this helper.
     * @param bool $gzip Whether the canonical source filename ends with .gz.
     * @param SitemapBudget $budget Shared input/output/deadline accounting.
     * @return resource Complete bounded XML stream.
     * @throws SitemapReadException On incomplete input or budget exhaustion.
     * @since 1.4.0
     */
    public static function stage($source, bool $gzip, SitemapBudget $budget)
    {
        $target = null;
        $complete = false;
        try {
            $target = fopen('php://temp/maxmemory:1048576', 'w+b');
            if ($target === false) {
                throw new SitemapReadException('temporary_stream');
            }
            $context = null;
            $pending = '';
            $members = 0;
            while (!feof($source)) {
                $budget->checkTime();
                $chunk = fread($source, $budget->readLength());
                if ($chunk === false || ($chunk === '' && !feof($source))) {
                    throw new SitemapReadException('source_read');
                }
                $budget->consumeBytes(strlen($chunk));
                if (!$gzip) {
                    self::append($target, $chunk, $budget);
                    continue;
                }
                $pending .= $chunk;
                while ($pending !== '') {
                    $budget->checkTime();
                    if ($context === null) {
                        if (strlen($pending) < 2) {
                            break;
                        }
                        if (substr($pending, 0, 2) !== "\x1f\x8b" || !extension_loaded('zlib')) {
                            throw new SitemapReadException('gzip');
                        }
                        $context = inflate_init(ZLIB_ENCODING_GZIP);
                        if ($context === false) {
                            throw new SitemapReadException('gzip');
                        }
                    }
                    $before = inflate_get_read_len($context);
                    $decoded = inflate_add($context, $pending, ZLIB_SYNC_FLUSH);
                    if ($decoded === false) {
                        throw new SitemapReadException('gzip');
                    }
                    self::append($target, $decoded, $budget);
                    $consumed = inflate_get_read_len($context) - $before;
                    if (inflate_get_status($context) === ZLIB_STREAM_END) {
                        $members++;
                        $context = null;
                        $pending = substr($pending, $consumed);
                    } else {
                        if ($consumed !== strlen($pending)) {
                            throw new SitemapReadException('gzip');
                        }
                        $pending = '';
                    }
                }
            }
            if ($gzip && ($context !== null || $pending !== '' || $members === 0)) {
                throw new SitemapReadException('gzip_truncated');
            }
            $budget->checkTime();
            if (!rewind($target)) {
                throw new SitemapReadException('temporary_stream');
            }
            $complete = true;
            return $target;
        } finally {
            if (is_resource($source)) { fclose($source); }
            if (!$complete && is_resource($target)) { fclose($target); }
        }
    }

    /**
     * Charge decoded bytes before storage and reject failed/partial temp writes.
     *
     * @param resource $target Owned bounded temporary stream.
     * @param string $value One plain or decompressed input chunk.
     * @param SitemapBudget $budget Shared accounting and deadline.
     * @return void
     * @throws SitemapReadException On incomplete staging or a limit violation.
     * @since 1.4.0
     */
    private static function append($target, string $value, SitemapBudget $budget): void
    {
        $length = strlen($value);
        $budget->consumeUncompressed($length);
        $offset = 0;
        while ($offset < $length) {
            $budget->checkTime();
            $written = fwrite($target, substr($value, $offset));
            if ($written === false || $written === 0) {
                throw new SitemapReadException('temporary_stream');
            }
            $offset += $written;
        }
    }
}
