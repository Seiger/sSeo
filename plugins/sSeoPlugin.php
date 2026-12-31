<?php
/**
 * Plugin for Seiger SEO Tools to Evolution CMS.
 */

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Seiger\sCommerce\Facades\sCommerce;
use Seiger\sSeo\Facades\sSeo;
use Seiger\sSeo\Models\sRedirect;
use Seiger\sSeo\Models\sSeoModel as sSeoModel;
use Seiger\sSeo\Support\FieldExtensions;
use Seiger\sSeo\Support\FrontendRedirect;
use Seiger\sSeo\Support\RedirectGuard;
use Seiger\sSeo\Support\RedirectTarget;
use Seiger\sSeo\Support\ResourceSeoAccess;
use Seiger\sSeo\Support\ResourceSeoPayload;
use Seiger\sSeo\Support\TrustedOrigin;
use Seiger\sSeo\Support\SitemapParts;
use Seiger\sSeo\Support\SitemapFileWriter;

$sseoResourceDefaults = static fn (): array => [
    'robots' => '',
    'meta_title' => '',
    'meta_description' => '',
    'meta_keywords' => '',
    'canonical_url' => '',
    'exclude_from_sitemap' => false,
    'priority' => '0.5',
    'changefreq' => 'weekly',
];

$sseoResourceDomainKey = static function (mixed $resource, ?string $modelClass = null): string {
    if (!evo()->getConfig('check_sMultisite', false)) {
        return 'default';
    }

    $parent = (int) (is_object($resource) ? ($resource->parent ?? 0) : 0);
    if ($parent <= 0 && is_numeric($resource) && $modelClass && class_exists($modelClass)) {
        $parent = (int) $modelClass::query()->whereKey((int) $resource)->value('parent');
    }

    if ($parent <= 0) {
        return (string) evo()->getConfig('site_key', 'default');
    }

    $multisiteClass = '\Seiger\sMultisite\Models\sMultisite';
    if (!class_exists($multisiteClass)) {
        return (string) evo()->getConfig('site_key', 'default');
    }

    foreach ($multisiteClass::query()->where('active', 1)->get(['key', 'resource']) as $domain) {
        $key = trim((string) ($domain->key ?? ''));
        if ($key === '') {
            continue;
        }

        $siteResources = Cache::get('sMultisite-' . $key . '-resources');
        if (is_array($siteResources) && in_array($parent, array_map('intval', $siteResources), true)) {
            return $key;
        }

        $root = (int) ($domain->resource ?? 0);
        if ($root > 0) {
            $parents = array_map('intval', array_values(evo()->getParentIds($parent, 20)));
            if ($parent === $root || in_array($root, $parents, true)) {
                return $key;
            }
        }
    }

    return 'default';
};

$sseoResourceData = static function (int $resourceId, string $resourceType, string $lang = 'base', ?string $domainKey = null) use ($sseoResourceDefaults): array {
    if ($resourceId <= 0 || trim($resourceType) === '') {
        return $sseoResourceDefaults();
    }

    $domainKey = trim((string) ($domainKey ?: evo()->getConfig('site_key', 'default'))) ?: 'default';
    $rows = sSeoModel::query()
        ->where('resource_id', $resourceId)
        ->where('resource_type', $resourceType)
        ->whereIn('domain_key', array_values(array_unique([$domainKey, 'default'])))
        ->where('lang', $lang)
        ->get();

    $row = $rows->firstWhere('domain_key', $domainKey) ?: $rows->firstWhere('domain_key', 'default');
    if (!$row) {
        return $sseoResourceDefaults();
    }

    return array_replace($sseoResourceDefaults(), [
        'robots' => (string) ($row->robots ?? ''),
        'meta_title' => (string) ($row->meta_title ?? ''),
        'meta_description' => (string) ($row->meta_description ?? ''),
        'meta_keywords' => (string) ($row->meta_keywords ?? ''),
        'canonical_url' => (string) ($row->canonical_url ?? ''),
        'exclude_from_sitemap' => (bool) ($row->exclude_from_sitemap ?? false),
        'priority' => number_format((float) ($row->priority ?? 0.5), 1, '.', ''),
        'changefreq' => (string) ($row->changefreq ?? 'weekly'),
    ]);
};

$sseoResourceParseTemplate = static function (string $source, array $context): string {
    $callback = static function (array $matches) use ($context): string {
        $key = (string) collect([$matches[1] ?? '', $matches[2] ?? '', $matches[3] ?? ''])
            ->first(static fn ($value) => (string) $value !== '', '');
        $value = data_get($context, $key, evo()->getConfig($key, ''));

        return is_scalar($value) ? (string) $value : '';
    };

    return trim((string) preg_replace_callback('/\[\*([^\]]+)\*\]|\[\(([^\]]+)\)\]|\[\+([^\]]+)\+\]/', $callback, $source));
};

$sseoResourcePlaceholders = static function (array $params, string $resourceType, string $lang = 'base', ?string $modelClass = null) use ($sseoResourceParseTemplate): array {
    $data = (array) ($params['data'] ?? []);
    $source = (array) data_get($data, 'translations.' . $lang, $data);
    $resource = $params['resource'] ?? $params['article'] ?? null;
    $resourceId = (int) ($params['resourceId'] ?? $params['articleId'] ?? (is_object($resource) ? ($resource->id ?? 0) : 0));

    if ($resourceId > 0 && $modelClass && class_exists($modelClass)) {
        $model = $modelClass::query()->whereKey($resourceId)->first();
        if ($model) {
            $source = array_replace($model->toArray(), $source);
            $source['link'] = (string) ($model->link ?? '');
        }
    }

    $context = array_merge(evo()->allConfig(), $source, [
        'id' => $resourceId,
        'resource_type' => $resourceType,
        'lang' => $lang,
    ]);

    return [
        'meta_title' => $sseoResourceParseTemplate(
            evo()->getConfig("sseo_meta_title_{$resourceType}_{$lang}", '[*pagetitle*] - [(site_name)]'),
            $context
        ),
        'meta_description' => $sseoResourceParseTemplate(
            evo()->getConfig("sseo_meta_description_{$resourceType}_{$lang}", '[*pagetitle*] - [(site_name)]'),
            $context
        ),
        'meta_keywords' => trim($sseoResourceParseTemplate(
            evo()->getConfig("sseo_meta_keywords_{$resourceType}_{$lang}", '[*pagetitle*], [*longtitle*]'),
            $context
        ), ','),
        'canonical_url' => (string) ($context['link'] ?? ''),
    ];
};

$sseoResourceFields = static function (string $prefix = 'seo.', string $tab = 'seo', string $section = '', array $placeholders = []): array {
    return [
        ['name' => $prefix . 'robots', 'type' => 'select', 'label' => 'sSeo::global.robots', 'help' => 'sSeo::global.robots_help', 'tab' => $tab, 'section' => $section, 'span' => 'full', 'options_provider' => 'articleModalOptions', 'rules' => ['nullable', 'string']],
        ['name' => $prefix . 'meta_title', 'type' => 'text', 'label' => 'sSeo::global.meta_title', 'help' => 'sSeo::global.meta_title_help', 'tab' => $tab, 'section' => $section, 'span' => 'full', 'placeholder' => (string) ($placeholders['meta_title'] ?? ''), 'rules' => ['nullable', 'string', 'max:255']],
        ['name' => $prefix . 'meta_description', 'type' => 'textarea', 'label' => 'sSeo::global.meta_description', 'help' => 'sSeo::global.meta_description_help', 'tab' => $tab, 'section' => $section, 'span' => 'full', 'rows' => 3, 'placeholder' => (string) ($placeholders['meta_description'] ?? ''), 'rules' => ['nullable', 'string']],
        ['name' => $prefix . 'meta_keywords', 'type' => 'text', 'label' => 'sSeo::global.meta_keywords', 'help' => 'sSeo::global.meta_keywords_help', 'tab' => $tab, 'section' => $section, 'span' => 'full', 'placeholder' => (string) ($placeholders['meta_keywords'] ?? ''), 'rules' => ['nullable', 'string']],
        ['name' => $prefix . 'canonical_url', 'type' => 'text', 'label' => 'sSeo::global.canonical', 'help' => 'sSeo::global.canonical_help', 'tab' => $tab, 'section' => $section, 'span' => 'full', 'placeholder' => (string) ($placeholders['canonical_url'] ?? ''), 'rules' => ['nullable', 'string', 'max:255']],
        ['name' => $prefix . 'exclude_from_sitemap', 'type' => 'checkbox', 'label' => 'sSeo::global.exclude_from_sitemap', 'help' => 'sSeo::global.exclude_from_sitemap_help', 'tab' => $tab, 'section' => $section, 'rules' => ['boolean']],
        ['name' => $prefix . 'priority', 'type' => 'select', 'label' => 'sSeo::global.priority', 'help' => 'sSeo::global.priority_help', 'tab' => $tab, 'section' => $section, 'options_provider' => 'articleModalOptions', 'rules' => ['nullable', 'string']],
        ['name' => $prefix . 'changefreq', 'type' => 'select', 'label' => 'sSeo::global.change_frequency', 'help' => 'sSeo::global.change_frequency_help', 'tab' => $tab, 'section' => $section, 'options_provider' => 'articleModalOptions', 'rules' => ['nullable', 'string']],
    ];
};

/**
 * Canonicalize safe frontend navigations only within a registered trusted origin.
 *
 * Proxy trust belongs to HttpFoundation; missing/unknown origins skip this redirect.
 * Preserve custom routes and only correct document case for a verified public alias.
 * The CMS owns session persistence, target guards and classic/worker termination.
 */
Event::listen('evolution.OnLoadSettings', function($params) {
    if (!IN_MANAGER_MODE) {
        if (
            (defined('EVO_API_MODE') && EVO_API_MODE)
            || (defined('MODX_API_MODE') && MODX_API_MODE)
        ) {
            return;
        }

        // Skip SEO redirects for non-GET/HEAD requests (a 301 drops the request body)
        // and for API endpoints (we don't want 301/302 canonicalization for APIs).
        // - `SAPI_BASE_PATH` controls sApi base prefix (e.g. "rest")
        // - also exclude the conventional "/api/*" prefix used by other integrations
        // - `redirect_skip_prefixes` setting adds more prefixes (e.g. "mcp" for eMCP)
        $skipPrefixes = array_merge(
            [(string)env('SAPI_BASE_PATH', 'api'), 'api'],
            (array)config('seiger.settings.sSeo.redirect_skip_prefixes', [])
        );
        $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
        if (RedirectGuard::shouldSkip(
            $method,
            (string)($_SERVER['REQUEST_URI'] ?? ''),
            (string)EVO_BASE_URL,
            $skipPrefixes
        )) {
            return;
        }

        $origin = TrustedOrigin::resolve(
            $_SERVER,
            TrustedOrigin::configured(evo()->getConfig(...), config('seiger.settings.sSeo.redirect_trusted_origins', [])),
            (int)config('seiger.settings.sSeo.manage_www', 0)
        );
        if ($origin === null) {
            return;
        }
        $redirect = $origin['redirect'];
        $url = $origin['origin'];

        $requestUri = $_SERVER['REQUEST_URI'];

        $origins = [[$origin['request_scheme'], $origin['request_authority']]];
        if ($redirect) {
            $origins[] = [$origin['scheme'], $origin['authority']];
        }
        $preservePrefixes = (array)config('seiger.settings.sSeo.redirect_preserve_prefixes', []);
        $routes = app()->bound('router') ? app('router')->getRoutes() : null;
        $base = (string)EVO_BASE_URL;
        $preserveUri = RedirectGuard::preserveUri($method, $requestUri, $base, $origins, $preservePrefixes, $routes);

        if (!$preserveUri) {
            [$path, $query] = array_pad(explode('?', $requestUri, 2), 2, null);
            $path = RedirectGuard::collapseSlashes($path);
            if (evo()->getConfig('friendly_urls', false)) {
                $suffix = (string)evo()->getConfig('friendly_url_suffix', '');
                $langIndex = '';
                if (evo()->getConfig('check_sLang', false)) {
                    // sLang localizes base_url before this listener. Its URL segment can differ from the locale.
                    $root = rtrim($base, '/') . '/';
                    $localized = rtrim((string)evo()->getConfig('base_url', $root), '/') . '/';
                    $langIndex = $localized !== $root && str_starts_with($localized, $root)
                        ? $localized
                        : $root . evo()->getLocale() . '/';
                }
                if (RedirectGuard::needsSuffix($path, $suffix, $langIndex)) {
                    $path .= $suffix;
                }
                $path = str_replace('index.php', '', $path);

                // The final spelling (including the suffix) can belong to a different route.
                if (config('seiger.settings.sSeo.force_lowercase', false) === true && preg_match('/[A-Z]/', $path)) {
                    $candidate = RedirectGuard::lowercaseDocumentPath(evo(), $path, $base, $suffix);
                    if ($candidate !== null && !RedirectGuard::shouldSkip($method, $candidate, $base, $skipPrefixes)
                        && !RedirectGuard::preserveUri($method, $candidate, $base, $origins, $preservePrefixes, $routes)) {
                        $path = $candidate;
                    }
                }
            }

            $requestUri = $path;
            if ($query !== null) {
                $clean = RedirectGuard::withoutTracking($query);
                if ($clean !== '' || $query === '') {
                    $requestUri .= '?' . $clean;
                }
            }
            $redirect = $redirect || $requestUri !== $_SERVER['REQUEST_URI'];
        }

        $url .= $requestUri;

        // Check redirect
        if ($redirect) {
            FrontendRedirect::send(evo(), $url, 301, (string)EVO_SITE_URL);
            return;
        }
    }
});

/**
 * Handle frontend redirects and generated SEO files during a normal web request.
 *
 * Legacy manager entry points can raise this event before the HTTP request is
 * bound. Leave their error response to the caller instead of resolving request.
 * Stored targets are revalidated without mutating their records. Invalid targets
 * or unsupported statuses continue normal 404/file handling; valid rules use the
 * CMS redirect lifecycle. File output below retains its separate legacy transport.
 */
Event::listen('evolution.OnPageNotFound', function () {
    if (!app()->bound('request')) {
        return;
    }

    if (config('seiger.settings.sSeo.redirects_enabled', 0) == 1) {
        $requestUri = trim(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH), '/');
        $siteKey = evo()->getConfig('check_sMultisite', false) ? evo()->getConfig('site_key', 'default') : 'all';
        $redirect = sRedirect::whereIn('site_key', [$siteKey, 'all'])->where('old_url', $requestUri)->first();

        if ($redirect) {
            $target = RedirectTarget::normalize($redirect->new_url);
            $status = filter_var($redirect->type, FILTER_VALIDATE_INT);
            if ($target !== null && in_array($status, [301, 302, 307], true)) {
                FrontendRedirect::send(evo(), $target, $status, (string)EVO_SITE_URL);
                return;
            }
        }
    }

    if (evo()->getConfig('check_sMultisite', false)) {
        if (request()->is('robots.txt')) {
            $file = null;
            if (file_exists(EVO_STORAGE_PATH . evo()->getConfig('site_key', 'default') . DIRECTORY_SEPARATOR . 'robots.txt')) {
                $file = EVO_STORAGE_PATH . evo()->getConfig('site_key', 'default') . DIRECTORY_SEPARATOR . 'robots.txt';
            } elseif (file_exists(EVO_BASE_PATH . 'robots.txt')) {
                $file = EVO_BASE_PATH . 'robots.txt';
            }

            if ($file) {
                header('Content-Type: text/plain');
                echo file_get_contents($file);
                exit;
            }
        }

        if (request()->is('llms.txt')) {
            $file = null;
            if (file_exists(EVO_STORAGE_PATH . evo()->getConfig('site_key', 'default') . DIRECTORY_SEPARATOR . 'llms.txt')) {
                $file = EVO_STORAGE_PATH . evo()->getConfig('site_key', 'default') . DIRECTORY_SEPARATOR . 'llms.txt';
            } elseif (file_exists(EVO_BASE_PATH . 'llms.txt')) {
                $file = EVO_BASE_PATH . 'llms.txt';
            }

            if ($file) {
                header('Content-Type: text/plain');
                echo file_get_contents($file);
                exit;
            }
        }

        $sitemapName = request()->path();
        if ($sitemapName === 'sitemap.xml' || SitemapParts::isName($sitemapName)) {
            try {
                $file = (new SitemapFileWriter(EVO_BASE_PATH, EVO_STORAGE_PATH))
                    ->publicPath($sitemapName, evo()->getConfig('site_key', 'default'));
            } catch (\InvalidArgumentException|\Seiger\sSeo\Support\DirectoryCreationException $exception) {
                $file = null;
            }
            if ($file !== null) {
                header('Content-Type: text/xml');
                readfile($file);
                exit;
            }
        }
    }
});

/**
 * Render SEO tags
 */
Event::listen('evolution.OnHeadWebDocumentRender', function() {return '';});
Event::listen('evolution.OnWebPagePrerender', function() {
    sSeo::headInjection();
});

/**
 * Render manager SEO fields only after authorizing the selected existing resource.
 */
Event::listen('evolution.OnRenderSeoFields', function($params) {
    if (!(new ResourceSeoAccess(evo()))->allows($params['id'] ?? null, $params['type'] ?? 'document')) {
        return;
    }
    $id = intval($params['id'] ?? 0);
    $type = $params['type'] ?? 'document';
    $lang = $params['lang'] ?? 'base';
    evo()->setConfig('lang', $lang);

    if ($id > 0) {
        $domainKey = (string)($params['domain_key'] ?? evo()->getConfig('site_key', 'default'));
        $domainKey = trim($domainKey) !== '' ? $domainKey : 'default';

        $rows = sSeoModel::where('resource_id', $id)
            ->where('resource_type', $type)
            ->where('lang', $lang)
            ->whereIn('domain_key', array_values(array_unique([$domainKey, 'default'])))
            ->get();

        $fields = ($rows->firstWhere('domain_key', $domainKey) ?: $rows->firstWhere('domain_key', 'default'))?->toArray() ?? [];

        $fields['lang'] = $lang;
        // sSeoFieldsRender gets the domain being edited, also when the values are the default domain's.
        $fields = FieldExtensions::identify($fields, $id, $type, $domainKey);
        return view('sSeo::partials.fieldsBlock', $fields)->render();
    }
});

/**
 * Render the document SEO tab using the same resource-edit policy as direct saves.
 */
Event::listen('evolution.OnDocFormRender', function($params) {
    if (!(new ResourceSeoAccess(evo()))->allows($params['id'] ?? null, 'document')) {
        return;
    }
    if (isset($params['id']) && !empty($params['id']) && !evo()->getConfig('check_sLang', false)) {
        $lang = $params['lang'] ?? 'base';
        $domainKey = sSeo::resolveDocumentDomainKey(
            (int)$params['id'],
            (string)evo()->getConfig('site_key', 'default')
        );
        $fields = sSeoModel::where('resource_id', $params['id'])
            ->where('resource_type', 'document')
            ->where('domain_key', $domainKey)
            ->where('lang', $lang)
            ->first()?->toArray() ?? [];
        $fields['lang'] = $lang;
        $fields = FieldExtensions::identify($fields, (int)$params['id'], 'document', $domainKey);
        return view('sSeo::resourceTab', $fields)->render();
    }
});
Event::listen('evolution.sCommerceManagerAddTabEvent', function($params) {
    if (!evo()->getConfig('check_sLang', false)) {
        $reflector = new \ReflectionClass('sSeo');
        $result['handler'] = str_replace('Facades/sSeo.php', 'Controllers/modulesSeoTabHandler.php', $reflector->getFileName());
        $result['view'] = '';

        if (isset($params['currentTab']) && $params['currentTab'] == 'content') {
            $result['view'] = sCommerce::tabRender('sseoproduct', 'sSeo::moduleTab', $params['dataInput'] ?? [], __('sSeo::global.title'), __('sSeo::global.icon'), ' ');
        }

        return $result;
    }
});

Event::listen('evolution.sArticlesManagerModalTabsEvent', function($params) {
    if (evo()->getConfig('check_sLang', false)) {
        return;
    }

    return [
        'name' => 'seo',
        'label' => 'sSeo::global.title',
        'icon' => 'chart-line',
    ];
});

Event::listen('evolution.sArticlesManagerModalDefaultsEvent', function($params) use ($sseoResourceDefaults) {
    $languages = array_values(array_filter((array) ($params['languages'] ?? [])));
    if ($languages !== []) {
        return [
            'seo' => collect($languages)
                ->mapWithKeys(fn (string $language) => [$language => $sseoResourceDefaults()])
                ->all(),
        ];
    }

    return ['seo' => $sseoResourceDefaults()];
});

Event::listen('evolution.sArticlesManagerModalDataEvent', function($params) use ($sseoResourceData, $sseoResourceDomainKey) {
    $article = $params['article'] ?? null;
    $articleId = (int) ($params['articleId'] ?? (is_object($article) ? ($article->id ?? 0) : 0));
    if (!(new ResourceSeoAccess(evo()))->allows($articleId, 'article')) {
        return ['seo' => []];
    }
    $domainKey = $sseoResourceDomainKey($article ?: $articleId, '\Seiger\sArticles\Models\sArticle');
    $languages = array_values(array_filter((array) ($params['languages'] ?? [])));

    if ($languages !== []) {
        return [
            'seo' => collect($languages)
                ->mapWithKeys(fn (string $language) => [$language => $sseoResourceData($articleId, 'article', $language, $domainKey)])
                ->all(),
        ];
    }

    return ['seo' => $sseoResourceData($articleId, 'article', 'base', $domainKey)];
});

Event::listen('evolution.sArticlesManagerModalFieldsEvent', function($params) use ($sseoResourceFields, $sseoResourcePlaceholders) {
    $article = $params['resource'] ?? $params['article'] ?? null;
    $articleId = $params['resourceId'] ?? $params['articleId'] ?? (is_object($article) ? ($article->id ?? 0) : 0);
    if ($articleId && !(new ResourceSeoAccess(evo()))->allows($articleId, 'article')) {
        return [];
    }
    if (($params['multilingual'] ?? false) === true) {
        $language = (string) ($params['language'] ?? 'base');

        return $sseoResourceFields(
            (string) ($params['prefix'] ?? 'seo.' . $language . '.'),
            (string) ($params['tab'] ?? ''),
            (string) ($params['section'] ?? 'relations'),
            $sseoResourcePlaceholders($params, 'article', $language, '\Seiger\sArticles\Models\sArticle')
        );
    }

    if (evo()->getConfig('check_sLang', false)) {
        return;
    }

    return $sseoResourceFields('seo.', 'seo', '', $sseoResourcePlaceholders($params, 'article', 'base', '\Seiger\sArticles\Models\sArticle'));
});

Event::listen('evolution.sArticlesManagerModalOptionsEvent', function($params) {
    $name = (string) data_get($params, 'field.name', '');

    if (Str::endsWith($name, '.robots') || $name === 'seo.robots') {
        return [
            ['value' => '', 'label' => '-'],
            ['value' => 'index,follow', 'label' => 'index,follow'],
            ['value' => 'index,nofollow', 'label' => 'index,nofollow'],
            ['value' => 'noindex,follow', 'label' => 'noindex,follow'],
            ['value' => 'noindex,nofollow', 'label' => 'noindex,nofollow'],
        ];
    }

    if (Str::endsWith($name, '.priority') || $name === 'seo.priority') {
        return collect(range(10, 1))
            ->map(fn (int $value) => ['value' => number_format($value / 10, 1, '.', ''), 'label' => number_format($value / 10, 1, '.', '')])
            ->all();
    }

    if (Str::endsWith($name, '.changefreq') || $name === 'seo.changefreq') {
        return collect(['always', 'hourly', 'daily', 'weekly', 'monthly', 'yearly', 'never'])
            ->map(fn (string $value) => ['value' => $value, 'label' => $value])
            ->all();
    }
});

/**
 * Save submitted SEO only for an authorized server event target.
 *
 * Request identities never replace document/product event identities. Creation
 * permission is selected from the CMS event mode; standalone POST cannot set it.
 * Sitemap generation retains the existing document save lifecycle.
 */
Event::listen('evolution.OnDocFormSave', function($params) {
    $input = request()->input('sseo', []);
    if (is_array($input) && $input !== [] && (new ResourceSeoAccess(evo()))->allows(
        $params['id'] ?? null, 'document', ($params['mode'] ?? '') === 'new'
    )) {
        $data = array_replace($input, ['resource_id' => (int)$params['id'], 'resource_type' => 'document']);
        sSeo::updateSeoFields($data);
    }
    sSeo::generateSitemap(intval($params['id'] ?? 0));
});
Event::listen('evolution.sCommerceAfterProductContentSave', function($params) {
    $input = request()->input('sseo', []);
    if (is_array($input) && $input !== [] && (new ResourceSeoAccess(evo()))->allows($params['product']->id ?? null, 'product')) {
        $data = array_replace($input, ['resource_id' => (int)$params['product']->id, 'resource_type' => 'product']);
        sSeo::updateSeoFields($data);
    }
});

/**
 * Preserve the article event identity while validating all submitted locale groups.
 *
 * Flat legacy data.seo is wrapped in the server content locale. Nested modal data
 * reaches the shared validator intact; absent fields/domains are not cleared or
 * deleted. Explicit registered-site choices have the same policy as manager saves.
 */
Event::listen('evolution.sArticlesAfterContentSave', function($params) {
    $article = $params['article'] ?? null;
    $content = $params['content'] ?? null;
    $articleId = is_object($article) ? ($article->id ?? 0) : (int)$article;
    if ((new ResourceSeoAccess(evo()))->allows($articleId, 'article')) {
        $seo = data_get($params, 'data.seo', request()->input('sseo', []));
        if (!is_array($seo)) {
            throw new \Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException(trans('sSeo::global.resource_seo_invalid_input'));
        }
        if ($seo !== []) {
            $flat = [...array_keys(ResourceSeoPayload::TEXT), ...ResourceSeoPayload::JSON,
                'robots', 'exclude_from_sitemap', 'priority', 'changefreq', 'last_modified',
                'domain_key', 'resource_id', 'resource_type', 'lang'];
            $data = array_diff(array_keys($seo), $flat) === [] ? [($content?->lang ?? 'base') => $seo] : $seo;
            $data = array_replace($data, ['resource_id' => (int)$articleId, 'resource_type' => 'article']);
            sSeo::updateSeoFields($data);
        }
        $sitemapResourceId = (int) ($article->parent ?? evo()->getConfig('site_start', 1));
        sSeo::generateSitemap($sitemapResourceId > 0 ? $sitemapResourceId : (int) evo()->getConfig('site_start', 1));
    }
});

/**
 * Add Menu item
 */
Event::listen('evolution.OnManagerMenuPrerender', function($params) {
    $iconHtml = '<i class="'.__('sSeo::global.icon').'"></i>';
    if (function_exists('svg')) {
        // The 3.6 manager ships no Font Awesome: the same glyph from the Tabler set, in the menu colour.
        $iconHtml = svg('tabler-chart-line', '', [
            'aria-hidden' => 'true',
            'focusable' => 'false',
            'style' => 'flex:0 0 auto;display:inline-block;',
        ])->toHtml();
    }

    $menu['sseo'] = [
        'sseo',
        'tools',
        $iconHtml.__('sSeo::global.title'),
        sSeo::route('sSeo.dashboard'),
        __('sSeo::global.title'),
        "",
        "",
        "main",
        0,
        7,
    ];

    return serialize(array_merge($params['menu'], $menu));
});
