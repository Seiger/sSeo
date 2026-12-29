<?php namespace Seiger\sSeo\Livewire;

use InvalidArgumentException;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Seiger\sSeo\Support\ManagerAccess;
use Seiger\sSeo\Support\ManagerTemplates;
use Seiger\sSeo\Support\SettingsConflictException;

/** Keep the template schema on the server and expose only text for editing. @since 2.0.0 */
class MetaTemplatesEditor extends Component
{
    #[Locked]
    public array $versions = [];
    public array $values = [];
    public bool $saved = false;

    /** Check current template permissions on each request. @since 2.0.0 */
    public function boot(): void
    {
        ManagerAccess::requireTab('templates');
    }

    /** Read values and versions together. @since 2.0.0 */
    public function mount(): void
    {
        $this->loadValues();
    }

    /** Refresh the version baseline only after a successful save. @since 2.0.0 */
    private function loadValues(): void
    {
        $state = ManagerTemplates::snapshot();
        $this->values = $state['input'];
        $this->versions = $state['versions'];
    }

    /** Preserve invalid or conflicting drafts and notify sSeo listeners only on success. @since 2.0.0 */
    public function save(): void
    {
        $this->resetErrorBag();
        $this->saved = false;
        try {
            ManagerTemplates::save($this->values, $this->versions);
            $this->loadValues();
        } catch (InvalidArgumentException) {
            $this->addError('templates', __('sSeo::global.templates_invalid'));
            return;
        } catch (SettingsConflictException) {
            $this->addError('templates', __('sSeo::global.templates_conflict'));
            return;
        }

        $this->saved = true;
        $this->dispatch('sSeo.TemplatesSaved');
    }

    /** Render server-owned field keys and labels. @since 2.0.0 */
    public function render()
    {
        return view('sSeo::livewire.meta-templates-editor', ['sections' => $this->templateSections()]);
    }

    protected function templateSections(): array
    {
        $sections = [$this->resourceSection('document', 'sSeo::global.type_a_document', 'file-text')];

        if ($this->evoConfig('check_sCommerce', false)) {
            $sections[] = $this->resourceSection('prodcat', 'sSeo::global.type_a_prodcat', 'store');
            $sections[] = $this->resourceSection('product', 'sSeo::global.type_a_product', 'shopping-bag', $this->productPlaceholders());
        }

        return $sections;
    }

    protected function resourceSection(string $type, string $label, string $icon, string $placeholderMore = ''): array
    {
        return [
            'key' => $type,
            'label' => $label,
            'icon' => $icon,
            'placeholder_more' => $placeholderMore,
            'fields' => $this->templateFields($type),
        ];
    }

    protected function templateFields(string $type): array
    {
        $fields = [];

        foreach ($this->langs() as $lang) {
            $fields[] = $this->field($type, $lang, 'meta_title', 'sSeo::global.meta_title', 'sSeo::global.meta_title_help', '[*pagetitle*] - [(site_name)]');
            $fields[] = $this->field($type, $lang, 'meta_description', 'sSeo::global.meta_description', 'sSeo::global.meta_description_help', '[*pagetitle*] - [(site_name)]');
            $fields[] = $this->field($type, $lang, 'meta_keywords', 'sSeo::global.meta_keywords', 'sSeo::global.meta_keywords_help', '[*pagetitle*], [*longtitle*]');
        }

        return $fields;
    }

    protected function field(string $type, string $lang, string $name, string $label, string $help, string $default): array
    {
        $key = 'sseo_' . $name . '_' . $type . '_' . $lang;

        return [
            'key' => $key,
            'lang' => $lang,
            'label' => $label,
            'help' => $help,
            'hint' => $default,
        ];
    }

    /** Use the same configured languages as the writer. @since 2.0.0 */
    protected function langs(): array
    {
        return ManagerTemplates::languages();
    }

    protected function productPlaceholders(): string
    {
        $placeholders = ['[*sku*]', '[*rating*]', '[*price*]'];
        $aliases = config('seiger.settings.sSeo.product_attribute_aliases', []);

        if (is_string($aliases)) {
            $aliases = array_map('trim', explode(',', $aliases));
        }

        foreach ((array) $aliases as $alias) {
            $alias = trim((string) $alias);
            if ($alias !== '') {
                $placeholders[] = '[*' . $alias . '*]';
            }
        }

        return ', ' . implode(', ', array_values(array_unique($placeholders)));
    }

    protected function evoConfig(string $key, mixed $default = null): mixed
    {
        if (!function_exists('evo')) {
            return $default;
        }

        try {
            return evo()->getConfig($key, $default);
        } catch (\Throwable) {
            return $default;
        }
    }
}
