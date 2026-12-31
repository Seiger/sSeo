<?php
/**
 * Plugin for Seiger SEO Tools to Evolution CMS.
 */

use Illuminate\Support\Facades\Event;
use Seiger\sSeo\Support\FrontendRedirect;
use Seiger\sSeo\Support\ManagerAccess;
use Seiger\sSeo\Support\RedirectGuard;
use Seiger\sSeo\Support\RedirectTarget;
use Seiger\sSeo\Support\TrustedOrigin;
use Seiger\sSeo\Support\ResourceSeoAccess;
use Seiger\sSeo\Support\ResourceSeoPayload;
use Seiger\sCommerce\Facades\sCommerce;
use Seiger\sSeo\Facades\sSeo;
use Seiger\sSeo\Models\sRedirect;
use Seiger\sSeo\Support\ArticleSeoModal;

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

        [$path, $query] = array_pad(explode('?', $requestUri, 2), 2, null);
        $path = RedirectGuard::collapseSlashes($path);
        $friendly = evo()->getConfig('friendly_urls', false);
        $root = rtrim($base, '/') . '/';
        $controller = $root . 'index.php';

        // Only strip the installation's front controller. Check the resulting route before changing its URI.
        if (!$preserveUri && $friendly && ($path === $controller || str_starts_with($path, $controller . '/'))) {
            $path = $root . ltrim(substr($path, strlen($controller)), '/');
            if (RedirectGuard::shouldSkip($method, $path, $base, $skipPrefixes)) {
                return;
            }
            $preserveUri = RedirectGuard::preserveUri($method, $path, $base, $origins, $preservePrefixes, $routes);
        }

        if (!$preserveUri) {
            if ($friendly) {
                $suffix = (string)evo()->getConfig('friendly_url_suffix', '');
                $langIndex = '';
                if (evo()->getConfig('check_sLang', false)) {
                    // sLang localizes base_url before this listener. Its URL segment can differ from the locale.
                    $localized = rtrim((string)evo()->getConfig('base_url', $root), '/') . '/';
                    $langIndex = $localized !== $root && str_starts_with($localized, $root)
                        ? $localized
                        : $root . evo()->getLocale() . '/';
                }
                if ($path !== $root && $path !== rtrim($root, '/') && RedirectGuard::needsSuffix($path, $suffix, $langIndex)) {
                    $path .= $suffix;
                }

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

        if (request()->is('sitemap.xml')) {
            $file = null;
            if (file_exists(EVO_STORAGE_PATH . evo()->getConfig('site_key', 'default') . DIRECTORY_SEPARATOR . 'sitemap.xml')) {
                $file = EVO_STORAGE_PATH . evo()->getConfig('site_key', 'default') . DIRECTORY_SEPARATOR . 'sitemap.xml';
            } elseif (file_exists(EVO_BASE_PATH . 'sitemap.xml')) {
                $file = EVO_BASE_PATH . 'sitemap.xml';
            }

            if ($file) {
                header('Content-Type: text/xml');
                echo file_get_contents($file);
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
 * Render a single authorized translation in the owning document or product form.
 * Restore the CMS language and site after Blade evaluates the SEO placeholders.
 */
$renderResourceSeo = static function (array $params, bool $documentTab = false) {
    $type = $params['type'] ?? 'document';
    if (!(new ResourceSeoAccess(evo()))->allows($params['id'] ?? null, $type)) {
        return;
    }

    $lang = $params['lang'] ?? 'base';
    $site = $params['domain_key'] ?? null;
    if (!is_string($lang) || ($site !== null && !is_string($site))) {
        return;
    }
    $fields = sSeo::resourceSeoFields((int)$params['id'], $type, [$lang], $site)[$lang] ?? null;
    if ($fields === null) {
        return;
    }

    $previousLang = evo()->getConfig('lang', 'base');
    $previousSite = evo()->getConfig('site_key', 'default');
    try {
        evo()->setConfig('lang', $lang);
        evo()->setConfig('site_key', $fields['domain_key']);
        return $documentTab
            ? view('sSeo::resourceTab', $fields)->render()
            : view('sSeo::partials.fieldsBlock', $fields)->render();
    } finally {
        evo()->setConfig('lang', $previousLang);
        evo()->setConfig('site_key', $previousSite);
    }
};

Event::listen('evolution.OnRenderSeoFields', $renderResourceSeo);

/** sLang owns its language tabs. Other documents use one SEO tab. */
Event::listen('evolution.OnDocFormRender', static function ($params) use ($renderResourceSeo) {
    if (!evo()->getConfig('check_sLang', false)) {
        return $renderResourceSeo(['id' => $params['id'] ?? null, 'type' => 'document'], true);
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

/** Supply the native sArticles modal schema and state without loading the optional package at boot. */
Event::listen('evolution.sArticlesManagerModalTabsEvent', function ($params) {
    if ($params['multilingual'] ?? evo()->getConfig('check_sLang', false)) {
        return;
    }
    if (!empty($params['articleId']) && !(new ResourceSeoAccess(evo()))->allows($params['articleId'], 'article')) {
        return;
    }
    return ['name' => 'seo', 'label' => 'sSeo::global.title', 'icon' => 'chart-line'];
});

Event::listen('evolution.sArticlesManagerModalDefaultsEvent', function ($params) {
    return ArticleSeoModal::data($params['languages'] ?? []);
});

Event::listen('evolution.sArticlesManagerModalDataEvent', function ($params) {
    $id = $params['articleId'] ?? $params['article']->id ?? null;
    if (!(new ResourceSeoAccess(evo()))->allows($id, 'article')) {
        return ['seo' => []];
    }
    $languages = $params['languages'] ?? [];
    $rows = sSeo::resourceSeoFields((int)$id, 'article', $languages ?: ['base']);
    return $rows ? ArticleSeoModal::data($languages, $rows) : ['seo' => []];
});

Event::listen('evolution.sArticlesManagerModalFieldsEvent', function ($params) {
    $id = $params['resourceId'] ?? $params['articleId'] ?? $params['resource']->id ?? $params['article']->id ?? 0;
    if ($id && !(new ResourceSeoAccess(evo()))->allows($id, 'article')) {
        return [];
    }
    if (!($params['multilingual'] ?? false) && evo()->getConfig('check_sLang', false)) {
        return;
    }
    return ArticleSeoModal::fields(evo(), $params, (int)$id);
});

Event::listen('evolution.sArticlesManagerModalOptionsEvent', function ($params) {
    return ArticleSeoModal::options((string)($params['field']['name'] ?? ''));
});

/**
 * Save SEO fields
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
            $lang = evo()->getConfig('check_sLang', false) ? ($content?->lang ?? 'base') : 'base';
            $data = array_diff(array_keys($seo), $flat) === [] ? [$lang => $seo] : $seo;
            $data = array_replace($data, ['resource_id' => (int)$articleId, 'resource_type' => 'article']);
            sSeo::updateSeoFields($data);
        }
    }
});

/**
 * Add Menu item
 */
Event::listen('evolution.OnManagerMenuPrerender', function($params) {
    if (!ManagerAccess::allows('dashboard')) {
        return serialize($params['menu']);
    }
    $title = __('sSeo::global.module_title') !== 'sSeo::global.module_title' ? __('sSeo::global.module_title') : __('sSeo::global.title');
    $icon = __('sSeo::global.module_icon') !== 'sSeo::global.module_icon' ? __('sSeo::global.module_icon') : __('sSeo::global.icon');
    $iconHtml = '<i class="'.$icon.'"></i>';

    if (function_exists('svg') && str_starts_with($icon, 'tabler-')) {
        try {
            $renderedIcon = svg($icon);
            $iconSvg = method_exists($renderedIcon, 'toHtml') ? $renderedIcon->toHtml() : (string) $renderedIcon;
            $iconHtml = '<span class="menu-module-icon" aria-hidden="true">'.$iconSvg.'</span>';
        } catch (\Throwable) {
            $iconHtml = '<i class="'.$icon.'"></i>';
        }
    }

    $menu['sseo'] = [
        'sseo',
        'tools',
        $iconHtml . $title,
        sSeo::route('sSeo.module'),
        $title,
        "",
        "",
        "main",
        0,
        7,
    ];

    return serialize(array_merge($params['menu'], $menu));
});
