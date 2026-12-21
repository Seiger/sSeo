<?php namespace Seiger\sSeo\Livewire;

use EvoUI\Support\RichTextEditor;
use InvalidArgumentException;
use Livewire\Component;
use Livewire\Attributes\Locked;
use Seiger\sSeo\Support\DirectoryCreationException;
use Seiger\sSeo\Support\ManagerAccess;
use Seiger\sSeo\Support\RobotsFiles;
use Seiger\sSeo\Support\SeoTextConflictException;
use Seiger\sSeo\Support\SeoTextWriteException;

/** Edit robots text without accepting file paths from Livewire state. @since 2.0.0 */
class RobotsEditor extends Component
{
    #[Locked]
    public array $files = [];
    #[Locked]
    public array $versions = [];
    public array $contents = [];
    public bool $saved = false;
    public bool $dirty = false;

    /** Check access on mount and every Livewire update. @since 2.0.0 */
    public function boot(): void
    {
        ManagerAccess::requireTab('robots');
    }

    /** Load the initial file versions. @since 2.0.0 */
    public function mount(): void
    {
        $this->loadFiles();
    }

    /** Keep only display metadata and versions in locked state. @since 2.0.0 */
    private function loadFiles(): void
    {
        $snapshots = RobotsFiles::snapshot();
        $this->files = $this->contents = $this->versions = [];
        foreach ($snapshots as $field => $file) {
            $this->files[$field] = ['label' => $file['label'], 'editor_id' => $file['editor_id']];
            $this->contents[$field] = $file['content'];
            $this->versions[$field] = $file['version'];
        }
    }

    /** Preserve the draft on failure and dispatch success only after publication. @since 2.0.0 */
    public function save(): void
    {
        $this->resetErrorBag();
        $this->saved = false;
        try {
            RobotsFiles::save($this->contents, $this->versions);
            $this->loadFiles();
        } catch (SeoTextConflictException) {
            $this->addError('robots', __('sSeo::global.seo_file_conflict'));
            return;
        } catch (InvalidArgumentException) {
            $this->addError('robots', __('sSeo::global.seo_file_invalid_input'));
            return;
        } catch (DirectoryCreationException|SeoTextWriteException) {
            $this->addError('robots', __('sSeo::global.seo_file_write_failed'));
            return;
        }
        $this->saved = true;
        $this->dirty = false;
        $this->dispatch('evo-ui:form.saved', preset: 'sseo.robots');
        $this->dispatch('sseo:robots.saved');
    }

    /** Mark the editor dirty when text changes. @since 2.0.0 */
    public function updatedContents(mixed $value = null, ?string $key = null): void
    {
        $this->saved = false;
        $this->dirty = true;
    }

    public function render()
    {
        return view('sSeo::livewire.robots-editor', [
            'editorHtml' => $this->editorHtml(),
            'legacyCodeMirrorBaseUrl' => $this->legacyCodeMirrorBaseUrl(),
        ]);
    }

    protected function editorHtml(): string
    {
        $ids = collect($this->files)
            ->pluck('editor_id')
            ->filter()
            ->values()
            ->all();

        if ($ids === [] || !function_exists('evo')) {
            return '';
        }

        try {
            $html = RichTextEditor::html(
                ids: $ids,
                height: '560px',
                editor: 'Codemirror',
                options: [],
                contentType: 'htmlmixed',
            );

            return trim($html) !== '' ? $html : $this->legacyCodeMirrorHtml($ids);
        } catch (\Throwable) {
            return $this->legacyCodeMirrorHtml($ids);
        }
    }

    protected function legacyCodeMirrorHtml(array $ids): string
    {
        $baseUrl = $this->legacyCodeMirrorBaseUrl();
        $elements = json_encode(array_values($ids), JSON_UNESCAPED_SLASHES);

        if ($elements === false) {
            return '';
        }

        return <<<HTML
<link rel="stylesheet" href="{$baseUrl}cm/lib/codemirror.css">
<link rel="stylesheet" href="{$baseUrl}cm/addon.css">
<link rel="stylesheet" href="{$baseUrl}cm/theme/default.css">
<link rel="stylesheet" href="{$baseUrl}cm/theme/one-dark.css">
<script src="{$baseUrl}cm/lib/codemirror-compressed.js"></script>
<script src="{$baseUrl}cm/mode/xml-compressed.js"></script>
<script src="{$baseUrl}cm/mode/javascript-compressed.js"></script>
<script src="{$baseUrl}cm/mode/css-compressed.js"></script>
<script src="{$baseUrl}cm/mode/htmlmixed-compressed.js"></script>
<script src="{$baseUrl}cm/addon-compressed.js"></script>
<script>
    (() => {
        const elements = {$elements};
        const init = () => {
            if (!window.CodeMirror) {
                return;
            }

            window.myCodeMirrors = window.myCodeMirrors || {};

            elements.forEach((id) => {
                const textarea = document.getElementById(id) || document.getElementsByName(id)[0];

                if (!textarea || window.myCodeMirrors[id]) {
                    return;
                }

                window.myCodeMirrors[id] = window.CodeMirror.fromTextArea(textarea, {
                    mode: 'htmlmixed',
                    theme: document.documentElement.dataset.themeMode === 'dark' ? 'one-dark' : 'default',
                    lineNumbers: true,
                    lineWrapping: true,
                    matchBrackets: true,
                    indentUnit: 4,
                    tabSize: 4,
                    viewportMargin: Infinity,
                });

                window.myCodeMirrors[id].setSize('100%', '560px');
            });
        };

        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', init, { once: true });
        } else {
            init();
        }

        document.addEventListener('livewire:navigated', init);
    })();
</script>
HTML;
    }

    protected function legacyCodeMirrorBaseUrl(): string
    {
        return rtrim((defined('EVO_SITE_URL') ? EVO_SITE_URL : '/'), '/') . '/assets/plugins/codemirror/';
    }

}
