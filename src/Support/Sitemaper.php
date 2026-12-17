<?php namespace Seiger\sSeo\Support;

use Illuminate\Support\Facades\Cache;

/**
 * Read local sitemaps and indexes under a shared trusted-directory policy.
 *
 * All public entry points and recursive children validate canonical files before
 * opening content. XMLReader receives an already-open local stream, never a URI;
 * fallback and gzip use that same boundary. No remote transport is provided.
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
     * Index children are checked with the same policy on a cache miss.
     *
     * @param string $pathOrUrl Absolute local source path; URLs and wrappers are denied.
     * @return int Count across authorized children, or zero for a denied/missing source.
     */
    public static function count(string $pathOrUrl): int
    {
        $policy = self::policy();
        $path = $policy->resolve($pathOrUrl);
        if ($path === null) {
            return 0;
        }
        $key = 'pagesInSitemap.local.v1.' . hash('sha256', static::class . "\0" . $path . "\0" . $policy->fingerprint());
        if (isset(self::$runtime[$key])) {
            return self::$runtime[$key];
        }
        $value = Cache::rememberForever($key, static function () use ($path, $policy): int {
            $visited = [];
            $count = 0;
            foreach (static::walk($path, $policy, $visited) as $loc) {
                $count++;
            }
            return $count;
        });
        return self::$runtime[$key] = (int)$value;
    }

    /**
     * Yield page loc values from authorized local sitemaps, recursively for indexes.
     *
     * Page URLs are returned as data and never fetched. A relative index loc resolves
     * against its index directory. Stream handles close when a generator is released.
     *
     * @param string $pathOrUrl Absolute local source path, optionally gzip-compressed.
     * @return \Generator<string> Nonempty decoded page URLs from authorized sources.
     */
    public static function eachUrl(string $pathOrUrl): \Generator
    {
        $visited = [];
        foreach (static::walk($pathOrUrl, self::policy(), $visited) as $loc) {
            if ($loc !== '') {
                yield $loc;
            }
        }
    }

    /**
     * Detect an authorized local document's root without traversing its children.
     *
     * @param string $pathOrUrl Absolute local file path; no remote or wrapper syntax.
     * @return 'urlset'|'sitemapindex'|'unknown' Unknown for denied, DTD or unrecognized sources.
     */
    public static function detectType(string $pathOrUrl): string
    {
        $path = self::policy()->resolve($pathOrUrl);
        if ($path !== null) {
            foreach (static::entries($path) as $entry) {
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
     *
     * @param string $source Root or decoded index loc.
     * @param LocalSitemapPolicy $policy Shared trusted-directory policy.
     * @param array<string, true> $visited Canonical sources already visited.
     * @param string|null $parent Canonical index file for relative child resolution.
     * @return \Generator<string> Page loc per url entry, including empty locs for count().
     * @since 1.4.0
     */
    private static function walk(string $source, LocalSitemapPolicy $policy, array &$visited, ?string $parent = null): \Generator
    {
        $path = $policy->resolve($source, $parent);
        if ($path === null || isset($visited[$path])) {
            return;
        }
        $visited[$path] = true;
        foreach (static::entries($path) as $entry) {
            if ($entry['type'] === 'url') {
                yield $entry['value'];
            } elseif ($entry['type'] === 'sitemap' && $entry['value'] !== '') {
                yield from static::walk($entry['value'], $policy, $visited, $path);
            }
        }
    }

    /**
     * Parse an authorized open stream without allowing libxml to resolve source URIs.
     *
     * External DTD loading, validation and entity substitution remain disabled. DTD
     * documents are rejected. The same approved handle feeds the regex fallback;
     * both branches close it in finally even if iteration is interrupted.
     *
     * @param string $path Canonical local file already admitted by the policy.
     * @return \Generator<array{type: string, value: string}> Root, url and child-sitemap entries.
     * @since 1.4.0
     */
    protected static function entries(string $path): \Generator
    {
        $stream = static::openLocal($path);
        if ($stream === false) {
            return;
        }
        $reader = null;
        try {
            if (static::useXmlReader()) {
                $flags = LIBXML_NONET | LIBXML_COMPACT;
                if (defined('LIBXML_NO_XXE')) {
                    $flags |= constant('LIBXML_NO_XXE');
                }
                $reader = \XMLReader::fromStream($stream, null, $flags);
                foreach ([\XMLReader::LOADDTD, \XMLReader::DEFAULTATTRS, \XMLReader::VALIDATE, \XMLReader::SUBST_ENTITIES] as $property) {
                    $reader->setParserProperty($property, false);
                }
                $root = '';
                while ($reader->read()) {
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
                yield ['type' => 'root', 'value' => $root];
                while ($reader->read()) {
                    if ($reader->nodeType !== \XMLReader::ELEMENT || $reader->depth !== 1) {
                        continue;
                    }
                    if (($root === 'urlset' && $reader->localName === 'url')
                        || ($root === 'sitemapindex' && $reader->localName === 'sitemap')) {
                        $depth = $reader->depth;
                        $loc = '';
                        if (!$reader->isEmptyElement) {
                            while ($reader->read()) {
                                if ($reader->nodeType === \XMLReader::END_ELEMENT && $reader->depth === $depth) {
                                    break;
                                }
                                if ($reader->nodeType === \XMLReader::ELEMENT && $reader->depth === $depth + 1 && $reader->localName === 'loc') {
                                    $loc = trim($reader->readString());
                                }
                            }
                        }
                        yield ['type' => $root === 'urlset' ? 'url' : 'sitemap', 'value' => $loc];
                    }
                }
                return;
            }
            $xml = stream_get_contents($stream);
            if ($xml === false || preg_match('~<!DOCTYPE|<!ENTITY~i', $xml)) {
                return;
            }
            if (str_starts_with($xml, "\xEF\xBB\xBF")) {
                $xml = substr($xml, 3);
            }
            $xml = preg_replace('~<!--.*?-->|<\?.*?\?>~s', '', $xml);
            if (!preg_match('~\A\s*<(urlset|sitemapindex)\b~', $xml, $root)) {
                return;
            }
            yield ['type' => 'root', 'value' => $root[1]];
            $tag = $root[1] === 'urlset' ? 'url' : 'sitemap';
            if (preg_match_all('~<' . $tag . '\b(?:[^>]*/\s*>|[^>]*>(.*?)</' . $tag . '\s*>)~is', $xml, $entries, PREG_SET_ORDER)) {
                foreach ($entries as $entry) {
                    $loc = '';
                    if (preg_match('~<loc\b[^>]*>(.*?)</loc\s*>~is', $entry[1] ?? '', $match)) {
                        $loc = self::decodeLoc($match[1]);
                    }
                    yield ['type' => $tag, 'value' => $loc];
                }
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
     * Open a canonical local file; gzip decompresses this handle without another URI open.
     *
     * No caller-provided wrapper is used. The path is admitted immediately before
     * reaching this I/O boundary; filesystem ownership must prevent replacement races.
     *
     * @param string $path Canonical authorized local file.
     * @return resource|false Read-only stream, or false if unavailable.
     * @since 1.4.0
     */
    protected static function openLocal(string $path)
    {
        $stream = fopen($path, 'rb');
        if ($stream !== false && str_ends_with(strtolower($path), '.gz')) {
            if (!extension_loaded('zlib') || stream_filter_append($stream, 'zlib.inflate', STREAM_FILTER_READ, ['window' => 31]) === false) {
                fclose($stream);
                return false;
            }
        }
        return $stream;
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
