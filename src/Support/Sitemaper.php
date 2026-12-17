<?php namespace Seiger\sSeo\Support;

use Illuminate\Support\Facades\Cache;

/**
 * Read local sitemaps and indexes under a shared trusted-directory policy.
 *
 * All public entry points and recursive children validate canonical files before
 * opening content. XMLReader receives an already-open local stream, never a URI;
 * fallback and gzip use that same boundary. Traversal-wide finite budgets stop
 * incomplete operations before cache writes; no remote transport is provided.
 */
class Sitemaper
{
    /** @var array<string, int> Per-request counts keyed by canonical source and policy. */
    private static array $runtime = [];

    /**
     * Count url entries, using policy-versioned runtime and persistent caches.
     *
     * Root authorization precedes every cache lookup. An empty configured directory
     * list selects defined CMS base/storage directories; invalid config denies all.
     * Index children are checked with one source policy and finite budget on a cache
     * miss. Only a complete successful traversal enters either cache.
     *
     * @param string $pathOrUrl Absolute local source path; URLs and wrappers are denied.
     * @return int Complete count across authorized children; zero for a denied/missing root.
     * @throws SitemapReadException On incomplete reading or a configured limit violation.
     */
    public static function count(string $pathOrUrl): int
    {
        $budget = static::budget();
        $policy = self::policy();
        $path = $policy->resolve($pathOrUrl);
        $budget->checkTime();
        if ($path === null) {
            return 0;
        }
        $key = 'pagesInSitemap.local.v2.' . hash('sha256', static::class . "\0" . $path . "\0" . $policy->fingerprint() . "\0" . $budget->fingerprint());
        if (isset(self::$runtime[$key])) {
            return self::$runtime[$key];
        }
        $cached = Cache::get($key);
        $budget->checkTime();
        if (is_int($cached) && $cached >= 0) {
            return self::$runtime[$key] = $cached;
        }
        $visited = [];
        $count = 0;
        foreach (static::walk($path, $policy, $visited, $budget) as $loc) {
            $budget->checkTime();
            $count++;
        }
        $budget->checkTime();
        Cache::forever($key, $count);
        return self::$runtime[$key] = $count;
    }

    /**
     * Yield page loc values from authorized local sitemaps, recursively for indexes.
     *
     * Page URLs are returned as data and never fetched. A relative index loc resolves
     * against its index directory. A caller catching a read/limit exception must
     * discard any URLs already received. Resources close on failure or generator release.
     *
     * @param string $pathOrUrl Absolute local source path, optionally gzip-compressed.
     * @return \Generator<string> Nonempty decoded page URLs from authorized sources.
     * @throws SitemapReadException When reading fails or a shared limit is reached.
     */
    public static function eachUrl(string $pathOrUrl): \Generator
    {
        $budget = static::budget();
        $visited = [];
        foreach (static::walk($pathOrUrl, self::policy(), $visited, $budget) as $loc) {
            $budget->checkTime();
            if ($loc !== '') {
                yield $loc;
                $budget->checkTime();
            }
        }
    }

    /**
     * Detect an authorized local document's root without traversing its children.
     *
     * @param string $pathOrUrl Absolute local file path; no remote or wrapper syntax.
     * @return 'urlset'|'sitemapindex'|'unknown' Unknown for denied, DTD or unrecognized sources.
     * @throws SitemapReadException On incomplete input or a root-file budget violation.
     */
    public static function detectType(string $pathOrUrl): string
    {
        $budget = static::budget();
        $path = self::policy()->resolve($pathOrUrl);
        $budget->checkTime();
        if ($path !== null) {
            $budget->enterFile(0);
            foreach (static::entries($path, $budget) as $entry) {
                return $entry['value'];
            }
        }
        return 'unknown';
    }

    /**
     * Obtain the server-defined directory policy independently of request data.
     *
     * An explicit nonempty list replaces defaults. Missing CMS constants contribute
     * no roots; malformed configuration never falls back to broader directories.
     *
     * @return LocalSitemapPolicy Immutable directory authority for one traversal.
     * @since 1.4.0
     */
    private static function policy(): LocalSitemapPolicy
    {
        $directories = config('seiger.settings.sSeo.sitemap_allowed_directories', []);
        if ($directories === []) {
            $directories = [];
            foreach (['EVO_BASE_PATH', 'EVO_STORAGE_PATH'] as $name) {
                if (defined($name)) {
                    $directories[] = constant($name);
                }
            }
        }
        return new LocalSitemapPolicy($directories);
    }

    /**
     * Validate each root/child before any content access and guard canonical cycles.
     *
     * Canonical paths preserve case, so case-sensitive siblings remain distinct.
     * Denied children are skipped while allowed siblings continue to be processed.
     * Unique admitted files consume the same depth/files/bytes/deadline budget.
     *
     * @param string $source Root or decoded index loc.
     * @param LocalSitemapPolicy $policy Shared trusted-directory policy.
     * @param array<string, true> $visited Canonical sources already visited.
     * @param SitemapBudget $budget Shared traversal-wide accounting.
     * @param string|null $parent Canonical index file for relative child resolution.
     * @param int $depth Index edges from the root, whose depth is zero.
     * @return \Generator<string> Page loc per url entry, including empty locs for count().
     * @since 1.4.0
     */
    private static function walk(string $source, LocalSitemapPolicy $policy, array &$visited, SitemapBudget $budget, ?string $parent = null, int $depth = 0): \Generator
    {
        $budget->checkTime();
        $path = $policy->resolve($source, $parent);
        $budget->checkTime();
        if ($path === null || isset($visited[$path])) {
            return;
        }
        $budget->enterFile($depth);
        $visited[$path] = true;
        foreach (static::entries($path, $budget) as $entry) {
            $budget->checkTime();
            if ($entry['type'] === 'url') {
                yield $entry['value'];
            } elseif ($entry['type'] === 'sitemap' && $entry['value'] !== '') {
                yield from static::walk($entry['value'], $policy, $visited, $budget, $path, $depth + 1);
            }
        }
    }

    /**
     * Stage complete budgeted input before parsing, without exposing a source URI to libxml.
     *
     * External DTD loading, validation and entity substitution remain disabled. DTD
     * documents are rejected. Both parsers use the same bounded staged bytes;
     * all resources close on limit/error or early generator release.
     *
     * @param string $path Canonical local file already admitted by the policy.
     * @param SitemapBudget $budget Shared source/output byte and deadline accounting.
     * @return \Generator<array{type: string, value: string}> Root, url and child-sitemap entries.
     * @since 1.4.0
     */
    protected static function entries(string $path, SitemapBudget $budget): \Generator
    {
        $budget->checkTime();
        $source = static::openLocal($path);
        if ($source === false) {
            throw new SitemapReadException('source_read');
        }
        $stream = SitemapInput::stage($source, str_ends_with(strtolower($path), '.gz'), $budget);
        $reader = null;
        try {
            if (fstat($stream)['size'] === 0) {
                throw new SitemapReadException('empty');
            }
            $budget->checkTime();
            if (static::useXmlReader()) {
                $flags = LIBXML_NONET | LIBXML_COMPACT;
                if (defined('LIBXML_NO_XXE')) {
                    $flags |= constant('LIBXML_NO_XXE');
                }
                $reader = self::xmlOperation(static fn() => \XMLReader::fromStream($stream, null, $flags), $budget);
                foreach ([\XMLReader::LOADDTD, \XMLReader::DEFAULTATTRS, \XMLReader::VALIDATE, \XMLReader::SUBST_ENTITIES] as $property) {
                    $reader->setParserProperty($property, false);
                }
                $root = '';
                while (self::xmlOperation(static fn() => $reader->read(), $budget)) {
                    if ($reader->nodeType === \XMLReader::DOC_TYPE) {
                        return;
                    }
                    if ($reader->nodeType === \XMLReader::ELEMENT) {
                        $root = $reader->localName;
                        break;
                    }
                }
                if (!in_array($root, ['urlset', 'sitemapindex'], true)) {
                    return;
                }
                $budget->checkTime();
                yield ['type' => 'root', 'value' => $root];
                while (self::xmlOperation(static fn() => $reader->read(), $budget)) {
                    if ($reader->nodeType !== \XMLReader::ELEMENT || $reader->depth !== 1) {
                        continue;
                    }
                    if (($root === 'urlset' && $reader->localName === 'url')
                        || ($root === 'sitemapindex' && $reader->localName === 'sitemap')) {
                        $depth = $reader->depth;
                        $loc = '';
                        if (!$reader->isEmptyElement) {
                            while (self::xmlOperation(static fn() => $reader->read(), $budget)) {
                                if ($reader->nodeType === \XMLReader::END_ELEMENT && $reader->depth === $depth) {
                                    break;
                                }
                                if ($reader->nodeType === \XMLReader::ELEMENT && $reader->depth === $depth + 1 && $reader->localName === 'loc') {
                                    $loc = trim(self::xmlOperation(static fn() => $reader->readString(), $budget));
                                }
                            }
                        }
                        yield ['type' => $root === 'urlset' ? 'url' : 'sitemap', 'value' => $loc];
                    }
                }
                return;
            }
            $budget->checkTime();
            $xml = stream_get_contents($stream);
            $budget->checkTime();
            if ($xml === false) {
                throw new SitemapReadException('temporary_stream');
            }
            if (preg_match('~<!DOCTYPE|<!ENTITY~i', $xml)) {
                return;
            }
            if (str_starts_with($xml, "\xEF\xBB\xBF")) {
                $xml = substr($xml, 3);
            }
            $xml = preg_replace('~<!--.*?-->|<\?.*?\?>~s', '', $xml);
            if (!preg_match('~\A\s*<(urlset|sitemapindex)\b~', $xml, $root)) {
                return;
            }
            if (!preg_match('~(?:</' . $root[1] . '\s*>|<' . $root[1] . '\b[^>]*/\s*>)\s*\z~s', $xml)) {
                throw new SitemapReadException('xml');
            }
            $budget->checkTime();
            yield ['type' => 'root', 'value' => $root[1]];
            $tag = $root[1] === 'urlset' ? 'url' : 'sitemap';
            $pattern = '~<' . $tag . '\b(?:[^>]*/\s*>|[^>]*>(.*?)</' . $tag . '\s*>)~is';
            $offset = 0;
            while (true) {
                $budget->checkTime();
                $opening = preg_match('~<' . $tag . '\b~i', $xml, $start, PREG_OFFSET_CAPTURE, $offset);
                $matched = preg_match($pattern, $xml, $entry, PREG_OFFSET_CAPTURE, $offset);
                $budget->checkTime();
                if ($matched === false || $opening === false
                    || ($opening === 1 && ($matched === 0 || $start[0][1] !== $entry[0][1]))) {
                    throw new SitemapReadException('xml');
                }
                if ($matched === 0) {
                    break;
                }
                $offset = $entry[0][1] + strlen($entry[0][0]);
                $content = $entry[1][0] ?? '';
                if (preg_match('~<' . $tag . '\b~i', $content)) {
                    throw new SitemapReadException('xml');
                }
                $loc = '';
                if (preg_match('~<loc\b[^>]*>(.*?)</loc\s*>~is', $content, $match)) {
                    $loc = self::decodeLoc($match[1]);
                } elseif (preg_match('~<loc\b~i', $content) && !preg_match('~<loc\b[^>]*/\s*>~i', $content)) {
                    throw new SitemapReadException('xml');
                }
                yield ['type' => $tag, 'value' => $loc];
            }

        } finally {
            if ($reader !== null) {
                $reader->close();
            }
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
    }

    /**
     * Open only the authorized raw local file; staging owns decompression/accounting.
     *
     * @param string $path Canonical source already admitted by LocalSitemapPolicy.
     * @return resource|false Read-only raw stream, transferred to the staging helper.
     * @since 1.4.0
     */
    protected static function openLocal(string $path)
    {
        return fopen($path, 'rb');
    }

    /**
     * Create one finite budget shared by all branches and descendants of an operation.
     *
     * @return SitemapBudget Validated configuration and monotonic deadline.
     * @throws SitemapReadException For malformed configuration.
     * @since 1.4.0
     */
    private static function budget(): SitemapBudget
    {
        return new SitemapBudget(config('seiger.settings.sSeo.sitemap_limits', []), static fn(): float => static::now());
    }

    /**
     * Read monotonic seconds; tests may override this without sleeping.
     *
     * @return float High-resolution monotonic seconds.
     * @throws SitemapReadException If the system clock is unavailable.
     * @since 1.4.0
     */
    protected static function now(): float
    {
        $time = hrtime(true);
        if ($time === false) {
            throw new SitemapReadException('clock');
        }
        return $time / 1e9;
    }

    /**
     * Convert libxml parse failures to explicit incomplete-read errors, scoped to one call.
     *
     * No global PHP warning/deprecation filter or error-reporting change is used.
     * Internal-error mode is restored before any generator yield; a preexisting
     * libxml error queue is preserved rather than discarded.
     *
     * @param callable(): mixed $operation One XMLReader operation that can parse input.
     * @param SitemapBudget $budget Deadline checked before and after the operation.
     * @return mixed Native operation result on successful parsing.
     * @throws SitemapReadException For malformed XML or exhausted time budget.
     * @since 1.4.0
     */
    private static function xmlOperation(callable $operation, SitemapBudget $budget): mixed
    {
        $budget->checkTime();
        $mode = libxml_use_internal_errors(true);
        $previous = count(libxml_get_errors());
        try {
            $result = $operation();
            foreach (array_slice(libxml_get_errors(), $previous) as $error) {
                if ($error->level >= LIBXML_ERR_ERROR) {
                    throw new SitemapReadException('xml');
                }
            }
        } finally {
            if ($previous === 0) { libxml_clear_errors(); }
            libxml_use_internal_errors($mode);
        }
        $budget->checkTime();
        return $result;
    }

    /**
     * Select XMLReader when available; subclasses may exercise the same fallback contract.
     *
     * @return bool Whether the streaming parser is available in this PHP build.
     * @since 1.4.0
     */
    protected static function useXmlReader(): bool
    {
        return class_exists(\XMLReader::class);
    }

    /**
     * Decode a fallback loc as XML text without URL-decoding any filesystem path.
     *
     * @param string $value Raw loc content from an already-authorized local stream.
     * @return string Trimmed text, with CDATA text retained and XML entities decoded once.
     * @since 1.4.0
     */
    private static function decodeLoc(string $value): string
    {
        if (preg_match('~\A\s*<!\[CDATA\[(.*?)\]\]>\s*\z~s', $value, $match)) {
            return trim($match[1]);
        }
        return trim(html_entity_decode(strip_tags($value), ENT_QUOTES | ENT_XML1, 'UTF-8'));
    }
}
