<?php namespace Seiger\sSeo\Controllers;

use Carbon\Carbon;
use EvolutionCMS\Models\SiteContent;
use Illuminate\Http\RedirectResponse;
use InvalidArgumentException;
use Seiger\sArticles\Models\sArticle;
use Seiger\sCommerce\Models\sProduct;
use Seiger\sLang\Facades\sLang;
use Seiger\sMultisite\Models\sMultisite;
use Seiger\sSeo\Facades\sSeo;
use Seiger\sSeo\Models\sRedirect;
use Seiger\sSeo\Models\sSeoModel;
use Seiger\sSeo\Support\ManagerAccess;
use Seiger\sSeo\Support\ManagerReturnTarget;
use Seiger\sSeo\Support\ManagerSettings;
use Seiger\sSeo\Support\ManagerTemplates;
use Seiger\sSeo\Support\RedirectTarget;
use Seiger\sSeo\Support\ResourceSeoAccess;
use Seiger\sSeo\Support\RobotsFiles;
use Seiger\sSeo\Support\SeoTextConflictException;
use Seiger\sSeo\Support\SettingsConflictException;
use Seiger\sSeo\Support\TrustedOrigin;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Seiger\sSeo\Support\Sitemaper;
use View;

/**
 * Show tabs with custom system settings
 *
 * @return \Illuminate\View\View
 */
class sSeoController
{
    /** Build a manager shell containing only accessible tabs and activity. @since 2.0.0 */
    public function module(?string $activeTab = null)
    {
        ManagerAccess::requireTab('dashboard');
        $tabs = collect(config('sseo.module.tabs', []))
            ->filter(function (array $tab): bool {
                if (!ManagerAccess::allows($tab['key'] ?? '')) {
                    return false;
                }
                $setting = (string) ($tab['setting'] ?? '');
                $cmsSetting = (string) ($tab['cms_setting'] ?? '');

                if ($setting !== '' && (int) config('seiger.settings.sSeo.' . $setting, 0) !== 1) {
                    return false;
                }

                return $cmsSetting === '' || (bool) evo()->getConfig($cmsSetting, false);
            })
            ->map(function (array $tab): array {
                $tab['label'] = __($tab['label'] ?? $tab['key']);

                return $tab;
            })
            ->values()
            ->all();

        $activeTab = $activeTab ?: (string) request()->get('tab', 'dashboard');

        return View::make('sSeo::module.shell', [
            'tabs' => $tabs,
            'activeTab' => $activeTab,
            'moduleUrl' => sSeo::route('sSeo.module'),
            'context' => [
                'moduleUrl' => sSeo::route('sSeo.module'),
                'sitemaps' => $sitemaps = $this->dashboardSitemaps(),
                'activity' => $this->dashboardActivity($sitemaps),
            ],
        ]);
    }

    /**
     * Returns the view for the dashboard page.
     *
     * @return mixed The view for the dashboard page.
     */
    public function dashboard()
    {
        return $this->moduleTabRedirect('dashboard');
    }

    protected function dashboardSitemaps(): array
    {
        $sitemaps = [];

        if (evo()->getConfig('check_sMultisite', false)) {
            foreach (sMultisite::all() as $domain) {
                $file = EVO_STORAGE_PATH . $domain->key . DIRECTORY_SEPARATOR . 'sitemap.xml';
                $site = trim($domain->site_name) ? $domain->site_name . ' Sitemap' : __('sSeo::global.pages_in_sitemap');
                $sitemaps[] = $this->sitemapSummary($file, $site);
            }
        } else {
            $file = EVO_BASE_PATH . 'sitemap.xml';
            $site = evo()->getConfig('site_name', __('sSeo::global.pages_in_sitemap')) . ' Sitemap';
            $sitemaps[] = $this->sitemapSummary($file, $site);
        }

        return $sitemaps;
    }

    protected function sitemapSummary(string $file, string $site): array
    {
        clearstatcache(false, $file);

        $exists = file_exists($file);

        return [
            'site' => $site,
            'file' => $file,
            'exists' => $exists,
            'status' => $exists ? 'ready' : 'missing',
            'pages' => $exists ? (Sitemaper::count($file) ?? 0) : 0,
            'time' => $exists ? (filemtime($file) ?? 0) : 0,
        ];
    }

    /** Restrict the activity feed to data visible to this manager. @since 2.0.0 */
    protected function dashboardActivity(array $sitemaps): array
    {
        $activity = [];

        foreach ($sitemaps as $sitemap) {
            $exists = (bool) ($sitemap['exists'] ?? false);
            $time = (int) ($sitemap['time'] ?? 0);

            $activity[] = [
                'icon' => $exists ? 'list-check' : 'alert-triangle',
                'label' => $exists ? __('sSeo::global.activity_sitemap_ready') : __('sSeo::global.activity_sitemap_missing'),
                'summary' => (string) ($sitemap['site'] ?? __('sSeo::global.pages_in_sitemap')),
                'meta' => $exists && $time > 0 ? date('j M Y H:i', $time) : __('sSeo::global.none'),
                'timestamp' => $time ?: 1,
            ];
        }

        try {
            if (ManagerAccess::allows('redirects')) {
                sRedirect::query()
                    ->latest('updated_at')
                    ->limit(12)
                    ->get()
                    ->each(function (sRedirect $redirect) use (&$activity): void {
                        $updatedAt = optional($redirect->updated_at);

                        $activity[] = [
                            'icon' => 'refresh-cw',
                            'label' => __('sSeo::global.activity_redirect_updated'),
                            'summary' => trim((string) $redirect->old_url) . ' -> ' . trim((string) $redirect->new_url),
                            'meta' => $updatedAt->format('j M Y H:i') ?: __('sSeo::global.none'),
                            'timestamp' => $updatedAt->timestamp ?? 1,
                        ];
                    });
            }
        } catch (\Throwable) {
            // Dashboard must stay available while migrations are being installed.
        }

        try {
            sSeoModel::query()
                ->latest('updated_at')
                ->limit(12)
                ->get()
                ->each(function (sSeoModel $seo) use (&$activity): void {
                    if (!(new ResourceSeoAccess(evo()))->allows($seo->resource_id, $seo->resource_type)) {
                        return;
                    }
                    $updatedAt = optional($seo->updated_at);
                    $resource = trim((string) $seo->resource_type) . ' #' . (int) $seo->resource_id;

                    $activity[] = [
                        'icon' => 'tags',
                        'label' => __('sSeo::global.activity_seo_updated'),
                        'summary' => $resource,
                        'meta' => $updatedAt->format('j M Y H:i') ?: __('sSeo::global.none'),
                        'timestamp' => $updatedAt->timestamp ?? 1,
                    ];
                });
        } catch (\Throwable) {
            // Dashboard must stay available while migrations are being installed.
        }

        usort($activity, static fn (array $left, array $right): int => ($right['timestamp'] ?? 0) <=> ($left['timestamp'] ?? 0));

        return array_slice($activity, 0, 50);
    }

    /**
     * Returns the view for the redirects page.
     *
     * @return mixed The view for the redirects page.
     */
    public function redirects()
    {
        return $this->moduleTabRedirect('redirects');
    }

    /** Open the templates editor in the module shell. @since 2.0.0 */
    public function templates()
    {
        return $this->moduleTabRedirect('templates');
    }

    /** Accept versioned templates fields from manager forms. @since 2.0.0 */
    public function updateTemplates(): RedirectResponse
    {
        return $this->saveEditor('templates');
    }

    /** Open the robots editor in the module shell. @since 2.0.0 */
    public function robots()
    {
        return $this->moduleTabRedirect('robots');
    }

    /** Accept versioned robots fields from manager forms. @since 2.0.0 */
    public function updateRobots(): RedirectResponse
    {
        return $this->saveEditor('robots');
    }

    /** Open the configure editor in the module shell. @since 2.0.0 */
    public function configure()
    {
        return $this->moduleTabRedirect('configure');
    }

    /** Accept versioned configure fields from manager forms. @since 2.0.0 */
    public function updateConfigure(): RedirectResponse
    {
        return $this->saveEditor('configure');
    }

    /** Open the analytics editor in the module shell. @since 2.0.0 */
    public function analytics()
    {
        return $this->moduleTabRedirect('configure');
    }

    /** Accept versioned analytics fields from manager forms. @since 2.0.0 */
    public function updateAnalytics(): RedirectResponse
    {
        return $this->saveEditor('analytics');
    }

    /** Share Livewire validation and persistence with the original POST endpoints. @since 2.0.0 */
    private function saveEditor(string $tab): RedirectResponse
    {
        ManagerAccess::requireWrite($tab);
        $input = request()->post();
        $versionKey = $tab === 'robots' ? '_sseo_versions' : '_sseo_settings_versions';
        $versions = $input[$versionKey] ?? null;
        unset($input['_token'], $input[$versionKey]);
        try {
            match ($tab) {
                'robots' => RobotsFiles::save($input, $versions),
                'templates' => ManagerTemplates::save($input, $versions),
                'configure', 'analytics' => (new ManagerSettings())->save($input, $versions, $tab),
            };
        } catch (SettingsConflictException|SeoTextConflictException $exception) {
            $key = match ($tab) {
                'templates' => 'templates_conflict',
                'robots' => 'seo_file_conflict',
                default => 'settings_conflict',
            };
            throw new ConflictHttpException(__('sSeo::global.' . $key), $exception);
        } catch (InvalidArgumentException $exception) {
            $key = match ($tab) {
                'templates' => 'templates_invalid',
                'robots' => 'seo_file_invalid_input',
                'analytics' => 'analytics_invalid_input',
                default => 'settings_invalid_input',
            };
            throw new UnprocessableEntityHttpException(__('sSeo::global.' . $key), $exception);
        }
        return $this->moduleTabRedirect($tab === 'analytics' ? 'configure' : $tab, 303);
    }

    /** Always return to a local, named module route, independent of Referer. @since 2.0.0 */
    protected function moduleTabRedirect(string $tab, int $status = 302): RedirectResponse
    {
        $module = sSeo::route('sSeo.module');
        $url = parse_url($module, PHP_URL_PATH);
        $query = parse_url($module, PHP_URL_QUERY);
        if (!is_string($url) || !str_starts_with($url, '/') || RedirectTarget::normalize($url) !== $url) {
            throw new InvalidArgumentException('Invalid manager module route.');
        }
        if (is_string($query) && preg_match('/\Aa=[0-9]+\z/', $query)) {
            $url .= '?' . $query;
        }
        if ($tab !== 'dashboard') {
            $url .= (str_contains($url, '?') ? '&' : '?') . 'tab=' . rawurlencode($tab);
        }
        return new RedirectResponse($url, $status, ['Cache-Control' => 'no-store']);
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
    public function generateSitemap()
    {
        $urls = [];
        $isLang = evo()->getConfig('check_sLang', false);
        $baseUrl = trim(evo()->getConfig('site_url', '/'), '/');

        // Evolution CMS Resources
        $resources = SiteContent::leftJoin('s_seo', function($join) {
            $join->on('site_content.id', '=', 's_seo.resource_id');
            $join->where('s_seo.resource_type', '=', 'document');
        })->where(function($query) {
            $query->whereNot('exclude_from_sitemap', true)->orWhereNull('exclude_from_sitemap');
        })
            ->wherePublished(1)
            ->whereDeleted(0)
            ->get();

        if (!empty($resources)) {
            foreach ($resources as $resource) {
                if ($isLang && $resource->lang != 'base' && ($resource->lang != sLang::langDefault() || evo()->getConfig('s_lang_default_show', 0) == 1)) {
                    $siteUrl = trim($baseUrl . '/' . trim($resource->lang ?? ''), '/');
                } else {
                    $siteUrl = $baseUrl;
                }

                if ($resource->id == evo()->getConfig('site_start', 1)) {
                    if ($isLang && $resource->lang != 'base' && ($resource->lang != sLang::langDefault() || evo()->getConfig('s_lang_default_show', 0) == 1)) {
                        $loc = $siteUrl . '/';
                    } else {
                        $loc = $siteUrl;
                    }
                } else {
                    $loc = $siteUrl . str_replace($baseUrl, '', url($resource->id));
                }

                $lastmod = $resource->last_modified ? Carbon::parse($resource->last_modified)->toAtomString() : Carbon::parse($resource->editedon)->toAtomString();
                $changefreq = $resource->changefreq ?? 'always';
                $priority = $resource->priority ?? '0.5';
                $urls[$loc] = compact('loc', 'lastmod', 'changefreq', 'priority');
            }
        }

        // sCommerce Products
        if (evo()->getConfig('check_sCommerce', false)) {
            $products = sProduct::select('*', 's_seo.lang as lang')
                ->leftJoin('s_seo', function($join) {
                    $join->on('s_products.id', '=', 's_seo.resource_id');
                    $join->where('s_seo.resource_type', '=', 'product');
                })->where(function($query) {
                    $query->whereNot('exclude_from_sitemap', true)->orWhereNull('exclude_from_sitemap');
                })
                ->active()
                ->get();

            if (!empty($products)) {
                foreach ($products as $product) {
                    $productLang = (string)($product->lang ?? '');
                    if ($isLang && $productLang !== '' && $productLang !== 'base' && ($productLang != sLang::langDefault() || evo()->getConfig('s_lang_default_show', 0) == 1)) {
                        $siteUrl = $baseUrl . '/' . trim($productLang);
                    } else {
                        $siteUrl = $baseUrl;
                    }

                    $productLink = (string)($product->link ?? '');
                    $loc = $siteUrl . trim($productLink, '.');
                    $lastmod = $product->last_modified ? Carbon::parse($product->last_modified)->toAtomString() : Carbon::parse($product->updated_at)->toAtomString();
                    $changefreq = $product->changefreq ?? 'always';
                    $priority = $product->priority ?? '0.5';
                    $urls[$loc] = compact('loc', 'lastmod', 'changefreq', 'priority');
                }
            }
        }

        // sArticles Publications
        if (evo()->getConfig('check_sArticles', false)) {
            $publications = sArticle::leftJoin('s_seo', function($join) {
                $join->on('s_articles.id', '=', 's_seo.resource_id');
                $join->where('s_seo.resource_type', '=', 'publication');
            })
                ->where(function($q) {
                    $q->whereNot('exclude_from_sitemap', true)->orWhereNull('exclude_from_sitemap');
                })
                ->get();

            if (!empty($publications)) {
                foreach ($publications as $publication) {
                    $publicationLang = (string)($publication->lang ?? '');
                    if ($isLang && $publicationLang !== '' && $publicationLang !== 'base' && ($publicationLang != sLang::langDefault() || evo()->getConfig('s_lang_default_show', 0) == 1)) {
                        $siteUrl = $baseUrl . '/' . trim($publicationLang);
                    } else {
                        $siteUrl = $baseUrl;
                    }

                    $publicationLink = (string)($publication->link ?? '');
                    $loc = $siteUrl . trim($publicationLink, '.');
                    $lastmod = $publication->last_modified ? Carbon::parse($publication->last_modified)->toAtomString() : Carbon::parse($publication->updated_at)->toAtomString();
                    $changefreq = $publication->changefreq ?? 'always';
                    $priority = $publication->priority ?? '0.5';
                    $urls[$loc] = compact('loc', 'lastmod', 'changefreq', 'priority');
                }
            }
        }

        $this->writeSitemap(EVO_BASE_PATH . 'sitemap.xml', array_values($urls));
    }

    /**
     * Generate Multisite sitemap.xml file.
     *
     * This method generates a sitemap file for a multisite setup by fetching resources from the Evolution CMS (including
     * site content, sCommerce products, and sArticles publications). It renders an XML structure and saves the contents
     * to the "sitemap.xml" file in the storage path of the specific site.
     *
     * - It considers settings from `seiger.settings.sSeo.generate_sitemap` to decide whether to generate
     *   the sitemap.
     * - It gathers the URLs from site content, sCommerce products, and sArticles publications, including
     *   their metadata like `lastmod`, `changefreq`, and `priority`.
     * - The sitemap file is saved as "sitemap.xml" in the storage path specific to the domain in a multisite setup.
     *
     * @param int $root The root ID for the specific multisite. If no multisite is found, it defaults to `0`.
     * @return void
     */
    public function generateMultisiteSitemap(int $root = 0)
    {
        $urls = [];
        $isLang = evo()->getConfig('check_sLang', false);

        $domain = sMultisite::whereResource($root)->whereActive(1)->first();
        if (empty($domain)) {
            $domain = sMultisite::where('key', 'default')->first();
        }

        $baseUrl = trim(\Seiger\sMultisite\Facades\sMultisite::scheme(evo()->getConfig('server_protocol', 'https') . '://' . $domain->domain), '/');

        if ($domain->resource == 0) {
            $domainBaseIds = evo()->getChildIds(0, 1);
            $domains = sMultisite::all();
            $multisiteResources = $domains->pluck('resource')->toArray();
            if (count($multisiteResources)) {
                $domainBaseIds = array_diff($domainBaseIds, $multisiteResources);
            }
            $domainIds = $domainBaseIds ?? [];
            foreach ($domainBaseIds as $domainBaseId) {
                $domainIds = array_merge($domainIds, evo()->getChildIds($domainBaseId));
            }
        } else {
            $domainIds = array_merge(evo()->getChildIds($domain->resource));
        }
        if (empty($domainIds)) {
            $domainIds = [0];
        }

        // Evolution CMS Resources
        $resources = SiteContent::leftJoin('s_seo', function($join) {
                $join->on('site_content.id', '=', 's_seo.resource_id');
                $join->where('s_seo.resource_type', '=', 'document');
            })->where(function($query) {
                $query->whereNot('exclude_from_sitemap', true)->orWhereNull('exclude_from_sitemap');
            })->where(function($q) use($domain) {
                $q->where('domain_key', $domain->key)->orWhereNull('domain_key');
            })->whereIn('id', $domainIds)
            ->wherePublished(1)
            ->whereDeleted(0)
            ->get();

        if (!empty($resources)) {
            foreach ($resources as $resource) {
                if ($isLang && $resource->lang != 'base' && ($resource->lang != sLang::langDefault() || evo()->getConfig('s_lang_default_show', 0) == 1)) {
                    $siteUrl = trim($baseUrl . '/' . trim($resource->lang ?? ''), '/');
                } else {
                    $siteUrl = $baseUrl;
                }

                if ($resource->id == $domain->site_start) {
                    if ($isLang && $resource->lang != 'base' && ($resource->lang != sLang::langDefault() || evo()->getConfig('s_lang_default_show', 0) == 1)) {
                        $loc = $siteUrl . '/';
                    } else {
                        $loc = $siteUrl;
                    }
                } else {
                    $loc = $siteUrl . str_replace($baseUrl, '', url($resource->id));
                }

                $lastmod = $resource->last_modified ? Carbon::parse($resource->last_modified)->toAtomString() : Carbon::parse($resource->editedon)->toAtomString();
                $changefreq = $resource->changefreq ?? 'always';
                $priority = $resource->priority ?? '0.5';
                $urls[$loc] = compact('loc', 'lastmod', 'changefreq', 'priority');
            }
        }

        // sCommerce Products
        if (evo()->getConfig('check_sCommerce', false)) {
            $products = sProduct::select('*', 's_seo.lang as lang')
                ->leftJoin('s_seo', function($join) {
                    $join->on('s_products.id', '=', 's_seo.resource_id');
                    $join->where('s_seo.resource_type', '=', 'product');
                })->where(function($q) {
                    $q->whereNot('exclude_from_sitemap', true)->orWhereNull('exclude_from_sitemap');
                //})->where(function($q) use($domain) {
                //    $q->where('domain_key', $domain->key)->orWhereNull('domain_key');
                })->whereHas('categories', function ($q) use ($domainIds) {
                    $q->whereIn('category', $domainIds);
                })->active()
                ->get();

            if (!empty($products)) {
                foreach ($products as $product) {
                    if ($isLang && $product->lang != 'base' && ($product->lang != sLang::langDefault() || evo()->getConfig('s_lang_default_show', 0) == 1)) {
                        $siteUrl = trim($baseUrl . '/' . trim($product->lang ?? ''), '/');
                    } else {
                        $siteUrl = $baseUrl;
                    }

                    $loc = $siteUrl . str_replace($baseUrl, '', $product->link);
                    $lastmod = $product->last_modified ? Carbon::parse($product->last_modified)->toAtomString() : Carbon::parse($product->updated_at)->toAtomString();
                    $changefreq = $product->changefreq ?? 'always';
                    $priority = $product->priority ?? '0.5';
                    $urls[$loc] = compact('loc', 'lastmod', 'changefreq', 'priority');
                }
            }
        }

        // sArticles Publications
        if (evo()->getConfig('check_sArticles', false)) {
            $publications = sArticle::select('*', 's_seo.lang as lang')
                ->leftJoin('s_seo', function($join) {
                    $join->on('s_articles.id', '=', 's_seo.resource_id');
                    $join->where('s_seo.resource_type', '=', 'publication');
                })->where(function($q) {
                    $q->whereNot('exclude_from_sitemap', true)->orWhereNull('exclude_from_sitemap');
                })->whereIn('parent', $domainIds)
                ->get();

            if (!empty($publications)) {
                foreach ($publications as $publication) {
                    if ($isLang && $publication->lang != 'base' && ($publication->lang != sLang::langDefault() || evo()->getConfig('s_lang_default_show', 0) == 1)) {
                        $siteUrl = $baseUrl . '/' . trim($product->lang);
                    } else {
                        $siteUrl = $baseUrl;
                    }

                    $loc = $siteUrl . str_replace(EVO_SITE_URL, '/', $publication->link);
                    $lastmod = $publication->last_modified ? Carbon::parse($publication->last_modified)->toAtomString() : Carbon::parse($publication->updated_at)->toAtomString();
                    $changefreq = $publication->changefreq ?? 'always';
                    $priority = $publication->priority ?? '0.5';
                    $urls[$loc] = compact('loc', 'lastmod', 'changefreq', 'priority');
                }
            }
        }

        if (!is_dir(EVO_STORAGE_PATH . $domain->key)) {
            mkdir(EVO_STORAGE_PATH . $domain->key, octdec(evo()->getConfig('new_folder_permissions', '0777')), true);
            chmod(EVO_STORAGE_PATH . $domain->key, octdec(evo()->getConfig('new_folder_permissions', '0777')));
        }

        $this->writeSitemap(EVO_STORAGE_PATH . $domain->key . DIRECTORY_SEPARATOR . 'sitemap.xml', array_values($urls));
    }

    /**
     * Write the sitemap to a file.
     *
     * This method generates an XML structure for the sitemap and writes the content to a file.
     * It loops through all provided URLs and includes their metadata such as `loc`, `lastmod`,
     * `changefreq`, and `priority` in the XML file.
     *
     * @param string $file The path where the sitemap file will be saved.
     * @param array $urls An array of URLs to be included in the sitemap, each containing `loc`, `lastmod`, `changefreq`, and `priority`.
     * @return void
     */
    public function writeSitemap(string $file, array $urls): void
    {
        // Start the XML structure
        $sitemap = '<?xml version="1.0" encoding="UTF-8"?>' . PHP_EOL;
        $sitemap .= '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . PHP_EOL;

        // Loop through each URL and add it to the sitemap
        foreach ($urls as $url) {
            $sitemap .= '    <url>' . PHP_EOL;
            $sitemap .= '        <loc>' . htmlspecialchars($url['loc']) . '</loc>' . PHP_EOL;
            $sitemap .= '        <lastmod>' . $url['lastmod'] . '</lastmod>' . PHP_EOL;
            $sitemap .= '        <changefreq>' . $url['changefreq'] . '</changefreq>' . PHP_EOL;
            $sitemap .= '        <priority>' . $url['priority'] . '</priority>' . PHP_EOL;
            $sitemap .= '    </url>' . PHP_EOL;
        }

        // Close the XML structure
        $sitemap .= '</urlset>' . PHP_EOL;

        // Write the XML file
        file_put_contents($file, $sitemap);
    }

    /** Check the exact resource before writing and return to a trusted manager location. @since 2.0.0 */
    public function updateModuleFields()
    {
        $request = request();
        $core = evo();
        $data = $request->post('sseo', []);
        if (!is_array($data) || !(new ResourceSeoAccess($core))->allows(
            $data['resource_id'] ?? null, $data['resource_type'] ?? 'document'
        )) {
            throw new AccessDeniedHttpException();
        }
        $data['resource_id'] = (int)$data['resource_id'];
        $data['resource_type'] = $data['resource_type'] ?? 'document';
        $target = ManagerReturnTarget::resolve($request, $this->managerUrl(), TrustedOrigin::configured(
            static fn ($key, $default = null) => $core->getConfig($key, $default),
            config('seiger.settings.sSeo.redirect_trusted_origins', [])
        ), (int)config('seiger.settings.sSeo.manage_www', 0));
        sSeo::updateSeoFields($data);
        return new RedirectResponse($target, 303, ['Cache-Control' => 'no-store']);
    }

    /**
     * Read the Core manager URL without constructing it from request headers.
     *
     * @return mixed Core constant, or missing configuration rejected before saving.
     * @since 1.4.0
     */
    protected function managerUrl(): mixed
    {
        return defined('EVO_MANAGER_URL') ? constant('EVO_MANAGER_URL') : null;
    }

    /**
     * Connecting the visual editor to the required fields
     *
     * @param string $ids List of id fields separated by commas
     * @param string $height Window height
     * @param string $editor Which editor to use TinyMCE5, Codemirror
     * @return string
     */
    public function textEditor(string $ids, string $height = '500px', string $editor = ''): string
    {
        $theme = null;
        $elements = [];
        $options = [];
        $ids = explode(",", $ids);

        if (!trim($editor)) {
            $editor = evo()->getConfig('which_editor', 'TinyMCE5');
        }
        if ($editor == 'TinyMCE5') {
            $theme = evo()->getConfig('sart_tinymce5_theme', 'custom');
        }

        foreach ($ids as $id) {
            $elements[] = trim($id);
            if ($theme) {
                $options[trim($id)]['theme'] = $theme;
            }
        }

        return implode("", evo()->invokeEvent('OnRichTextEditorInit', [
            'editor' => $editor,
            'elements' => $elements,
            'height' => $height,
            'contentType' => 'htmlmixed',
            'options' => $options
        ]));
    }

    /**
     * Returns the view for the specified template.
     *
     * @param string $tpl The template name.
     * @param array $data Optional data to be passed to the view.
     * @return mixed The view for the specified template.
     */
    public function view(string $tpl, array $data = [])
    {
        return View::make('sSeo::'.$tpl, $data);
    }
}
