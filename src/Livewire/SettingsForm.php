<?php namespace Seiger\sSeo\Livewire;

use EvoUI\Livewire\Form;
use Illuminate\Contracts\View\View;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Livewire\Attributes\Locked;
use Seiger\sSeo\Support\AnalyticsSettingsForm;
use Seiger\sSeo\Support\ManagerAccess;
use Seiger\sSeo\Support\ManagerSettings;
use Seiger\sSeo\Support\SettingsConflictException;
use Seiger\sSeo\Support\SettingsWriteException;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Use Evo UI rendering, field validation and dirty tracking with the sSeo settings writer.
 *
 * @since 2.0.0
 */
class SettingsForm extends Form
{
    #[Locked]
    public string $preset = 'sseo.settings';
    #[Locked]
    public array $versions = [];
    private array $sites = [];
    private ?array $definition = null;

    /** Check access on both mount and hydration. @since 2.0.0 */
    public function boot(): void
    {
        ManagerAccess::requireTab('configure');
    }

    /** Show save errors above Evo UI without marking an unrelated input invalid. @since 2.0.0 */
    public function render(): View
    {
        return view('sSeo::livewire.settings-form', parent::render()->getData());
    }

    /** Keep the writable schema private to this guarded component. @since 2.0.0 */
    protected function rawFormConfig(?string $key = null, mixed $default = null): mixed
    {
        if ($this->preset !== 'sseo.settings') {
            throw new AccessDeniedHttpException();
        }
        if ($this->definition === null) {
            ManagerAccess::requireTab('configure');
            $config = config('sseo.forms.settings', []);
            if (($config['source']['type'] ?? null) !== 'config') {
                throw new AccessDeniedHttpException();
            }
            $this->sites = AnalyticsSettingsForm::sites();
            if ($this->sites !== []) {
                $analytics = AnalyticsSettingsForm::make(config('sseo.forms.analytics', []), $this->sites);
                $fields = [];
                foreach ($analytics['sections'] as $section) {
                    foreach ($section['fields'] as $field) {
                        $field['label'] = $section['label'] . ' · ' . __($field['label']);
                        $fields[] = $field;
                    }
                }
                foreach ($config['sections'] as $index => $section) {
                    if ($section['key'] === 'analytics') {
                        $config['sections'][$index]['fields'] = $fields;
                    }
                }
            }
            $this->definition = $config;
        }
        return $key === null ? $this->definition : data_get($this->definition, $key, $default);
    }

    /** Fill checkboxes and CSV inputs from the same snapshot as the locked versions. @since 2.0.0 */
    protected function fillConfigData(): void
    {
        $this->rawFormConfig();
        $state = (new ManagerSettings())->snapshot(array_column($this->sites, 'key'));
        $this->versions = $state['versions'];
        $this->data = $state['input'];
        foreach (['redirects_enabled', 'generate_sitemap'] as $key) {
            $this->data[$key] = (bool) $this->data[$key];
        }
    }

    /** Authorize before Evo UI validation and lifecycle events. @since 2.0.0 */
    protected function authorizeSave(): void
    {
        ManagerAccess::requireWrite('configure');
        parent::authorizeSave();
    }

    /** Stop the inherited successful-save events if validation or persistence fails. @since 2.0.0 */
    protected function saveConfig(): void
    {
        try {
            (new ManagerSettings())->save($this->data, $this->versions);
            $this->fillConfigData();
        } catch (SettingsConflictException) {
            $this->failSave('settings_conflict');
        } catch (InvalidArgumentException) {
            $this->failSave('settings_invalid_input');
        } catch (SettingsWriteException) {
            $this->failSave('settings_save_failed');
        }
    }

    /** Return a form-level failure through Livewire validation. @since 2.0.0 */
    private function failSave(string $message): never
    {
        throw ValidationException::withMessages(['settings' => __('sSeo::global.' . $message)]);
    }
}
