<?php namespace Seiger\sSeo\Controllers;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use EvolutionCMS\Models\EventLog;
use EvolutionCMS\Models\SiteContent;
use EvolutionCMS\Models\SystemSetting;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\NotFoundExceptionInterface;
use Seiger\sArticles\Models\sArticle;
use Seiger\sCommerce\Models\sAttribute;
use Seiger\sCommerce\Models\sProduct;
use Seiger\sLang\Facades\sLang;
use Seiger\sMultisite\Models\sMultisite;
use Seiger\sSeo\Facades\sSeo;
use Seiger\sSeo\Models\sRedirect;
use Seiger\sSeo\Support\AnalyticsIdParser;
use Seiger\sSeo\Support\AnalyticsSettings;
use Seiger\sSeo\Support\ConfigureSettings;
use Seiger\sSeo\Support\DirectoryPolicy;
use Seiger\sSeo\Support\DirectoryCreationException;
use Seiger\sSeo\Support\SettingsFileWriter;
use Seiger\sSeo\Support\SettingsFormState;
use Seiger\sSeo\Support\SettingsConflictException;
use Seiger\sSeo\Support\SettingsWriteException;
use Seiger\sSeo\Support\SeoTextFileWriter;
use Seiger\sSeo\Support\SeoTextWriteException;
use Seiger\sSeo\Support\SeoTextConflictException;
use Seiger\sSeo\Support\SeoFileAccess;
use Seiger\sSeo\Support\SeoTemplateAccess;
use Seiger\sSeo\Support\SeoSettingsAccess;
use Seiger\sSeo\Support\SeoRedirectAccess;
use Seiger\sSeo\Support\RedirectTarget;
use Seiger\sSeo\Support\ManagerReturnTarget;
use Seiger\sSeo\Support\TrustedOrigin;
use Illuminate\Http\RedirectResponse;
use Seiger\sSeo\Support\TemplateSettings;
use Seiger\sSeo\Support\TemplateSettingsWriter;
use Seiger\sSeo\Support\ResourceSeoAccess;
use Seiger\sSeo\Support\Sitemaper;
use Seiger\sSeo\Support\SitemapReadException;
use Seiger\sSeo\Support\SitemapXml;
use Seiger\sSeo\Support\SitemapDate;
use Seiger\sSeo\Support\SitemapFileWriter;
use Seiger\sSeo\Support\SitemapWriteException;
use Seiger\sSeo\Support\SitemapGeneration;
use Seiger\sSeo\Support\SitemapDocument;
use Seiger\sSeo\Support\SitemapParts;
use Seiger\sSeo\Support\SitemapWriteLimitExceeded;
use Seiger\sSeo\Support\SitemapLimitExceeded;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use View;

/**
 * Serve manager SEO views and persist settings, redirect rules, and site files.
 *
 * Manager routes supply access middleware; CMS save events also use the sitemap
 * generation methods without rendering a manager view.
 */
class sSeoController
{
    protected const SETTINGS_FILE = 'custom/config/seiger/settings/sSeo.php';

    /**
     * Prepare dashboard sitemap statistics without presenting incomplete counts.
     *
     * Budget/read failures leave the count unavailable with a fixed localized reason.
     * Other site widgets continue to render; no source path or exception is reflected.
     *
     * @return mixed The dashboard view with complete counts or explicit error states.
     */
    public function dashboard()
    {
        $data = [
            'tabIcon' => '<i data-lucide="layout-dashboard" class="w-6 h-6 text-blue-400 drop-shadow-[0_0_6px_#3b82f6]"></i>',
            'tabName' => __('sSeo::global.dashboard'),
        ];

        $data['sitemaps'] = [];
        if (evo()->getConfig('check_sMultisite', false)) {
            foreach (sMultisite::all() as $domain) {
                $file = EVO_STORAGE_PATH . $domain->key . DIRECTORY_SEPARATOR . 'sitemap.xml';
                $site = trim($domain->site_name) ? $domain->site_name . ' Sitemap' : __('sSeo::global.pages_in_sitemap');
                $pages = 0;
                $error = null;
                $time = 0;

                clearstatcache(false, $file);
                if (file_exists($file)) {
                    $time = filemtime($file) ?? 0;
                    ['pages' => $pages, 'error' => $error] = $this->readSitemapCount($file);
                }

                $data['sitemaps'][] = [
                    'site' => $site,
                    'pages' => $pages,
                    'error' => $error,
                    'time' => $time,
                ];
            }
        } else {
            $file = EVO_BASE_PATH . 'sitemap.xml';
            $site = evo()->getConfig('site_name', __('sSeo::global.pages_in_sitemap')) . ' Sitemap';
            $pages = 0;
            $error = null;
            $time = 0;

            clearstatcache(false, $file);
            if (file_exists($file)) {
                $time = filemtime($file) ?? 0;
                ['pages' => $pages, 'error' => $error] = $this->readSitemapCount($file);
            }

            $data['sitemaps'][] = [
                'site' => $site,
                'pages' => $pages,
                'error' => $error,
                'time' => $time,
            ];
        }

        return $this->view('dashboardTab', $data);
    }

    /**
     * Return a complete sitemap count or an explicit manager-facing unavailable state.
     *
     * Limits and read/configuration failures must never appear as a partial number
     * or crash the rest of the dashboard. Exception messages/paths are not reflected.
     *
     * @param string $file Existing local sitemap selected by the dashboard.
     * @return array{pages: ?int, error: ?string} Count or fixed translation-key suffix.
     * @since 1.4.0
     */
    protected function readSitemapCount(string $file): array
    {
        try {
            return ['pages' => Sitemaper::count($file), 'error' => null];
        } catch (SitemapReadException $exception) {
            return ['pages' => null, 'error' => $exception instanceof SitemapLimitExceeded
                ? 'sitemap_limit_reached' : 'sitemap_read_failed'];
        }
    }

    /**
     * Authorize global redirect access before changing pagination state or reading records.
     *
     * The manager capability covers every site; authorized callers retain the
     * existing search, sort and pagination behavior. Direct calls are guarded too.
     *
     * @return mixed Redirect list editor and available site registrations.
     * @throws AccessDeniedHttpException Without manager redirect access.
     */
    public function redirects()
    {
        if (!SeoRedirectAccess::allows(evo())) {
            throw new AccessDeniedHttpException();
        }
        $data = [
            'tabIcon' => '<i data-lucide="refresh-cw" class="w-6 h-6 text-blue-400 drop-shadow-[0_0_6px_#3b82f6]"></i>',
            'tabName' => __('sSeo::global.redirects'),
        ];
        Paginator::defaultView('sSeo::partials.pagination');
        $b = request()->get('b', 'old_url');
        $d = request()->get('d', 'asc');
        $s = request()->get('s', '');

        $query = sRedirect::query();
        if (trim($s)) {
            $query->where('site_key', 'like', '%' . $s . '%')
                ->orWhere('old_url', 'like', '%' . $s . '%')
                ->orWhere('new_url', 'like', '%' . $s . '%')
                ->orWhere('type', 'like', '%' . $s . '%');
        }
        $query->orderByNatural($b, $d);
        $data['redirects'] = $query->paginate((int)Cookie::get('sSeoPerPage', 50));

        $data['availableSites'] = collect([]);
        if (evo()->getConfig('check_sMultisite', false)) {
            $data['availableSites'] = sMultisite::all();
        }

        return $this->view('redirectsTab', $data);
    }

    /**
     * Authorize redirect creation before inspecting input, querying rows or clearing cache.
     *
     * Validate a relative or explicit HTTP(S) target and typed form fields before
     * duplicate queries or writes. External origins remain an intentional capability
     * of authorized redirect managers. Creation returns the existing AJAX row fragment.
     *
     * @return array{success: bool, message: string, html?: string} Existing AJAX result.
     * @throws AccessDeniedHttpException Without manager redirect access.
     */
    public function addRedirect()
    {
        if (!SeoRedirectAccess::allows(evo())) {
            throw new AccessDeniedHttpException();
        }
        $redirect = request()->only(['old_url', 'new_url', 'redirect_type', 'site_key']);

        if (empty($redirect)) {
            return [
                'success' => false,
                'message' => __('sSeo::global.no_redirects_provided'),
            ];
        }

        $target = RedirectTarget::normalize($redirect['new_url'] ?? null);
        if ($target === null) {
            return ['success' => false, 'message' => __('sSeo::global.invalid_redirect_target')];
        }
        $old = $redirect['old_url'] ?? null;
        $site = $redirect['site_key'] ?? 'all';
        $type = $redirect['redirect_type'] ?? 302;
        if (!is_string($old) || !is_string($site) || $site === ''
            || !in_array($type, [301, '301', 302, '302', 307, '307'], true)) {
            return ['success' => false, 'message' => __('sSeo::global.error_empty_fields')];
        }
        $item['site_key'] = $site;
        $item['old_url'] = ltrim(trim($old), '/');
        $item['new_url'] = $target;
        $item['type'] = (int)$type;

        if ($item['old_url'] === '') {
            return [
                'success' => false,
                'message' => __('sSeo::global.error_empty_fields'),
            ];
        }

        if (sRedirect::where('old_url', $item['old_url'])->whereIn('site_key', [$item['site_key'], 'all'])->exists()) {
            return [
                'success' => false,
                'message' => __('sSeo::global.redirect_exists', ['uri' => $item['old_url']]),
            ];
        }

        $itemDb = sRedirect::create($item);
        evo()->clearCache('full');
        return [
            'success' => true,
            'message' => __('sSeo::global.success_updated'),
            'html' => view('sSeo::partials.redirects.tableRow', ['item' => $itemDb])->render(),
        ];
    }

    /**
     * Authorize redirect deletion before request-method checks or any record lookup.
     *
     * Approved DELETE calls use the existing JSON integer ID lookup and response.
     * The permission is global across sites; method/missing-record and cache behavior
     * remain the responsibility of the existing deletion path.
     *
     * @return array{success: bool, message: string} Existing AJAX deletion result.
     * @throws AccessDeniedHttpException Without manager redirect access.
     */
    public function delRedirect()
    {
        if (!SeoRedirectAccess::allows(evo())) {
            throw new AccessDeniedHttpException();
        }
        if (!request()->isMethod('DELETE')) {
            return [
                'success' => false,
                'message' => __('global.cm_unknown_error'),
            ];
        }

        sRedirect::find(request()->json()->getInt('id'))->delete();

        return [
            'success' => true,
            'message' => __('sSeo::global.redirect_deleted'),
        ];
    }

    /**
     * Prepare the templates for editing and return the view.
     *
     * Authorizes the global template capability and PRO before reading settings
     * or preparing the editor. Its CodeMirror IDs use the same server-derived
     * field/type/language allowlist as the POST writer. Values and per-key
     * versions share a primary-DB snapshot; scoped drafts do not replace baselines.
     *
     * @return \Illuminate\View\View The view for editing SEO templates, including the code editor for the templates.
     * @throws AccessDeniedHttpException Without global template access.
     */
    public function templates()
    {
        if (!SeoTemplateAccess::allows(evo())) {
            throw new AccessDeniedHttpException();
        }
        $data = [
            'tabIcon' => '<i data-lucide="file-text" class="w-6 h-6 text-blue-400 drop-shadow-[0_0_6px_#3b82f6]"></i>',
            'tabName' => __('sSeo::global.templates'),
        ];

        $langs = $this->templateLanguages();
        $productPlaceholderMore = ', [*sku*], [*rating*], [*price*]';

        if (evo()->getConfig('check_sCommerce', false)) {
            $configuredAliases = config('seiger.settings.sSeo.product_attribute_aliases', []);
            if (is_string($configuredAliases)) {
                $configuredAliases = array_map('trim', explode(',', $configuredAliases));
            }

            $configuredAliases = array_values(array_filter(array_map('strval', (array)$configuredAliases), static fn(string $v): bool => trim($v) !== ''));
            if (!empty($configuredAliases)) {
                $realAliases = sAttribute::query()
                    ->active()
                    ->whereIn('alias', $configuredAliases)
                    ->pluck('alias')
                    ->map(static fn($alias) => trim((string)$alias))
                    ->filter()
                    ->unique()
                    ->values()
                    ->all();

                if (!empty($realAliases)) {
                    $productPlaceholderMore .= ', ' . implode(', ', array_map(static fn(string $alias): string => '[*' . $alias . '*]', $realAliases));
                }
            }
        }

        $editor = TemplateSettings::keys($langs, (bool)evo()->getConfig('check_sCommerce', false));

        $data['settingsForm'] = $this->templateForm($editor);
        $codeEditor = $this->textEditor(implode(',', $editor), '500px', 'Codemirror');

        return $this->view('templatesTab', array_merge($data, compact('data', 'langs', 'editor', 'codeEditor', 'productPlaceholderMore')));
    }

    /**
     * Update SEO templates in the system settings.
     *
     * Checks manager capability and PRO, then validates the whole POST against
     * the editor's exact keys and string values. Persistent updates commit as one
     * batch after changed-key checks under row locks; a conflict rolls back and
     * returns intended edits as a scoped draft. No-op forms skip SQL/config/cache
     * effects; in-memory configuration and cache effects follow only after commit.
     *
     * @return RedirectResponse 303 to the templates GET route with its success flash.
     * @throws AccessDeniedHttpException Without global template access.
     * @throws UnprocessableEntityHttpException For any invalid submitted field.
     */
    public function updateTemplates()
    {
        if (!SeoTemplateAccess::allows(evo())) {
            throw new AccessDeniedHttpException();
        }
        $keys = TemplateSettings::keys($this->templateLanguages(), (bool)evo()->getConfig('check_sCommerce', false));
        try {
            $templates = TemplateSettings::validate($this->settingsPost(), $keys);
        } catch (InvalidArgumentException $exception) {
            throw new UnprocessableEntityHttpException(__('sSeo::global.templates_invalid'), $exception);
        }
        $templates = array_map(static fn (string $value): string => removeSanitizeSeed($value), $templates);
        $versions = request()->post('_sseo_settings_versions');
        try {
            $changed = SettingsFormState::changes('templates', $templates, $versions);
            if ($changed !== []) { $this->templateWriter()->save($changed, $versions); }
        } catch (SettingsConflictException) {
            return $this->editorRedirect('sSeo.templates')
                ->withInput(['sseo_settings_draft' => ['templates' => SettingsFormState::draft('templates', $templates, $versions)]])
                ->with('error', __('sSeo::global.templates_conflict'));
        }
        foreach ($changed as $key => $value) { evo()->setConfig($key, $value); }
        if ($changed !== []) { evo()->clearCache('full'); }
        return $this->editorRedirect('sSeo.templates')->with('success', __('sSeo::global.success_updated'));
    }

    /** Bind template SQL to the write connection used by the current CMS DB facade. @since 1.4.0 */
    protected function templateWriter(): TemplateSettingsWriter
    {
        return new TemplateSettingsWriter(DB::table('system_settings')->getConnection());
    }

    /** Capture saved rows and allowlisted drafts together; versions always describe saved state, never drafts. @since 1.4.0 */
    protected function templateForm(array $keys): array
    {
        try {
            $snapshot = SettingsFormState::capture('templates', $this->templateWriter()->snapshot($keys), TemplateSettings::defaults($keys), $keys);
            $draft = request()->hasSession() ? request()->session()->getOldInput('sseo_settings_draft.templates') : null;
            $form = SettingsFormState::restore('templates', $snapshot, $draft);
            $titles = ['title' => 'Meta Title', 'description' => 'Meta Description', 'keywords' => 'Keywords'];
            foreach ($keys as $key) {
                $parts = explode('_', $key, 5);
                $form['labels'][$key] = $titles[$parts[2]] . ' · ' . __('sSeo::global.type_a_' . $parts[3]) . ' (' . strtoupper($parts[4]) . ')';
            }
            return $form;
        } catch (SettingsWriteException $exception) {
            throw new UnprocessableEntityHttpException(__('sSeo::global.templates_read_failed'), $exception);
        }
    }

    /**
     * Obtain languages from the server-side sLang adapter, never POST or query.
     *
     * GET and POST share normalized locales; without sLang only base is writable.
     *
     * @return list<string> Validated configured template languages.
     * @since 1.4.0
     */
    protected function templateLanguages(): array
    {
        return TemplateSettings::languages(evo()->getConfig('check_sLang', false) ? sLang::langConfig() : ['base']);
    }

    /**
     * Authorize and prepare the robots editor from one captured text/version pair per file.
     *
     * Root/sample fallback is resolved before rendering. A scoped session draft is
     * shown alongside current saved text; the template never reopens source files.
     *
     * @return \Illuminate\View\View Editor paths, snapshots, labels and CodeMirror assets.
     */
    public function robots()
    {
        if (!SeoFileAccess::allows(evo())) {
            throw new AccessDeniedHttpException();
        }
        $data = [
            'tabIcon' => '<i data-lucide="file-terminal" class="w-6 h-6 text-blue-400 drop-shadow-[0_0_6px_#3b82f6]"></i>',
            'tabName' => __('sSeo::global.robots'),
        ];

        $editorData = $this->seoTextEditorData('robots');
        $codeEditor = $this->textEditor(implode(',', $editorData['editor']), '500px', 'Codemirror');
        return $this->view('robotsTab', array_merge($data, $editorData, compact('codeEditor')));
    }

    /**
     * Validate and atomically publish robots text through the shared file policy.
     *
     * @return RedirectResponse Named GET editor with success or fixed failure flash.
     * @since 1.4.0
     */
    public function updateRobots()
    {
        return $this->saveSeoTextFile('robots');
    }

    /**
     * Prepare llms.txt files for editing in the manager.
     *
     * Snapshot/version capture mirrors robots handling, without the robots sample.
     * Scoped conflict drafts are paired with current saved text before rendering;
     * source files are not reopened by the Blade template.
     *
     * @return \Illuminate\View\View The view with llms.txt file paths, site names, and code editor setup.
     * @since 1.4.0
     */
    public function llms()
    {
        if (!SeoFileAccess::allows(evo())) {
            throw new AccessDeniedHttpException();
        }
        $data = [
            'tabIcon' => '<i data-lucide="bot" class="w-6 h-6 text-blue-400 drop-shadow-[0_0_6px_#3b82f6]"></i>',
            'tabName' => __('sSeo::global.llms'),
        ];

        $editorData = $this->seoTextEditorData('llms');
        $codeEditor = $this->textEditor(implode(',', $editorData['editor']), '500px', 'Codemirror');
        return $this->view('llmsTab', array_merge($data, $editorData, compact('codeEditor')));
    }

    /**
     * Validate and atomically publish llms text through the shared file policy.
     *
     * @return RedirectResponse Named GET editor with success or fixed failure flash.
     * @since 1.4.0
     */
    public function updateLlms()
    {
        return $this->saveSeoTextFile('llms');
    }

    /**
     * Prepare captured text/version pairs and scoped conflict drafts after authorization.
     *
     * Missing targets use the same root/sample fallback as the guarded writer.
     * Views never reopen source files; each hidden version describes displayed
     * saved bytes. A recovered draft gets a fresh version and a current-text preview.
     *
     * @return array Editor paths, labels, field IDs and literal captured/draft strings.
     * @since 1.4.0
     */
    protected function seoTextEditorData(string $kind): array
    {
        $writer = $this->seoTextWriter();
        $registry = evo()->getConfig('check_sMultisite', false) ? sMultisite::all() : collect();
        $paths = $sites = $fileSnapshots = [];
        try {
            $rows = $registry->isEmpty() ? [null] : $registry->all();
            foreach ($rows as $site) {
                $key = $site === null ? null : SeoTextFileWriter::siteKey($site->key ?? null);
                $field = $key === null ? $kind : $key . '_' . $kind;
                if (isset($fileSnapshots[$field])) { throw new InvalidArgumentException('Duplicate SEO text editor.'); }
                $snapshot = $writer->snapshot($key === null ? EVO_BASE_PATH : EVO_STORAGE_PATH, $kind . '.txt', $key, EVO_BASE_PATH);
                $draft = request()->hasSession() ? request()->session()->getOldInput('sseo_text_draft.' . $kind . '.' . $field) : null;
                $snapshot['hasDraft'] = SeoTextFileWriter::accepts($draft);
                $snapshot['input'] = $snapshot['hasDraft'] ? $draft : $snapshot['content'];
                $snapshot['changed'] = $snapshot['hasDraft'] && $draft !== $snapshot['content'];
                $fileSnapshots[$field] = $snapshot;
                $paths[$field] = $snapshot['path'];
                $sites[$field] = $site === null ? evo()->getConfig('site_name', 'Current website') : ($site->site_name ?? $key);
            }
        } catch (InvalidArgumentException|DirectoryCreationException|SeoTextWriteException $exception) {
            error_log('sSeo text snapshot failed: ' . $exception->getMessage());
            throw new UnprocessableEntityHttpException(trans('sSeo::global.seo_file_invalid_input'), $exception);
        }
        return [$kind => $paths, 'sites' => $sites, 'editor' => array_keys($paths), 'fileSnapshots' => $fileSnapshots];
    }

    /**
     * Preflight every expected POST field and path before publishing individual files.
     *
     * Missing/non-string fields never clear files; explicit multisite empty text does.
     * Root empty text retains the existing validation message. Every editor version
     * is required before writing. Conflicts restore only allowlisted submitted text
     * through a scoped session draft; a fresh GET captures current comparison bytes.
     * An I/O failure or conflict keeps that file's old bytes, but earlier published
     * sites are not rolled back.
     *
     * @param string $kind Internal robots or llms selector.
     * @return RedirectResponse Fixed GET editor and localized flash.
     * @throws AccessDeniedHttpException Without the dedicated global file capability.
     * @since 1.4.0
     */
    protected function saveSeoTextFile(string $kind)
    {
        if (!SeoFileAccess::allows(evo())) {
            throw new AccessDeniedHttpException();
        }
        $response = $this->editorRedirect('sSeo.' . $kind);
        $writer = $this->seoTextWriter();
        $payload = request()->post();
        $sites = evo()->getConfig('check_sMultisite', false) ? sMultisite::all() : collect();
        $plan = [];
        $destinations = [];
        try {
            $keys = $sites->isEmpty() ? [null] : $sites->map(fn ($site) => SeoTextFileWriter::siteKey($site->key ?? null))->all();
            foreach ($keys as $key) {
                $field = $key === null ? $kind : $key . '_' . $kind;
                if (!array_key_exists($field, $payload) || !SeoTextFileWriter::accepts($payload[$field])) {
                    throw new InvalidArgumentException('Invalid or missing SEO text field.');
                }
                if ($key === null && $payload[$field] === '') {
                    return $response->with('error', trans('sSeo::global.' . $kind . '_text_empty'));
                }
                $root = $key === null ? EVO_BASE_PATH : EVO_STORAGE_PATH;
                $path = $writer->destination($root, $kind . '.txt', $key);
                $identity = PHP_OS_FAMILY === 'Windows' ? strtolower($path) : $path;
                if (isset($destinations[$identity])) {
                    throw new InvalidArgumentException('Duplicate SEO text destination.');
                }
                $destinations[$identity] = true;
                $plan[$field] = [$root, $payload[$field], $key];
            }
            $versions = $payload['_sseo_versions'] ?? null;
            if (!is_array($versions) || count($versions) !== count($plan) || array_diff_key($versions, $plan) !== []) {
                throw new SeoTextConflictException('Missing or invalid SEO editor versions.');
            }
            foreach ($plan as $field => $_entry) {
                if (!SeoTextFileWriter::isVersion($versions[$field] ?? null)) { throw new SeoTextConflictException('Missing or invalid SEO editor version.'); }
            }
            $mode = evo()->getConfig('new_folder_permissions', '0755');
            foreach ($plan as $field => [$root, $content, $key]) {
                $writer->writeIfVersion($root, $kind . '.txt', $content, $versions[$field], $key, $mode, EVO_BASE_PATH);
            }
        } catch (SeoTextConflictException $exception) {
            $draft = [];
            foreach ($plan as $field => $_entry) { $draft[$field] = $payload[$field]; }
            return $response->withInput(['sseo_text_draft' => [$kind => $draft]])
                ->with('error', trans('sSeo::global.seo_file_conflict'));
        } catch (InvalidArgumentException $exception) {
            error_log('sSeo text validation failed: ' . $exception->getMessage());
            return $response->with('error', trans('sSeo::global.seo_file_invalid_input'));
        } catch (DirectoryCreationException $exception) {
            error_log('sSeo text directory failed: ' . ($exception->getPrevious() ?? $exception)->getMessage());
            return $response->with('error', trans('sSeo::global.directory_creation_failed'));
        } catch (SeoTextWriteException $exception) {
            error_log('sSeo text publication failed: ' . ($exception->getPrevious()?->getMessage() ?? $exception->getMessage()));
            return $response->with('error', trans('sSeo::global.seo_file_write_failed'));
        }
        return $response->with('success', trans('sSeo::global.success_updated'));
    }

    /**
     * Validate editor read paths using the same root/site policy without creating files.
     *
     * @param string $root Trusted CMS root.
     * @param string $filename Fixed text filename.
     * @param mixed $siteKey Optional stored site key.
     * @return string Validated local path; existence is checked by the caller.
     * @throws UnprocessableEntityHttpException On unsafe or obstructed paths.
     * @since 1.4.0
     */
    protected function seoTextPath(string $root, string $filename, mixed $siteKey = null): string
    {
        try {
            return $this->seoTextWriter()->destination($root, $filename, $siteKey);
        } catch (InvalidArgumentException|DirectoryCreationException $exception) {
            error_log('sSeo text path failed: ' . $exception->getMessage());
            throw new UnprocessableEntityHttpException(trans('sSeo::global.seo_file_invalid_input'));
        }
    }

    /** Supply the atomic text publisher, independently of PHP configuration serialization. @since 1.4.0 */
    protected function seoTextWriter(): SeoTextFileWriter
    {
        return new SeoTextFileWriter();
    }

    /**
     * Authorize the global settings capability before preparing the configuration editor.
     *
     * Direct callers receive the same guard as routes; denied access performs no
     * rendering or configuration reads beyond authentication/permission lookup.
     * Authorized forms bind normalized displayed values to fresh per-key file state.
     *
     * @return mixed The configuration editor view.
     * @throws AccessDeniedHttpException Without manager settings access.
     */
    public function configure()
    {
        if (!SeoSettingsAccess::allows(evo())) {
            throw new AccessDeniedHttpException();
        }
        $data = [
            'tabIcon' => '<i data-lucide="settings" class="w-6 h-6 text-blue-400 drop-shadow-[0_0_6px_#3b82f6]"></i>',
            'tabName' => __('sSeo::global.configure'),
        ];
        $data['settingsForm'] = $this->settingsForm('configure');
        return $this->view('configureTab', $data);
    }

    /**
     * Authorize global analytics access before reading site registrations or tracking IDs.
     *
     * The permission covers analytics for every site; it is independent of PRO.
     * Form values and versions share a fresh file snapshot; badges show saved IDs,
     * while scoped conflict/validation drafts only refill editable inputs.
     *
     * @return mixed Analytics editor with registered-site tracking values.
     * @throws AccessDeniedHttpException Without manager settings access.
     */
    public function analytics()
    {
        if (!SeoSettingsAccess::allows(evo())) {
            throw new AccessDeniedHttpException();
        }
        $data = [
            'tabIcon' => '<i data-lucide="bar-chart-3" class="w-6 h-6 text-blue-400 drop-shadow-[0_0_6px_#3b82f6]"></i>',
            'tabName' => __('sSeo::global.analytics'),
        ];

        $sites = [];
        if (evo()->getConfig('check_sMultisite', false)) {
            $sites = sMultisite::all();
        }
        $data['sites'] = $sites;

        $keys = [];
        foreach ($sites as $site) { $keys[] = $site->key ?? null; }
        $data['settingsForm'] = $this->settingsForm('analytics', $keys);
        $saved = $data['settingsForm']['current'];
        $gtmBySite = $ga4BySite = $gtmActiveBySite = $ga4ActiveBySite = [];
        foreach ($keys === [] ? [null] : $keys as $siteKey) {
            $prefix = $siteKey === null ? '' : $siteKey . '_';
            $slot = $siteKey ?? 'single';
            $gtmRaw = $saved[$prefix . 'gtm_container_id'];
            $ga4Raw = $saved[$prefix . 'ga4_measurement_id'];
            $gtmBySite[$slot] = $gtmRaw;
            $ga4BySite[$slot] = $ga4Raw;
            $gtmActiveBySite[$slot] = AnalyticsIdParser::parseGtmIds($gtmRaw);
            $ga4ActiveBySite[$slot] = AnalyticsIdParser::parseGa4Ids($ga4Raw);
        }

        $data['gtmBySite'] = $gtmBySite;
        $data['ga4BySite'] = $ga4BySite;
        $data['gtmActiveBySite'] = $gtmActiveBySite;
        $data['ga4ActiveBySite'] = $ga4ActiveBySite;

        return $this->view('analyticsTab', $data);
    }

    /**
     * Authorize global configuration updates before inspecting input or touching the PHP file.
     *
     * Only allowlisted POST fields are accepted, with strict enum, boolean and
     * identifier-list validation. The entire partial update is prepared before
     * touching the writer; omitted fields and unrelated server keys are retained.
     * Denial/invalid input precedes filesystem access and full-cache invalidation.
     *
     * @return RedirectResponse 303 to configure GET with the writer's success/error flash.
     * @throws AccessDeniedHttpException Without manager settings access.
     * @throws UnprocessableEntityHttpException On unknown fields or invalid input.
     */
    public function updateConfigure()
    {
        if (!SeoSettingsAccess::allows(evo())) {
            throw new AccessDeniedHttpException();
        }
        try { $updates = ConfigureSettings::validate($this->settingsPost()); }
        catch (InvalidArgumentException $exception) {
            throw new UnprocessableEntityHttpException(__('sSeo::global.settings_invalid_input'), $exception);
        }
        return $this->saveSettings($updates, 'sSeo.configure');
    }

    /**
     * Authorize global analytics writes before site queries, validation or PHP config I/O.
     *
     * Allowlisted POST strings are prepared before ID parsing or config writing.
     * Registered sites determine field names; partial updates retain omitted IDs.
     * Invalid ID text returns the existing form error with scoped POST-only drafts;
     * malformed fields/types return 422. This global capability adds no site ACL.
     *
     * @return RedirectResponse 303 to analytics GET, preserving validation input and flashes.
     * @throws AccessDeniedHttpException Without manager settings access.
     * @throws UnprocessableEntityHttpException On invalid field/type or site context.
     */
    public function updateAnalytics()
    {
        if (!SeoSettingsAccess::allows(evo())) {
            throw new AccessDeniedHttpException();
        }
        try { $prepared = AnalyticsSettings::validate($this->settingsPost(), $this->analyticsSiteKeys()); }
        catch (InvalidArgumentException $exception) {
            throw new UnprocessableEntityHttpException(__('sSeo::global.analytics_invalid_input'), $exception);
        }
        if ($prepared['invalid'] !== []) {
            return $this->editorRedirect('sSeo.analytics')
                ->withInput(['sseo_settings_draft' => ['analytics' => SettingsFormState::draft('analytics', $prepared['input'], request()->post('_sseo_settings_versions'))]])
                ->with('error', __('sSeo::global.analytics_invalid_ids', ['ids' => implode(', ', $prepared['invalid'])]));
        }
        return $this->saveSettings($prepared['updates'], 'sSeo.analytics');
    }

    /**
     * Resolve the same registered sites displayed by Analytics without casting their keys.
     *
     * Empty/disabled multisite retains the unprefixed editor. Malformed or duplicate
     * stored keys are rejected by AnalyticsSettings rather than skipped or coerced.
     *
     * @return list<mixed> Raw server-owned site keys, validated before use.
     * @since 1.4.0
     */
    protected function analyticsSiteKeys(): array
    {
        if (!evo()->getConfig('check_sMultisite', false)) { return []; }
        $keys = [];
        foreach (sMultisite::all() as $site) { $keys[] = $site->key ?? null; }
        return $keys;
    }

    /**
     * Publish a complete configuration after a serialized read/merge/write transaction.
     *
     * The writer re-reads under its persistent sidecar lock, preserving unrelated
     * concurrent and server-owned keys. Only normalized user changes are compared
     * with their rendered baseline under the lock; any conflict rejects the entire save.
     * Scoped drafts retain intended edits while untouched fields refresh. Cache
     * invalidation follows only a successful replacement; filesystem/read failures return a fixed error.
     *
     * @param array<string, mixed> $updates Authorized, mapped editor fields only.
     * @param string $returnRoute Server-selected configure/analytics GET name.
     * @return RedirectResponse Fixed editor GET destination on success or explicit save failure.
     */
    protected function saveSettings(array $updates, string $returnRoute = 'sSeo.configure')
    {
        $response = $this->editorRedirect($returnRoute);
        $editor = $returnRoute === 'sSeo.analytics' ? 'analytics' : 'configure';
        $versions = request()->post('_sseo_settings_versions');
        try {
            $changed = SettingsFormState::changes($editor, $updates, $versions);
            // An unchanged form has no filesystem, lock or cache side effects.
            if ($changed === []) { return $response->with('success', __('sSeo::global.success_updated')); }
            $this->settingsWriter()->update(EVO_CORE_PATH . self::SETTINGS_FILE, function (array $current) use ($changed, $editor, $versions): string {
                SettingsFormState::check($editor, $current, $changed, $versions);
                return $this->dumpSettingsPhp($this->orderSettings(array_merge($current, $changed)));
            }, evo()->getConfig('new_folder_permissions', '0755'));
        } catch (SettingsConflictException) {
            $input = array_intersect_key($this->settingsPost(), $updates);
            return $response->withInput(['sseo_settings_draft' => [$editor => SettingsFormState::draft($editor, $input, $versions)]])
                ->with('error', __('sSeo::global.settings_conflict'));
        } catch (SettingsWriteException $exception) {
            error_log('sSeo settings save failed: ' . ($exception->getPrevious() ?? $exception)->getMessage());
            return $response->with('error', __('sSeo::global.settings_save_failed'));
        }
        evo()->clearCache('full');
        return $response->with('success', __('sSeo::global.success_updated'));
    }

    /** Remove only concurrency metadata; ordinary unknown POST fields still fail strict validation. @since 1.4.0 */
    protected function settingsPost(): array
    {
        $input = request()->post();
        unset($input['_sseo_settings_versions']);
        return $input;
    }

    /** Read one fresh config snapshot, never the request's potentially stale config cache. @since 1.4.0 */
    protected function settingsSnapshot(): array
    {
        return $this->settingsWriter()->snapshot(EVO_CORE_PATH . self::SETTINGS_FILE);
    }

    /** Bind editable values/versions to the same snapshot; restore only this editor's intended changes. @since 1.4.0 */
    protected function settingsForm(string $editor, array $sites = []): array
    {
        try {
            $snapshot = SettingsFormState::capture($editor, $this->settingsSnapshot(),
                require dirname(__DIR__, 2) . '/config/sSeoSettings.php', SettingsFormState::fields($editor, $sites));
            $draft = request()->hasSession() ? request()->session()->getOldInput('sseo_settings_draft.' . $editor) : null;
            return SettingsFormState::restore($editor, $snapshot, $draft);
        } catch (SettingsWriteException|InvalidArgumentException $exception) {
            error_log('sSeo settings snapshot failed: ' . $exception->getMessage());
            throw new UnprocessableEntityHttpException(__('sSeo::global.settings_read_failed'), $exception);
        }
    }

    /**
     * Return a global editor to its named GET route without request-controlled navigation.
     *
     * Keep only the path of a generated route, preserving its mount/index.php
     * prefix while discarding authority and query. Redirector::away() preserves
     * this path and attaches the request/session for with() and withInput(),
     * without qualifying it against a request-derived URL root again.
     *
     * @param string $name One of the five server-owned global editor GET names.
     * @return RedirectResponse Session-aware, origin-relative 303 with no-store.
     * @throws InvalidArgumentException For an unsupported name or unsafe route URL.
     * @since 1.4.0
     */
    protected function editorRedirect(string $name)
    {
        if (!in_array($name, ['sSeo.templates', 'sSeo.configure', 'sSeo.analytics', 'sSeo.robots', 'sSeo.llms'], true)) {
            throw new InvalidArgumentException('A supported global SEO editor route is required.');
        }
        $target = parse_url(route($name, [], true), PHP_URL_PATH);
        if (!is_string($target) || !str_starts_with($target, '/') || str_starts_with($target, '//')
            || RedirectTarget::normalize($target) !== $target) {
            throw new InvalidArgumentException('An origin-relative global SEO editor route is required.');
        }
        return redirect()->away($target, 303, ['Cache-Control' => 'no-store']);
    }

    /**
     * Supply the local atomic writer without coupling manager transport to filesystem I/O.
     *
     * @return SettingsFileWriter Transaction implementation used by both editors.
     * @since 1.4.0
     */
    protected function settingsWriter(): SettingsFileWriter
    {
        return new SettingsFileWriter();
    }

    /**
     * Establish a directory for trusted integration callers through the shared policy.
     *
     * Failures keep native diagnostics in the server log and propagate to the
     * caller, which either returns a fixed manager error or aborts generation.
     * Existing directory modes and the process umask are never changed.
     *
     * @param string $directory Trusted package storage destination.
     * @return void After the directory exists.
     * @throws DirectoryCreationException On directory creation failure.
     * @since 1.4.0
     */
    protected function ensureDirectory(string $directory): void
    {
        try {
            $this->directoryPolicy()->ensure($directory, evo()->getConfig('new_folder_permissions', '0755'));
        } catch (DirectoryCreationException $exception) {
            error_log('sSeo directory creation failed: ' . ($exception->getPrevious() ?? $exception)->getMessage());
            throw $exception;
        }
    }

    /**
     * Supply the common creation policy for all site file destinations.
     *
     * @return DirectoryPolicy Validated mode and native umask behavior.
     * @since 1.4.0
     */
    protected function directoryPolicy(): DirectoryPolicy
    {
        return new DirectoryPolicy();
    }

    /**
     * Retain the established config ordering, including unknown server-owned keys.
     *
     * @param array<string, mixed> $settings Merged settings read under the writer lock.
     * @return array<string, mixed> Preferred editor keys followed by sorted custom keys.
     * @since 1.4.0
     */
    protected function orderSettings(array $settings): array
    {
        $preferred = [
            'meta_tags_mode',
            'manage_www',
            'paginates_get',
            'noindex_get',
            'redirects_enabled',
            'redirect_skip_prefixes',
            'redirect_preserve_prefixes',
            'generate_sitemap',
            'product_attribute_aliases',
            'gtm_container_id',
            'ga4_measurement_id',
        ];

        $ordered = [];
        foreach ($preferred as $key) {
            if (array_key_exists($key, $settings)) {
                $ordered[$key] = $settings[$key];
                unset($settings[$key]);
            }
        }
        if (!empty($settings)) {
            ksort($settings);
            foreach ($settings as $k => $v) {
                $ordered[$k] = $v;
            }
        }

        return $ordered;
    }

    /**
     * @param array<string, mixed> $settings
     */
    protected function dumpSettingsPhp(array $settings): string
    {
        $out = "<?php return [\n";
        foreach ($settings as $key => $value) {
            $out .= "\t" . $this->dumpString((string)$key) . ' => ' . $this->dumpValue($value, 1) . ",\n";
        }
        $out .= "];\n";
        return $out;
    }

    protected function dumpValue(mixed $value, int $indent): string
    {
        if (is_array($value)) {
            return $this->dumpArray($value, $indent);
        }
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if (is_int($value) || is_float($value)) {
            return (string)$value;
        }
        if ($value === null) {
            return 'null';
        }
        return $this->dumpString((string)$value);
    }

    protected function dumpArray(array $value, int $indent): string
    {
        $pad = str_repeat("\t", $indent);
        $padInner = str_repeat("\t", $indent + 1);

        if ($value === []) {
            return '[]';
        }

        $isAssoc = array_keys($value) !== range(0, count($value) - 1);
        $out = "[\n";
        foreach ($value as $k => $v) {
            $out .= $padInner;
            if ($isAssoc) {
                $out .= $this->dumpString((string)$k) . ' => ';
            }
            $out .= $this->dumpValue($v, $indent + 1) . ",\n";
        }
        $out .= $pad . ']';
        return $out;
    }

    /**
     * Encode a literal string for the generated PHP settings array.
     *
     * Used for setting names, nested array keys, and string values. Dollar signs
     * must stay literal when the double-quoted PHP string is later required.
     *
     * @param string $value Unencoded configuration data.
     * @return string A double-quoted PHP string literal.
     */
    protected function dumpString(string $value): string
    {
        $value = str_replace(
            ["\\", "\"", '$', "\r", "\n", "\t"],
            ["\\\\", "\\\"", '\\$', "\\r", "\\n", "\\t"],
            $value
        );
        return '"' . $value . '"';
    }

    /**
     * Generate sitemap.xml file.
     *
     * This method generates a sitemap file by fetching resources from the Evolution CMS (including
     * site content, sCommerce products, and sArticles publications). The method renders an XML structure
     * and saves the contents to the "sitemap.xml" file in the MODX base path.
     *
     * - Runs immediately. The automatic save handler checks the setting and schedules work.
     * - It gathers the URLs from site content, sCommerce products, and sArticles publications, including
     *   their metadata like `lastmod`, `changefreq`, and `priority`.
     * - The sitemap file is saved as "sitemap.xml" in the base path of the MODX site.
     *
     * Register before resource reads. Only the latest admitted attempt can publish;
     * a failed newer attempt preserves published XML without reviving older work.
     * Joined rows are read in stable 250-row pages; serialized entries are spooled
     * to disk, retaining only deduplication keys and positions in memory. Oversized
     * output splits into bounded parts and a last-published index on a registered origin.
     * Source dates are strictly validated from raw attributes; bad dates omit only
     * lastmod and never invent a current date or discard the resource URL.
     *
     * @return void After publication or a nonfatal superseded skip; queries are not a transaction.
     * @throws InvalidArgumentException On an invalid configured destination.
     * @throws DirectoryCreationException On directory obstruction/creation failure.
     * @throws SitemapWriteException On checked file publication failure.
     */
    public function generateSitemap()
    {
        $file = $this->sitemapDestination();
        $generation = $this->beginSitemapGeneration($file);
        $document = new SitemapDocument($this->sitemapWriteLimits(), true, config('seiger.settings.sSeo.sitemap_split_limits', []));
        try {
            $isLang = evo()->getConfig('check_sLang', false);
            $baseUrl = trim(evo()->getConfig('site_url', '/'), '/');
            $document->publicBase($baseUrl . '/');

            // Evolution CMS Resources
            $resources = SiteContent::leftJoin('s_seo', function($join) {
                $join->on('site_content.id', '=', 's_seo.resource_id');
                $join->where('s_seo.resource_type', '=', 'document');
            })->where(function($query) {
                $query->whereNot('exclude_from_sitemap', true)->orWhereNull('exclude_from_sitemap');
            })
                ->wherePublished(1)
                ->whereDeleted(0)
                ->select('site_content.id', 'site_content.editedon', 's_seo.lang as lang', 's_seo.last_modified', 's_seo.changefreq', 's_seo.priority')
                ->orderBy('site_content.id')->orderBy('s_seo.seoid')->lazy(250);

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
                            $loc = $siteUrl . '/';
                        }
                    } else {
                        $loc = $siteUrl . str_replace($baseUrl, '', url($resource->id));
                    }

                    $lastmod = $this->sitemapLastmod($resource, 'editedon');
                    $changefreq = $resource->changefreq ?? 'always';
                    $priority = $resource->priority ?? '0.5';
                    $this->addSitemapRow($document, compact('loc', 'lastmod', 'changefreq', 'priority'));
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
                    ->select('s_products.*', 's_seo.lang as lang', 's_seo.last_modified', 's_seo.changefreq', 's_seo.priority')
                    ->orderBy('s_products.id')->orderBy('s_seo.seoid');

                foreach ($this->sitemapProductLinks($products) as [$product, $productLink]) {
                    $productLang = (string)($product->lang ?? '');
                    if ($isLang && $productLang !== '' && $productLang !== 'base' && ($productLang != sLang::langDefault() || evo()->getConfig('s_lang_default_show', 0) == 1)) {
                        $siteUrl = $baseUrl . '/' . trim($productLang);
                    } else {
                        $siteUrl = $baseUrl;
                    }

                    $loc = $this->sitemapLoc($siteUrl, $productLink);
                    $lastmod = $this->sitemapLastmod($product, 'updated_at');
                    $changefreq = $product->changefreq ?? 'always';
                    $priority = $product->priority ?? '0.5';
                    $this->addSitemapRow($document, compact('loc', 'lastmod', 'changefreq', 'priority'));
                }
            }

            // sArticles Publications
            if (evo()->getConfig('check_sArticles', false)) {
                $publications = sArticle::leftJoin('s_seo', function($join) {
                    $join->on('s_articles.id', '=', 's_seo.resource_id');
                    $join->where('s_seo.resource_type', '=', 'article');
                })
                    ->where(function($q) {
                        $q->whereNot('exclude_from_sitemap', true)->orWhereNull('exclude_from_sitemap');
                    })
                    ->active()
                    ->select('s_articles.*', 's_seo.lang as lang', 's_seo.last_modified', 's_seo.changefreq', 's_seo.priority')
                    ->orderBy('s_articles.id')->orderBy('s_seo.seoid')->lazy(250);

                if (!empty($publications)) {
                    foreach ($publications as $publication) {
                        $publicationLang = (string)($publication->lang ?? '');
                        if ($isLang && $publicationLang !== '' && $publicationLang !== 'base' && ($publicationLang != sLang::langDefault() || evo()->getConfig('s_lang_default_show', 0) == 1)) {
                            $siteUrl = $baseUrl . '/' . trim($publicationLang);
                        } else {
                            $siteUrl = $baseUrl;
                        }

                        $publicationLink = (string)($publication->link ?? '');
                        $loc = $this->sitemapLoc($siteUrl, $publicationLink);
                        $lastmod = $this->sitemapLastmod($publication, 'updated_at');
                        $changefreq = $publication->changefreq ?? 'always';
                        $priority = $publication->priority ?? '0.5';
                        $this->addSitemapRow($document, compact('loc', 'lastmod', 'changefreq', 'priority'));
                    }
                }
            }

            $this->publishSitemapDocument($file, $document, $generation);
        } catch (InvalidArgumentException|DirectoryCreationException|SitemapWriteException $exception) {
            error_log('sSeo sitemap publication failed: ' . ($exception->getPrevious() ?? $exception)->getMessage());
            throw $exception;
        } finally { $document->close(); }
    }

    /**
     * Generate Multisite sitemap.xml file.
     *
     * This method generates a sitemap file for a multisite setup by fetching resources from the Evolution CMS (including
     * site content, sCommerce products, and sArticles publications). It renders an XML structure and saves the contents
     * to the "sitemap.xml" file in the storage path of the specific site.
     *
     * - Runs immediately. The automatic save handler checks the setting and schedules work.
     * - It gathers the URLs from site content, sCommerce products, and sArticles publications, including
     *   their metadata like `lastmod`, `changefreq`, and `priority`.
     * - The sitemap file is saved as "sitemap.xml" in the storage path specific to the domain in a multisite setup.
     * - Destination validation precedes resource queries; checked publication failures propagate.
     * - Registration precedes payload reads; refreshed site metadata must retain the same target.
     * - A newer registration permanently supersedes this attempt even if that newer run fails.
     * - Raw source dates use strict validation; invalid lastmod leaves the URL intact.
     * - Stable 250-row joined pages and disk-backed entries avoid full result/XML arrays.
     * - Oversized sets publish bounded immutable parts before the registered-origin index.
     * - Core getChildIds still supplies an in-memory domain membership list.
     *
     * @param int $root The root ID for the specific multisite. If no multisite is found, it defaults to `0`.
     * @return void After publication or a nonfatal superseded skip.
     * @throws InvalidArgumentException On malformed site keys or unsafe destination paths.
     * @throws DirectoryCreationException When the site's storage directory cannot be created.
     * @throws SitemapWriteException On checked publication failure, preserving previous XML.
     */
    public function generateMultisiteSitemap(int $root = 0)
    {
        $domain = $this->sitemapDomain($root);
        $file = $this->sitemapDestination($domain->key ?? '');
        $generation = $this->beginSitemapGeneration($file);
        $document = new SitemapDocument($this->sitemapWriteLimits(), true, config('seiger.settings.sSeo.sitemap_split_limits', []));
        try {
            // Refresh payload metadata after registration; the first read only selects a target.
            $domain = $this->sitemapDomain($root);
            $current = $this->sitemapDestination($domain->key ?? '');
            if (PHP_OS_FAMILY === 'Windows' ? strcasecmp($current, $generation->file) !== 0 : $current !== $generation->file) {
                throw new SitemapWriteException('Sitemap site selection changed during generation registration.');
            }

            $isLang = evo()->getConfig('check_sLang', false);
            $baseUrl = trim(\Seiger\sMultisite\Facades\sMultisite::scheme(evo()->getConfig('server_protocol', 'https') . '://' . $domain->domain), '/');
            $document->publicBase($baseUrl . '/');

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
                })->whereIn('site_content.id', $domainIds)
                ->wherePublished(1)
                ->whereDeleted(0)
                ->select('site_content.id', 'site_content.editedon', 's_seo.lang as lang', 's_seo.last_modified', 's_seo.changefreq', 's_seo.priority')
                ->orderBy('site_content.id')->orderBy('s_seo.seoid')->lazy(250);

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
                            $loc = $siteUrl . '/';
                        }
                    } else {
                        $loc = $siteUrl . str_replace($baseUrl, '', url($resource->id));
                    }

                    $lastmod = $this->sitemapLastmod($resource, 'editedon');
                    $changefreq = $resource->changefreq ?? 'always';
                    $priority = $resource->priority ?? '0.5';
                    $this->addSitemapRow($document, compact('loc', 'lastmod', 'changefreq', 'priority'));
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
                    })->whereHas('categories', function ($q) use ($domainIds) {
                        $q->whereIn('category', $domainIds);
                    })->active()
                    ->select('s_products.*', 's_seo.lang as lang', 's_seo.last_modified', 's_seo.changefreq', 's_seo.priority')
                    ->orderBy('s_products.id')->orderBy('s_seo.seoid');

                foreach ($this->sitemapProductLinks($products, (string)$domain->key) as [$product, $productLink]) {
                    if ($isLang && $product->lang != 'base' && ($product->lang != sLang::langDefault() || evo()->getConfig('s_lang_default_show', 0) == 1)) {
                        $siteUrl = trim($baseUrl . '/' . trim($product->lang ?? ''), '/');
                    } else {
                        $siteUrl = $baseUrl;
                    }

                    $loc = $this->sitemapLoc($siteUrl, $productLink);
                    $lastmod = $this->sitemapLastmod($product, 'updated_at');
                    $changefreq = $product->changefreq ?? 'always';
                    $priority = $product->priority ?? '0.5';
                    $this->addSitemapRow($document, compact('loc', 'lastmod', 'changefreq', 'priority'));
                }
            }

            // sArticles Publications
            if (evo()->getConfig('check_sArticles', false)) {
                $publications = sArticle::select('*', 's_seo.lang as lang')
                    ->leftJoin('s_seo', function($join) {
                        $join->on('s_articles.id', '=', 's_seo.resource_id');
                        $join->where('s_seo.resource_type', '=', 'article');
                    })->where(function($q) {
                        $q->whereNot('exclude_from_sitemap', true)->orWhereNull('exclude_from_sitemap');
                    })->whereIn('parent', $domainIds)
                    ->active()
                    ->select('s_articles.*', 's_seo.lang as lang', 's_seo.last_modified', 's_seo.changefreq', 's_seo.priority')
                    ->orderBy('s_articles.id')->orderBy('s_seo.seoid')->lazy(250);

                if (!empty($publications)) {
                    foreach ($publications as $publication) {
                        if ($isLang && $publication->lang != 'base' && ($publication->lang != sLang::langDefault() || evo()->getConfig('s_lang_default_show', 0) == 1)) {
                            $siteUrl = $baseUrl . '/' . trim($publication->lang);
                        } else {
                            $siteUrl = $baseUrl;
                        }

                        $loc = $this->sitemapLoc($siteUrl, (string)$publication->link);
                        $lastmod = $this->sitemapLastmod($publication, 'updated_at');
                        $changefreq = $publication->changefreq ?? 'always';
                        $priority = $publication->priority ?? '0.5';
                        $this->addSitemapRow($document, compact('loc', 'lastmod', 'changefreq', 'priority'));
                    }
                }
            }

            $this->publishSitemapDocument($file, $document, $generation);
        } catch (InvalidArgumentException|DirectoryCreationException|SitemapWriteException $exception) {
            error_log('sSeo sitemap publication failed: ' . ($exception->getPrevious() ?? $exception)->getMessage());
            throw $exception;
        } finally { $document->close(); }
    }

    /**
     * Resolve primary category IDs once per SQL page, keeping product URL rules in sCommerce.
     *
     * Constrain the existing relation so deleted categories stay excluded. The domain owning
     * the output selects the primary scope even when a CLI runner has a different site key.
     * Other link rules and integrations without the category shortcut use the native link once.
     *
     * @param Builder $query Ordered product and SEO rows, including repeated product languages.
     * @param string|null $siteKey Registered multisite key, or null for a single site.
     * @return \Generator<int, array{object, string}>
     * @since 1.4.0
     */
    private function sitemapProductLinks($query, ?string $siteKey = null): \Generator
    {
        $byCategory = config('seiger.settings.sCommerce.product.link_rule', 'root') === 'category'
            && $query instanceof Builder && method_exists($query->getModel(), 'categories')
            && method_exists($query->getModel(), 'getLinkAttribute');
        if ($byCategory) {
            $scope = $siteKey === null ? 'primary' : 'primary_' . $siteKey;
            $query->with(['categories' => static function (BelongsToMany $relation) use ($scope): void {
                $relation->wherePivot('scope', $scope)->select($relation->getRelated()->getQualifiedKeyName());
            }]);
            $root = (int)config('seiger.settings.sCommerce.basic.catalog_root', evo()->getConfig('site_start', 1));
            if ($siteKey !== null) {
                $root = (int)config('seiger.settings.sCommerce.basic.catalog_root' . $siteKey, $root);
            }
        }

        foreach ($query->lazy(250) as $product) {
            if ($byCategory) {
                $category = (int)($product->getRelation('categories')->first()?->getKey() ?? $root);
                yield [$product, (string)$product->getLinkAttribute($category)];
            } else {
                yield [$product, (string)$product->link];
            }
        }
    }

    /**
     * Read raw date attributes before Eloquent can parse or repair a stored date.
     *
     * @param object $resource Eloquent resource model or a plain public-field row.
     * @param string $fallback Server-selected editedon/updated_at attribute name.
     * @return string|null Valid modification date; null omits metadata only.
     * @since 1.4.0
     */
    protected function sitemapLastmod(object $resource, string $fallback): ?string
    {
        $attributes = $resource instanceof Model ? $resource->getAttributes() : get_object_vars($resource);
        return SitemapDate::select($attributes['last_modified'] ?? null, $attributes[$fallback] ?? null);
    }

    /**
     * Write a UTF-8 sitemap with validated optional metadata and XML text encoding.
     *
     * Invalid/missing optional fields are omitted independently. Malformed entries
     * and non-string or invalid UTF-8/XML loc values are skipped before coercion.
     * Existing loc normalization and first-entry deduplication remain in effect.
     * The complete document is published atomically only to the configured root or
     * one site sitemap. Checked failures propagate to the caller; previous XML is
     * retained before replacement. Unique URL limits stop collection; final XML
     * byte limits are checked before opening the publisher. XML is spooled to a
     * temporary file; supplied arrays remain caller-owned. No success flash is emitted.
     * Direct prepared arrays register as fresh work at publication time. Integrations
     * collecting concurrently must beginSitemapGeneration() before reading resources
     * and then use writeSitemapGeneration() to reject obsolete prepared snapshots.
     *
     * @param string $file Absolute configured root or one-segment site sitemap.xml.
     * @param array<array-key, mixed> $urls Raw entries; valid rows have loc and optional lastmod/changefreq/priority.
     * @return void After successful publication.
     * @throws InvalidArgumentException On paths outside the fixed root/site layouts.
     * @throws DirectoryCreationException On an obstructed/missing unwritable directory.
     * @throws SitemapWriteLimitExceeded On output URL/byte overflow, before destination file operations.
     * @throws SitemapWriteException On checked publication failure.
     */
    public function writeSitemap(string $file, array $urls): void
    {
        $this->saveSitemap($file, $urls);
    }

    /**
     * Publish a previously registered generation after the normal XML/budget checks.
     *
     * @param SitemapGeneration $generation Handle issued before resource collection.
     * @param array<array-key,mixed> $urls Prepared generation rows.
     * @return bool True on publication, false when a newer attempt superseded it.
     * @throws SitemapWriteException On budget, coordination or publication failure.
     * @since 1.4.0
     */
    public function writeSitemapGeneration(SitemapGeneration $generation, array $urls): bool
    {
        return $this->saveSitemap($generation->file, $urls, $generation);
    }

    /**
     * Spool prepared rows and share finite output budgets across direct and registered writers.
     *
     * @param string $file Fixed trusted destination.
     * @param array<array-key,mixed> $urls Complete input rows for this attempt.
     * @param SitemapGeneration|null $generation Null for a direct prepared-data write.
     * @return bool Whether XML was actually replaced; superseded work is a normal skip.
     * @since 1.4.0
     */
    protected function saveSitemap(string $file, array $urls, ?SitemapGeneration $generation = null): bool
    {
        $document = new SitemapDocument($this->sitemapWriteLimits());
        try {
            foreach ($urls as $url) { $this->addSitemapRow($document, $url); }
            return $this->publishSitemapDocument($file, $document, $generation);
        } catch (InvalidArgumentException|DirectoryCreationException|SitemapWriteException $exception) {
            error_log('sSeo sitemap publication failed: ' . ($exception->getPrevious() ?? $exception)->getMessage());
            throw $exception;
        } finally { $document->close(); }
    }

    /** Normalize one row before disk-backed deduplication and metadata encoding. @since 1.4.0 */
    protected function addSitemapRow(SitemapDocument $document, mixed $url): void
    {
        if (!is_array($url) || !SitemapXml::isText($url['loc'] ?? null)) { return; }
        $loc = $this->normalizeSitemapLoc($url['loc']);
        if ($loc !== '') { $document->add($url['loc'], $loc, $url); }
    }

    /** Validate a single document/set and authorize a split index origin before atomic publication. @since 1.4.0 */
    protected function publishSitemapDocument(string $file, SitemapDocument $document, ?SitemapGeneration $generation = null): bool
    {
        $document->validate();
        $base = null;
        if ($document->partCount() > 1) {
            $origins = TrustedOrigin::configured(evo()->getConfig(...), config('seiger.settings.sSeo.redirect_trusted_origins', []));
            $base = SitemapParts::registeredBase($document->publicBase(), $origins, (int)config('seiger.settings.sSeo.manage_www', 0));
            if ($base === null) { throw new InvalidArgumentException('Unregistered sitemap index origin.'); }
        }
        $published = $this->sitemapWriter()->publishDocument($file, $document, $generation, $base);
        if (!$published) { error_log('sSeo sitemap generation skipped: superseded.'); }
        return $published;
    }

    /**
     * Admit a generation before resource reads; failures never replace existing XML.
     *
     * @param string $file Server-selected root/site sitemap path, never an HTTP token.
     * @return SitemapGeneration New immutable generation handle.
     * @throws SitemapWriteException On coordination failure; old XML is retained.
     * @since 1.4.0
     */
    public function beginSitemapGeneration(string $file): SitemapGeneration
    {
        try { return $this->sitemapWriter()->begin($file); }
        catch (InvalidArgumentException|DirectoryCreationException|SitemapWriteException $exception) {
            error_log('sSeo sitemap registration failed: ' . ($exception->getPrevious() ?? $exception)->getMessage());
            throw $exception;
        }
    }

    /**
     * Select the owning active site, falling back to the existing default record.
     *
     * Called once to locate the file and again after registration to refresh the
     * payload metadata. A changed target fails rather than publishing to another file.
     *
     * @param int $root Server resource tree root.
     * @return mixed Owning record or null, rejected by destination validation.
     * @since 1.4.0
     */
    protected function sitemapDomain(int $root): mixed
    {
        $domain = sMultisite::whereResource($root)->whereActive(1)->first();
        return empty($domain) ? sMultisite::where('key', 'default')->first() : $domain;
    }

    /**
     * Read operator-only output limits independently of reader traversal budgets.
     *
     * @return mixed Raw partial overrides, validated before serialization/publication.
     * @since 1.4.0
     */
    protected function sitemapWriteLimits(): mixed
    {
        return config('seiger.settings.sSeo.sitemap_write_limits', []);
    }

    /**
     * Bind sitemap publication to the operator-owned CMS roots and directory mode.
     *
     * @return SitemapFileWriter Writer shared by root and multisite generators.
     * @since 1.4.0
     */
    protected function sitemapWriter(): SitemapFileWriter
    {
        return new SitemapFileWriter(EVO_BASE_PATH, EVO_STORAGE_PATH, evo()->getConfig('new_folder_permissions', '0755'));
    }

    /**
     * Validate a generator's fixed destination before querying its resource set.
     *
     * Null selects the root generator only; multisite callers pass a validated
     * stored key or an invalid empty string when the owning record is absent.
     *
     * @param mixed $siteKey Null for root, otherwise one stored site key.
     * @return string Canonical sitemap.xml without creating directories or files.
     * @throws InvalidArgumentException On an invalid site/path.
     * @throws DirectoryCreationException On directory obstruction.
     * @since 1.4.0
     */
    protected function sitemapDestination(mixed $siteKey = null): string
    {
        try {
            $writer = $this->sitemapWriter();
            return $siteKey === null ? $writer->rootDestination() : $writer->siteDestination($siteKey);
        } catch (InvalidArgumentException|DirectoryCreationException $exception) {
            error_log('sSeo sitemap destination failed: ' . ($exception->getPrevious() ?? $exception)->getMessage());
            throw $exception;
        }
    }

    /**
     * Normalize sitemap loc values before writing XML.
     *
     * The domain root is the only extensionless URL that must always keep a trailing slash.
     */
    protected function normalizeSitemapLoc(string $loc): string
    {
        $loc = trim($loc);
        if ($loc === '') {
            return '';
        }

        $path = parse_url($loc, PHP_URL_PATH);
        $query = parse_url($loc, PHP_URL_QUERY);
        $fragment = parse_url($loc, PHP_URL_FRAGMENT);

        if (($path === null || $path === '') && $query === null && $fragment === null) {
            return rtrim($loc, '/') . '/';
        }

        return $loc;
    }

    /**
     * Build an absolute sitemap URL from the current site URL and a package link.
     *
     * Package models can expose either relative paths or absolute URLs. Sitemap generation normalizes
     * absolute URLs to their path first, then prefixes the current domain once.
     *
     * @param string $siteUrl Absolute site URL, optionally including a language prefix.
     * @param string $link Relative or absolute package link.
     * @return string Absolute sitemap URL.
     */
    protected function sitemapLoc(string $siteUrl, string $link): string
    {
        $siteUrl = rtrim($siteUrl, '/');
        $link = trim($link);

        if ($link === '') {
            return $siteUrl;
        }

        $path = parse_url($link, PHP_URL_PATH);
        $query = parse_url($link, PHP_URL_QUERY);
        $fragment = parse_url($link, PHP_URL_FRAGMENT);

        if (is_string($path) && $path !== '') {
            $link = $path;
        }

        $link = '/' . ltrim($link, '/.');

        if (is_string($query) && $query !== '') {
            $link .= '?' . $query;
        }

        if (is_string($fragment) && $fragment !== '') {
            $link .= '#' . $fragment;
        }

        return $siteUrl . $link;
    }

    /**
     * Save authorized resource SEO and return a manager-only Post/Redirect/Get response.
     *
     * Authorizes the requested existing resource using its owning edit permissions
     * before invoking the shared writer. Request data never enables creation mode.
     * Resolve navigation before writing, without trusting Referer/session origins
     * or decoding entities. Return through mgr middleware so it can sync/save the
     * session and attach its cookie; no raw header or process termination occurs.
     *
     * @return RedirectResponse Origin-relative 303, with a safe manager-root fallback.
     * @throws UnprocessableEntityHttpException When resource SEO field/group validation fails.
     * @throws AccessDeniedHttpException When resource editing is not allowed.
     * @throws InvalidArgumentException Before writing if the Core manager directory is invalid.
     */
    public function updateModuleFields()
    {
        $request = request();
        $core = evo();
        $data = $request->input('sseo', []);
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
