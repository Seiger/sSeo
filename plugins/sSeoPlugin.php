<?php
/**
 * Plugin for Seiger SEO Tools to Evolution CMS.
 */

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Seiger\sSeo\Support\ManagerAccess;
use Seiger\sSeo\Support\RedirectTarget;
use Seiger\sSeo\Support\ResourceSeoAccess;
use Seiger\sSeo\Support\ResourceSeoPayload;
use Seiger\sCommerce\Facades\sCommerce;
use Seiger\sSeo\Facades\sSeo;
use Seiger\sSeo\Models\sRedirect;
use Seiger\sSeo\Models\sSeoModel;

/**
 * Correct url formatting
 */
Event::listen('evolution.OnLoadSettings', function($params) {
    if (!IN_MANAGER_MODE) {
        if (
            (defined('EVO_API_MODE') && EVO_API_MODE)
            || (defined('MODX_API_MODE') && MODX_API_MODE)
        ) {
            return;
        }

        // Skip SEO redirects for API endpoints (we don't want 301/302 canonicalization for APIs).
        // - `SAPI_BASE_PATH` controls sApi base prefix (e.g. "rest")
        // - also exclude the conventional "/api/*" prefix used by other integrations
        $apiBasePath = trim((string)env('SAPI_BASE_PATH', 'api'), '/');
        $skipPrefixes = array_values(array_unique(array_filter([$apiBasePath, 'api'])));
        if ($skipPrefixes !== []) {
            $requestPath = (string)parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
            if ($requestPath !== '' && EVO_BASE_URL !== '' && EVO_BASE_URL !== '/' && str_starts_with($requestPath, EVO_BASE_URL)) {
                $requestPath = trim($requestPath, EVO_BASE_URL);
            }
            $requestPath = trim($requestPath, '/');

            foreach ($skipPrefixes as $prefix) {
                if ($requestPath === $prefix || str_starts_with($requestPath, $prefix . '/')) {
                    return;
                }
            }
        }

        $redirect = false;
        // Check protocol
        $requestProtocol = $_SERVER['HTTP_X_FORWARDED_PROTO'] ?? $_SERVER['REQUEST_SCHEME'] ?? '';
        $requestProtocol = trim(explode(',', (string)$requestProtocol)[0] ?? '');
        if ($requestProtocol === '') {
            $requestProtocol = (
                (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ||
                (string)($_SERVER['SERVER_PORT'] ?? '') === '443'
            ) ? 'https' : 'http';
        }

        $url = $requestProtocol;
        if ($url != evo()->getConfig('server_protocol')) {
            $redirect = true;
            $url = evo()->getConfig('server_protocol', 'http');
        }
        $url .= '://';

        // Check www
        $domen = $_SERVER['HTTP_HOST'];
        if (config('seiger.settings.sSeo.manage_www', 0) > 0) {
            if (str_starts_with($domen, 'www.')) {
                if (config('seiger.settings.sSeo.manage_www', 0) == 1) {
                    $domen = ltrim($domen, 'www.');
                    $redirect = true;
                }
            } else {
                if (config('seiger.settings.sSeo.manage_www', 0) == 2) {
                    $domen = 'www.' . $domen;
                    $redirect = true;
                }
            }
        }

        // Check domen
        $url .= $domen;

        // Check request slashes count
        $requestUri = $_SERVER['REQUEST_URI'];
        if (preg_match("/(\/){2,}/", $requestUri)) {
            $requestUriArr = explode('/', $requestUri);
            $requestUriArr = array_diff($requestUriArr, ['']);
            $requestUri = implode('/', $requestUriArr);
            if (strpos($requestUri,"/")) {
                $requestUri = '/'.$requestUri;
            }
            $redirect = true;
        }

        // Check request path uppercase letters
        if (preg_match_all("/[A-Z]/", $requestUri)) {
            $requestUriArr = explode('?', $requestUri);
            if (preg_match_all("/[A-Z]/", $requestUriArr[0])) {
                $requestUriArr[0] = Str::lower($requestUriArr[0]);
                $requestUri = implode('?', $requestUriArr);
                $redirect = true;
            }
        }

        // Check request end
        if ($requestUri != '/' && evo()->getConfig('friendly_urls', false) && trim(evo()->getConfig('friendly_url_suffix', ''))) {
            $requestUriArr = explode('?', $requestUri);
            $langIndex = '';

            if (evo()->getConfig('check_sLang', false)) {
                $langIndex = '/' . evo()->getLocale() . '/';
            }

            if ($requestUriArr[0] != $langIndex && !str_ends_with($requestUriArr[0], evo()->getConfig('friendly_url_suffix', ''))) {
                $requestUriArr[0] = $requestUriArr[0] . evo()->getConfig('friendly_url_suffix', '');
                $requestUri = implode('?', $requestUriArr);
                $redirect = true;
            }
        }

        $url .= $requestUri;

        // Remove index.php
        if (evo()->getConfig('friendly_urls', false) && Str::contains($url, 'index.php')) {
            $redirect = true;
            $url = str_replace('index.php', '', $url);
        }

        // Check redirect
        if ($redirect) {
            header("HTTP/1.1 301 Moved Permanently");
            header("Location: " . $url);
            die;
        }
    }
});

/**
 * Page Not Found logics
 */
Event::listen('evolution.OnPageNotFound', function () {
    if (config('seiger.settings.sSeo.redirects_enabled', 0) == 1) {
        $requestUri = trim(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH), '/');
        $siteKey = evo()->getConfig('check_sMultisite', false) ? evo()->getConfig('site_key', 'default') : 'all';
        $redirect = sRedirect::whereIn('site_key', [$siteKey, 'all'])->where('old_url', $requestUri)->first();

        if ($redirect) {
            $target = RedirectTarget::normalize($redirect->new_url);
            $status = filter_var($redirect->type, FILTER_VALIDATE_INT);
            if ($target !== null && in_array($status, [301, 302, 307], true)) {
                header('Location: ' . $target, true, $status);
                exit;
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
 * Render SEO Fields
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
        $fields['domain_key'] = $domainKey;
        return view('sSeo::partials.fieldsBlock', $fields)->render();
    }
});

/**
 * Render SEO Tab
 */
Event::listen('evolution.OnDocFormRender', function($params) {
    if (!(new ResourceSeoAccess(evo()))->allows($params['id'] ?? null, 'document')) {
        return;
    }
    if (isset($params['id']) && !empty($params['id']) && !evo()->getConfig('check_sLang', false)) {
        $lang = $params['lang'] ?? 'base';
        $domainKey = sSeo::resolveDocumentDomainKey((int) $params['id'], (string) evo()->getConfig('site_key', 'default'));
        $fields = sSeoModel::where('resource_id', $params['id'])
            ->where('resource_type', 'document')
            ->where('domain_key', $domainKey)
            ->where('lang', $lang)
            ->first()?->toArray() ?? [];
        $fields['lang'] = $lang;
        $fields['domain_key'] = $domainKey;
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
            $data = array_diff(array_keys($seo), $flat) === [] ? [($content?->lang ?? 'base') => $seo] : $seo;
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
