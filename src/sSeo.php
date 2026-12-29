<?php namespace Seiger\sSeo;

use EvolutionCMS\Facades\UrlProcessor;
use EvolutionCMS\Models\SiteContent;
use Seiger\sArticles\Models\sArticle;
use Seiger\sCommerce\Facades\sCommerce;
use Seiger\sCommerce\Models\sProduct;
use Seiger\sLang\Facades\sLang;
use Seiger\sMultisite\Models\sMultisite;
use Seiger\sSeo\Controllers\sSeoController;
use Seiger\sSeo\Models\sSeoModel;
use Seiger\sSeo\Support\AnalyticsIdParser;
use Seiger\sSeo\Support\CanonicalUrl;
use Seiger\sSeo\Support\FastTagParser;
use Seiger\sSeo\Support\FieldExtensions;
use Seiger\sSeo\Support\TrustedOrigin;
use Seiger\sSeo\Support\MetaBuilder;
use InvalidArgumentException;
use Seiger\sSeo\Support\ResourceSeoPayload;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use View;

/**
 * Class sSeo - Seiger collection of SEO Tools for Evolution CMS.
 *
 * This class provides methods for handling SEO-related tasks such as checking robots meta tag,
 * generating sitemap, and getting route URLs.
 */
class sSeo
{
    private $document;

    /**
     * Resolve canonical metadata without trusting request-derived site_url or mutating it.
     *
     * Explicit SEO/document/TV canonicals may use any valid HTTP(S) origin. Other
     * links and pagination use a registered site origin. Unknown frontend hosts
     * or missing registrations omit automatic/relative canonicals. Path/query case
     * remains data; HTML escaping belongs to MetaBuilder after this method.
     *
     * @since 1.3.1 Paginated pages use self-referencing canonical URLs without unrelated query parameters.
     * @return string Absolute canonical, or empty when no trusted valid result exists.
     */
    public function checkCanonical(): string
    {
        $document = $this->getDocument();
        $request = request();
        $pageName = config('seiger.settings.sSeo.paginates_get', 'page');
        if (!is_string($pageName) || $pageName === '' || preg_match('/[\x00-\x20\x7f]/', $pageName)) {
            $pageName = 'page';
        }
        $queryPagination = array_key_exists($pageName, $request->query());
        $pathPagination = in_array($pageName, $request->segments(), true);
        $explicit = null;
        foreach ([$document['canonical_url'] ?? null, evo()->documentObject['canonical'] ?? null,
            evo()->documentObject['tv_canonical'] ?? null] as $index => $candidate) {
            if ($index > 0 && is_array($candidate)) {
                $candidate = ($candidate[1] ?? 'default') === 'default' ? null : $candidate[1];
            }
            if (CanonicalUrl::reference($candidate) !== null) {
                $explicit = $candidate;
                break;
            }
        }
        if (!$queryPagination && !$pathPagination && $explicit !== null) {
            $absolute = CanonicalUrl::resolve($explicit, null, '/', true);
            if ($absolute !== null) {
                return $absolute;
            }
        }
        $backend = evo()->isBackend();
        $generated = $explicit === null || $queryPagination || $pathPagination || $backend
            ? UrlProcessor::makeUrl((int)($document['id'] ?? 0)) : '';
        $origins = TrustedOrigin::configured(evo()->getConfig(...), config('seiger.settings.sSeo.redirect_trusted_origins', []));
        $origin = CanonicalUrl::ownOrigin($request, $origins, (int)config('seiger.settings.sSeo.manage_www', 0), $backend, $generated);
        $base = defined('EVO_BASE_URL') ? EVO_BASE_URL : evo()->getConfig('base_url', '/');
        if ($pathPagination) {
            $value = $request->getPathInfo();
            if (is_string($base) && $base !== '/' && !str_starts_with($value, $base) && $value !== rtrim($base, '/')) {
                $value = rtrim($base, '/') . '/' . ltrim($value, '/');
            }
        } elseif ($queryPagination) {
            $value = $generated;
            $rawPage = $request->query($pageName);
            $page = is_int($rawPage) || is_string($rawPage)
                ? filter_var($rawPage, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) : false;
            if ($page !== false && $page > 1) {
                $value .= (str_contains($value, '?') ? '&' : '?') . http_build_query([$pageName => $page]);
            }
        } elseif ($explicit !== null) {
            return CanonicalUrl::resolve($explicit, $origin, $base, true) ?? '';
        } else {
            $link = evo()->documentObject['link'] ?? null;
            $value = CanonicalUrl::reference($link) !== null ? $link : $generated;
        }
        $canonical = CanonicalUrl::resolve($value, $origin, $base, false);
        return $canonical === null ? '' : CanonicalUrl::language($canonical, $origin, $base, $this->canonicalLanguage());
    }

    /**
     * Select the visible automatic language prefix without altering explicit targets.
     *
     * @return string|null Current visible frontend language, otherwise no prefix.
     * @since 1.4.0
     */
    protected function canonicalLanguage(): ?string
    {
        $language = evo()->getConfig('lang', 'base');
        if (!evo()->getConfig('check_sLang', false) || !is_string($language) || $language === 'base'
            || !preg_match('/\A[a-z0-9]+(?:[-_][a-z0-9]+)*\z/i', $language)) {
            return null;
        }
        return $language !== sLang::langDefault() || evo()->getConfig('s_lang_default_show', 0) == 1 ? $language : null;
    }

    /**
     * Check and generate the Meta Title value
     *
     * @return string Returns a title value
     */
    public function checkMetaTitle(): string
    {
        $document = $this->getDocument();

        if (isset($document['meta_title']) && !empty($document['meta_title'])) {
            $title = $document['meta_title'];
        } else {
            $title = $this->parseSource(evo()->getConfig("sseo_meta_title_{$document['resource_type']}_{$document['lang']}", '[*pagetitle*] - [(site_name)]'));
        }

        return trim($title);
    }

    /**
     * Check and generate the Meta Description value
     *
     * @return string Returns a title value
     */
    public function checkMetaDescription(): string
    {
        $document = $this->getDocument();

        if (isset($document['meta_description']) && !empty($document['meta_description'])) {
            $description = $document['meta_description'];
        } else {
            $description = $this->parseSource(evo()->getConfig("sseo_meta_description_{$document['resource_type']}_{$document['lang']}", '[*pagetitle*] - [(site_name)]'));
        }

        return trim($description);
    }

    /**
     * Check and retrieve meta keywords for the current document.
     *
     * This method checks if the `meta_keywords` field is set and not empty for the current document.
     * If available, it returns the value of `meta_keywords`. If the field is empty or not set,
     * it retrieves the default meta keywords from the system configuration based on the document's type.
     * The default value is parsed from a template using the `[pagetitle]` and `[longtitle]` placeholders.
     *
     * @return string The meta keywords for the document, either custom or default, trimmed of whitespace.
     */
    public function checkMetaKeywords(): string
    {
        $document = $this->getDocument();

        if (isset($document['meta_keywords']) && !empty($document['meta_keywords'])) {
            $description = $document['meta_keywords'];
        } else {
            $description = $this->parseSource(evo()->getConfig("sseo_meta_keywords_{$document['resource_type']}_{$document['lang']}", '[*pagetitle*], [*longtitle*]'));;
        }

        $description = trim($description);
        $description = trim($description, ',');
        return trim($description);
    }

    /**
     * Check and generate the Robots settings and return the value to be used
     *
     * Pagination is indexable by default. Explicit document rules and configured
     * noindex query parameters remain authoritative.
     *
     * @return string The robots directive, or an empty string when no directive is required.
     */
    public function checkRobots(): string
    {
        $document = $this->getDocument();
        $robots = ['show' => false, 'value' => 'index,follow'];

        // robots
        if (isset($document['robots']) && !empty($document['robots'])) {
            $robots = ['show' => true, 'value' => strtolower($document['robots'])];
        }

        // seorobots
        if (isset(evo()->documentObject['seorobots'])) {
            if (is_scalar(evo()->documentObject['seorobots']) && evo()->documentObject['seorobots'] != '') {
                $robots = ['show' => true, 'value' => strtolower(evo()->documentObject['seorobots'])];
            } elseif (is_array(evo()->documentObject['seorobots']) && isset(evo()->documentObject['seorobots'][1]) && evo()->documentObject['seorobots'][1] != '') {
                $robots = ['show' => true, 'value' => strtolower(evo()->documentObject['seorobots'][1])];
            }
        }

        // seo_robots
        if (isset(evo()->documentObject['seo_robots'])) {
            if (is_scalar(evo()->documentObject['seo_robots']) && evo()->documentObject['seo_robots'] != '') {
                $robots = ['show' => true, 'value' => strtolower(evo()->documentObject['seo_robots'])];
            } elseif (is_array(evo()->documentObject['seo_robots']) && isset(evo()->documentObject['seo_robots'][1]) && evo()->documentObject['seo_robots'][1] != '') {
                $robots = ['show' => true, 'value' => strtolower(evo()->documentObject['seo_robots'][1])];
            }
        }

        // tv_robots
        if (isset(evo()->documentObject['tv_robots'])) {
            if (is_scalar(evo()->documentObject['tv_robots']) && evo()->documentObject['tv_robots'] != '') {
                $robots = ['show' => true, 'value' => strtolower(evo()->documentObject['tv_robots'])];
            } elseif (is_array(evo()->documentObject['tv_robots']) && isset(evo()->documentObject['tv_robots'][1]) && evo()->documentObject['tv_robots'][1] != '') {
                $robots = ['show' => true, 'value' => strtolower(evo()->documentObject['tv_robots'][1])];
            }
        }

        // $_GET
        $requestGet = request()->except('q');
        if (count($requestGet)) {
            $noindexGet = config('seiger.settings.sSeo.noindex_get', []);
            foreach ($requestGet as $key => $item) {
                if (in_array($key, $noindexGet) || (is_scalar($item) && strpos((string)$item, ',') !== false)) {
                    $robots = ['show' => true, 'value' => 'noindex,nofollow'];
                }
            }
        }

        return $robots['show'] ? $robots['value'] : '';
    }

    /**
     * Event handler for 'OnWebPagePrerender'.
     *
     * - Skips manager area
     * - Skips non-HTML outputs and empty buffers
     * - Injects meta fragment before the last </head>
     *
     * @return void
     */
    public function headInjection(): void
    {
        // Front-end only
        if (!evo()->isFrontend()) {
            return;
        }

        // Current output snapshot
        $out = evo()->documentOutput ?? '';
        if ($out === '') {
            return;
        }

        // Cheap JSON guard
        $trim = ltrim($out);
        if (($trim !== '' && ($trim[0] === '{' || $trim[0] === '['))
            && stripos($trim, '<!doctype') === false
            && stripos($trim, '<html') === false) {
            return;
        }

        // Avoid double injection if somehow called twice
        if (strpos($out, 'Meta Tags') !== false) {
            return;
        }

        // Build once per request
        static $built = false, $headInject = '', $bodyInject = '';
        if (!$built) {
            // Analytics snippets (deduplicated against existing output)
            $headParts = [];
            $ga4Head = $this->buildGa4HeadSnippets($out);
            if ($ga4Head !== '') {
                $headParts[] = $ga4Head;
            }
            $gtmHead = $this->buildGtmHeadSnippets($out);
            if ($gtmHead !== '') {
                $headParts[] = $gtmHead;
            }

            // Meta tags (existing behavior)
            $metaHtml = '';
            if (stripos($out, '<head') !== false && stripos($out, '</head>') !== false) {
                $meta = [];
                $meta['title'] = $this->checkMetaTitle();
                $meta['description'] = $this->checkMetaDescription();
                $meta['keywords'] = $this->checkMetaKeywords();
                $meta['robots'] = $this->checkRobots();
                $meta['canonical'] = $this->checkCanonical();
                if (evo()->getConfig('sseo_pro', false) == true && evo()->getConfig('check_sLang', false)) {
                    $meta['hreflang'] = $this->buildHreflangMap();
                }
                $metaHtml = MetaBuilder::buildHeadHtml($meta, $out);
            }
            if ($metaHtml !== '') {
                $headParts[] = "<!-- Meta Tags -->\n" . $metaHtml;
            }

            $headInject = trim(implode("\n", array_filter($headParts, static fn($v) => trim((string)$v) !== '')));
            $bodyInject = $this->buildGtmBodySnippets($out);
            $built = true;
        }
        if ($headInject === '' && $bodyInject === '') {
            return;
        }

        $newOut = $out;

        // Head injection: only when we have </head> (quiet otherwise)
        if ($headInject !== '' && stripos($newOut, '<head') !== false && stripos($newOut, '</head>') !== false) {
            $pos = strripos($newOut, '</head>');
            if ($pos !== false) {
                $newOut = substr($newOut, 0, $pos) . $headInject . "\n" . substr($newOut, $pos);
            }
        }

        // Body injection: insert GTM noscript right after the first <body ...>
        if ($bodyInject !== '' && preg_match('/<body\\b[^>]*>/i', $newOut, $m, PREG_OFFSET_CAPTURE)) {
            $tag = $m[0][0] ?? '';
            $start = $m[0][1] ?? null;
            if ($tag !== '' && is_int($start)) {
                $pos = $start + strlen($tag);
                $newOut = substr($newOut, 0, $pos) . "\n" . $bodyInject . substr($newOut, $pos);
            }
        }

        if ($newOut !== $out) {
            evo()->documentOutput = $newOut;
        }
    }

    /**
     * Build GTM snippets for insertion before the closing </head> tag.
     *
     * The generated script intentionally matches the current frontend layout
     * implementation and is deduplicated against already rendered HTML.
     *
     * @since 1.0.11
     * @param string $html
     * @return string
     */
    protected function buildGtmHeadSnippets(string $html): string
    {
        $ids = AnalyticsIdParser::parseGtmIds((string)$this->setting('gtm_container_id', ''));
        if (empty($ids)) {
            return '';
        }

        $snippets = [];
        foreach ($ids as $id) {
            $re = '/<script\\b[^>]*>.*?googletagmanager\\.com\\/gtm\\.js\\?id=.*?'
                . preg_quote($id, '/')
                . '.*?<\\/script>/is';
            if (preg_match($re, $html)) {
                continue;
            }
            $snippets[] = "<script>(function(w,d,s,l,i){w[l]=w[l]||[];w[l].push({'gtm.start':new Date().getTime(),event:'gtm.js'});var f=d.getElementsByTagName(s)[0],j=d.createElement(s),dl=l!='dataLayer'?'&l='+l:'';j.async=true;j.src='https://www.googletagmanager.com/gtm.js?id='+i+dl;f.parentNode.insertBefore(j,f);})(window,document,'script','dataLayer','{$id}');</script>";
        }

        return implode("\n", $snippets);
    }

    /**
     * Build GTM snippets for insertion right after the opening <body> tag.
     *
     * The generated script intentionally matches the current frontend layout
     * implementation and is deduplicated against already rendered HTML.
     *
     * @since 1.0.11
     * @param string $html
     * @return string
     */
    protected function buildGtmBodySnippets(string $html): string
    {
        $ids = AnalyticsIdParser::parseGtmIds((string)$this->setting('gtm_container_id', ''));
        if (empty($ids)) {
            return '';
        }

        $snippets = [];
        foreach ($ids as $id) {
            $re = '/<script\\b[^>]*>.*?googletagmanager\\.com\\/gtm\\.js\\?id='
                . preg_quote($id, '/')
                . '.*?<\\/script>/is';
            if (preg_match($re, $html)) {
                continue;
            }
            $snippets[] = "<script>(function(w,d,s,l){w[l]=w[l]||[];w[l].push({'gtm.start':new Date().getTime(),event:'gtm.js'});var f=d.getElementsByTagName(s)[0],j=d.createElement(s),dl=l!='dataLayer'?'&l='+l:'';j.async=true;j.src='https://www.googletagmanager.com/gtm.js?id={$id}'+dl;f.parentNode.insertBefore(j,f);})(window,document,'script','dataLayer');</script>";
        }

        return implode("\n", $snippets);
    }

    protected function buildGa4HeadSnippets(string $html): string
    {
        $ids = AnalyticsIdParser::parseGa4Ids((string)$this->setting('ga4_measurement_id', ''));
        if (empty($ids)) {
            return '';
        }

        $scripts = [];
        $configs = [];
        foreach ($ids as $id) {
            $reSrc = '/<script\\b[^>]*\\bsrc\\s*=\\s*["\']https?:\\/\\/www\\.googletagmanager\\.com\\/gtag\\/js\\?id='
                . preg_quote($id, '/')
                . '(?:[^"\']*)["\'][^>]*>/i';
            if (!preg_match($reSrc, $html)) {
                $scripts[] = '<script async src="https://www.googletagmanager.com/gtag/js?id=' . $id . '"></script>';
            }

            $re = '/gtag\\(\\s*[\'"]config[\'"]\\s*,\\s*[\'"]' . preg_quote($id, '/') . '[\'"]\\s*\\)/i';
            if (!preg_match($re, $html)) {
                $configs[] = "gtag('config', '{$id}');";
            }
        }

        if (empty($scripts) && empty($configs)) {
            return '';
        }

        $out = [];
        if (!empty($scripts)) {
            $out[] = implode("\n", $scripts);
        }
        if (!empty($configs)) {
            $block = [];
            $block[] = 'window.dataLayer = window.dataLayer || [];';
            $block[] = 'function gtag(){dataLayer.push(arguments);}';
            $block[] = "gtag('js', new Date());";
            $block = array_merge($block, $configs);
            $out[] = "<script>\n" . implode("\n", $block) . "\n</script>";
        }

        return implode("\n", $out);
    }

    /**
     * Build hreflang URLs from sLang frontend languages for SEO head injection.
     *
     * @return array<string, string>
     */
    protected function buildHreflangMap(): array
    {
        $alternates = [];
        $langSwitcher = sLang::langSwitcher();
        $defaultLang = strtolower((string)sLang::langDefault());
        $defaultUrl = trim((string)($langSwitcher[$defaultLang]['link'] ?? ''));

        if ($defaultUrl === '') {
            $defaultUrl = evo()->getConfig('s_lang_default_show', 0) == 1
                ? EVO_SITE_URL . $defaultLang . '/'
                : EVO_SITE_URL;
        }

        $alternates['x-default'] = $defaultUrl;

        foreach ($langSwitcher as $lang => $item) {
            $url = trim((string)($item['link'] ?? ''));
            if ($url === '') {
                continue;
            }

            $alternates[strtolower((string)$lang)] = $url;
        }

        return $alternates;
    }

    protected function setting(string $key, mixed $default = null): mixed
    {
        if (!evo()->getConfig('check_sMultisite', false)) {
            return config('seiger.settings.sSeo.' . $key, $default);
        }

        // In multisite mode, analytics IDs are site-specific (no global fallback).
        if (in_array($key, ['gtm_container_id', 'ga4_measurement_id'], true)) {
            $siteKey = (string)evo()->getConfig('site_key', 'default');
            if ($siteKey === '') {
                return $default;
            }
            return config('seiger.settings.sSeo.' . $siteKey . '_' . $key, $default);
        }

        return config('seiger.settings.sSeo.' . $key, $default);
    }

    /**
     * Validate and persist a partial resource SEO submission as one transaction.
     *
     * Public callers remain responsible for resource authorization; manager routes
     * and save events enforce it separately. The full payload, configured languages
     * and registered domain selection are checked before any SEO query or write.
     * Unknown schema columns never become writable. JSON is stored as validated
     * literal text, with model events, casts on read and ordinary timestamps retained.
     * Repeated translation events skip unchanged articles. Clear cached metadata
     * after the transaction so the next preview reflects the committed values.
     *
     * @param mixed $data Identity plus server-recognized language groups.
     * @return void After all groups commit, or immediately for empty field groups.
     * @throws UnprocessableEntityHttpException On malformed input, before any SEO write.
     */
    public function updateSeoFields($data)
    {
        try {
            [$languages, $default] = $this->resourceSeoLanguages();
            $rows = ResourceSeoPayload::validate($data, $languages, $default, $this->resourceSeoDomains(),
                fn (int $id, string $type): string => $this->resourceSeoFallbackDomain($id, $type));
        } catch (InvalidArgumentException $exception) {
            throw new UnprocessableEntityHttpException(trans('sSeo::global.resource_seo_invalid_input'), $exception);
        }
        if ($rows === []) { return; }
        (new sSeoModel())->getConnection()->transaction(function () use ($rows, $default): void {
            $items = sSeoModel::query()->where('resource_id', $rows[0]['resource_id'])
                ->where('resource_type', $rows[0]['resource_type'])->get();
            foreach ($rows as $row) {
                if ($row['lang'] === $default) {
                    $item = $items->whereIn('lang', [$default, 'base'])->sort(function ($a, $b) {
                        $la = $a->lang ?? '';
                        $lb = $b->lang ?? '';
                        return (($la === 'base') ? 1 : 0) <=> (($lb === 'base') ? 1 : 0) ?: strcmp($la, $lb);
                    })->where('domain_key', $row['domain_key'])->first();
                } else {
                    $item = $items->where('lang', $row['lang'])->where('domain_key', $row['domain_key'])->first();
                }
                $item ??= new sSeoModel();
                $json = [];
                foreach ($row as $field => $value) {
                    if (in_array($field, ResourceSeoPayload::JSON, true)) { $json[$field] = $value; }
                    else { $item->{$field} = $value; }
                }
                if ($json !== []) { $item->setRawAttributes(array_replace($item->getAttributes(), $json)); }
                // sArticles passes the full modal state again for each translated content save.
                if ($row['resource_type'] === 'article' && $item->exists && !$item->isDirty()) {
                    continue;
                }
                if (!$item->save()) { throw new \RuntimeException('Resource SEO save was rejected.'); }
            }
        });
        $this->document = null;
    }

    /**
     * Load editor values for an authorized resource without trusting form identities.
     *
     * Document and article parents determine the site when the caller provides no
     * selection. Products follow the current storefront. Keep the selected identity
     * even when the visible data comes from a shared row.
     *
     * @param list<string> $languages Locales requested by the owning editor.
     * @return array<string, array<string, mixed>> Fields keyed by the form language.
     * @since 2.0.0
     */
    public function resourceSeoFields(int $id, string $type, array $languages, ?string $domainKey = null): array
    {
        if ($id <= 0 || !in_array($type, ['document', 'article', 'product'], true) || !$languages) {
            return [];
        }
        [$configured, $default] = $this->resourceSeoLanguages();
        foreach ($languages as $lang) {
            if (!is_string($lang) || ($lang !== 'base' && !in_array($lang, $configured, true))) {
                return [];
            }
        }

        if ($domainKey !== null && $domainKey !== '') {
            if (!in_array($domainKey, $this->resourceSeoDomains(), true)) {
                return [];
            }
        } elseif ($type === 'product') {
            $domainKey = (string)evo()->getConfig('site_key', 'default');
            if (!in_array($domainKey, $this->resourceSeoDomains(), true)) {
                $domainKey = 'default';
            }
        } else {
            $domainKey = $this->resourceSeoFallbackDomain($id, $type);
        }

        $rows = $this->seoRows($id, $type, $languages, $default, $domainKey);
        foreach ($rows as $lang => $row) {
            $rows[$lang] = FieldExtensions::identify($row, $id, $type, $domainKey);
            $rows[$lang]['lang'] = $lang;
        }
        return $rows;
    }

    /**
     * Fetch all requested translations in one query. Prefer the selected site, then
     * the shared site. Only the default locale can inherit a legacy base row.
     *
     * @param list<string> $languages Requested form or frontend language keys.
     * @return array<string, array<string, mixed>> Stored SEO values or an empty row per locale.
     * @since 2.0.0
     */
    private function seoRows(int $id, string $type, array $languages, string $default, string $domain): array
    {
        $locales = [];
        foreach ($languages as $lang) {
            $locales[$lang] = $lang === 'base' || $lang === $default ? array_unique([$default, 'base']) : [$lang];
        }
        $sites = array_unique([$domain, 'default']);
        $wanted = array_unique(array_merge(...array_values($locales)));
        $rows = sSeoModel::query()->where('resource_id', $id)->where('resource_type', $type)
            ->whereIn('domain_key', $sites)->whereIn('lang', $wanted)
            ->get();
        $index = [];
        foreach ($rows as $row) {
            $index[$row->domain_key][$row->lang] = $row;
        }
        $result = [];
        foreach ($locales as $lang => $candidates) {
            $result[$lang] = [];
            foreach ($sites as $site) {
                foreach ($candidates as $candidate) {
                    if (isset($index[$site][$candidate])) {
                        $result[$lang] = $index[$site][$candidate]->makeHidden(['created_at', 'updated_at'])->toArray();
                        break 2;
                    }
                }
            }
        }
        return $result;
    }

    /** Return configured language values without enabling request-supplied locales. @since 1.4.0 */
    protected function resourceSeoLanguages(): array
    {
        return evo()->getConfig('check_sLang', false) ? [sLang::langConfig(), sLang::langDefault()] : [['base'], 'base'];
    }

    /** Enumerate only active registered site keys, retaining the reserved default site. @since 1.4.0 */
    protected function resourceSeoDomains(): array
    {
        if (!evo()->getConfig('check_sMultisite', false)) { return ['default']; }
        return ['default', ...sMultisite::whereActive(1)->get()->pluck('key')->all()];
    }

    /**
     * Resolve a missing domain from the owning document tree, with legacy product default.
     *
     * @param int $id Validated resource ID.
     * @param string $type Validated document/product/article type.
     * @return string Server-derived key still checked against the active registry.
     * @since 1.4.0
     */
    protected function resourceSeoFallbackDomain(int $id, string $type): string
    {
        if ($type === 'document') { return $this->resolveDocumentDomainKey($id, 'default'); }
        if ($type === 'article' && evo()->getConfig('check_sMultisite', false)) {
            $parent = (int)(sArticle::find($id)?->parent ?? 0);
            return $parent > 0 ? $this->resolveDocumentDomainKey($parent, 'default') : 'default';
        }
        return 'default';
    }

    /**
     * Resolve the domain key from the document tree instead of the current request host.
     */
    public function resolveDocumentDomainKey(int $resourceId, string $fallback = 'default'): string
    {
        if (!evo()->getConfig('check_sMultisite', false)) {
            return $fallback !== '' ? $fallback : 'default';
        }

        $domains = sMultisite::whereActive(1)->get();
        if ($domains->isEmpty()) {
            return $fallback !== '' ? $fallback : 'default';
        }

        $resource = SiteContent::find($resourceId);
        if (!$resource) {
            return $fallback !== '' ? $fallback : 'default';
        }

        foreach ($domains as $domain) {
            if ((int)$domain->resource === $resourceId || (int)$domain->site_start === $resourceId) {
                return (string)$domain->key;
            }
        }

        $parent = (int)$resource->parent;
        $seen = [$resourceId => true];
        while ($parent > 0 && !isset($seen[$parent])) {
            $seen[$parent] = true;
            foreach ($domains as $domain) {
                if ((int)$domain->resource === $parent) {
                    return (string)$domain->key;
                }
            }

            $parentResource = SiteContent::find($parent);
            if (!$parentResource) {
                break;
            }
            $parent = (int)$parentResource->parent;
        }

        return 'default';
    }

    /**
     * Generate sitemap.xml file.
     *
     * This method generates a sitemap file by fetching resources from the Evolution CMS (including
     * site content, sCommerce products, and sArticles publications). The method renders an XML structure
     * and saves the contents to the "sitemap.xml" file in the MODX base path.
     *
     * - It considers settings from `seiger.settings.sSeo.generate_sitemap` to decide whether to generate
     *   the sitemap.
     * - It gathers the URLs from site content, sCommerce products, and sArticles publications, including
     *   their metadata like `lastmod`, `changefreq`, and `priority`.
     * - The sitemap file is saved as "sitemap.xml" in the base path of the MODX site.
     *
     * @return void
     */
    public function generateSitemap(int $id = 0)
    {
        if (config('seiger.settings.sSeo.generate_sitemap', 0) == 1) {
            if (evo()->getConfig('check_sMultisite', false)) {
                if ($id > 0) {
                    $parents = evo()->getParentIds($id);
                    $root = (int)array_pop($parents);
                    (new sSeoController())->generateMultisiteSitemap($root);
                }
            } else {
                (new sSeoController())->generateSitemap();
            }
        }
    }

    /**
     * Get url from route name with action id
     *
     * @param string $name Route name
     * @return string
     */
    public function route(string $name): string
    {
        // Generate the base route URL and remove trailing slashes
        $route = route($name);

        // Trim friendly URL suffix
        if (!empty(evo()->getConfig('friendly_url_suffix'))) {
            $route = rtrim($route, evo()->getConfig('friendly_url_suffix'));
        }

        // Generate a unique action ID based on the route name
        $a = array_sum(array_map('ord', str_split(__('sSeo::global.title')))) + 999;
        $a = $a < 999 ? $a + 999 : $a;

        return $route . '?a=' . $a;
    }

    /**
     * Cache metadata only for the current site, language, resource type and ID.
     *
     * Reuse the editor's row selection without loading inactive translations.
     * Keep the CMS document values and JSON casts, excluding SEO timestamps.
     *
     * @return array<string, mixed> Document and SEO values for the current render.
     */
    private function getDocument()
    {
        $lang = evo()->getConfig('lang', 'base');
        $domainKey = (string)evo()->getConfig('site_key', 'default') ?: 'default';
        $id = (int)(evo()->documentObject['id'] ?? 0);
        $type = (string)(evo()->documentObject['type'] ?? 'document');
        if ($this->document === null || ($this->document['lang'] ?? null) !== $lang
            || ($this->document['domain_key'] ?? 'default') !== $domainKey
            || (int)($this->document['id'] ?? 0) !== $id || ($this->document['type'] ?? 'document') !== $type) {
            $default = evo()->getConfig('check_sLang', false) ? sLang::langDefault() : 'base';
            $values = $id > 0 ? $this->seoRows($id, $type, [$lang], $default, $domainKey)[$lang] : [];
            $this->document = array_merge($values, evo()->documentObject);
            $this->document['lang'] = $lang;
            $this->document['domain_key'] = $domainKey;

            if (empty($this->document['resource_type'] ?? '')) {
                $this->document['resource_type'] = evo()->documentObject['type'] ?? 'custom';
            }

            if (evo()->getConfig('check_sCommerce', false)) {
                if (($this->document['type'] ?? '') === 'document') {
                    $catalogRoot = (int)sCommerce::config('basic.catalog_root' . $domainKey, sCommerce::config('basic.catalog_root', 0));
                    if ($catalogRoot > 0) {
                        $catPages = array_merge([$catalogRoot], evo()->getChildIds($catalogRoot));
                        if (in_array($this->document['id'], $catPages)) {
                            $this->document['resource_type'] = 'prodcat';
                        }
                    }
                }

                if (
                    evo()->getConfig('sseo_pro', false) == true && ($this->document['type'] ?? '') === 'product' && !empty($this->document['id'])) {
                    $aliases = $this->setting('product_attribute_aliases', []);
                    if (is_string($aliases)) {
                        $aliases = array_map('trim', explode(',', $aliases));
                    }
                    $aliases = array_values(array_filter(array_map('strval', (array)$aliases), static fn(string $v): bool => trim($v) !== ''));

                    if (!empty($aliases)) {
                        $product = sProduct::query()->find((int)$this->document['id']);
                        if ($product && method_exists($product, 'seoAttributePlaceholders')) {
                            $this->document = array_merge(
                                $this->document,
                                $product->seoAttributePlaceholders($aliases)
                            );
                        }
                    }
                }
            }

            foreach ($this->document as $k => $v) {
                if (str_starts_with($k, $lang . '_')) {
                    unset($this->document[$k]);
                    $this->document[substr($k, strlen($lang) + 1)] = $v;
                }
            }
        }

        return $this->document;
    }

    /**
     * Render a global fallback template with literal document/config substitutions.
     *
     * Only the original source contains active tags. Snippets are disabled unless
     * their exact names appear in the server-side template_snippet_allowlist; PRO
     * or manager permissions do not implicitly grant execution. Approved snippets
     * retain their own parameter/side-effect contract. No returned text is reparsed.
     *
     * @param string $source Stored fallback template selected by resource type/language.
     * @return string Rendered metadata before output-context escaping.
     */
    private function parseSource(string $source): string
    {
        $ctx = array_merge(evo()->allConfig(), $this->document);

        static $resolvers = null;
        $resolvers ??= [
            static fn(string $name, array $ctx): mixed => $ctx[$name] ?? null,
            static fn(string $name, array $ctx): mixed => $ctx[$name] ?? null,
            static fn(string $name, array $ctx): ?string => evo()->getChunk($name) ?? null,
            static fn(string $name, array $params, array $ctx): string => (string)(evo()->runSnippet($name, $params) ?? ''),
            static fn(string $ref, array $ctx): string => (string)(\EvolutionCMS\Facades\UrlProcessor::makeUrl($ref) ?? '#' . $ref),
        ];
        FastTagParser::setResolvers(...$resolvers);

        return FastTagParser::parse($source, $ctx, 1, config('seiger.settings.sSeo.template_snippet_allowlist', []));
    }
}
