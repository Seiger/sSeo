#!/usr/bin/env php
<?php

declare(strict_types=1);

$root = dirname(__DIR__);

$checks = [];

try {
    foreach ([
        '/config/module/tabs.php',
        '/config/redirects/table.php',
        '/config/settings/form.php',
        '/config/analytics/form.php',
        '/views/module/shell.blade.php',
        '/views/livewire/module-panel.blade.php',
        '/views/livewire/robots-editor.blade.php',
        '/views/livewire/meta-templates-editor.blade.php',
        '/views/livewire/settings-form.blade.php',
        '/src/Livewire/SettingsForm.php',
    ] as $path) {
        assertFile($root . $path, 'sSeo evo-ui migration file exists');
    }

    $provider = readText($root . '/src/sSeoServiceProvider.php');
    $plugin = readText($root . '/plugins/sSeoPlugin.php');
    $controller = readText($root . '/src/Controllers/sSeoController.php');
    $redirectsConfig = readText($root . '/config/redirects/table.php');
    $shell = readText($root . '/views/module/shell.blade.php');
    $panel = readText($root . '/views/livewire/module-panel.blade.php');
    $dashboard = readText($root . '/views/module/dashboard.blade.php');
    $robotsEditor = readText($root . '/src/Livewire/RobotsEditor.php');
    $robotsEditorView = readText($root . '/views/livewire/robots-editor.blade.php');
    $resourceFields = readText($root . '/views/partials/fieldsBlock.blade.php');

    foreach ([
        ['provider registers module panel', "Livewire::component('sseo.module-panel'", $provider],
        ['provider registers robots editor', "Livewire::component('sseo.robots-editor'", $provider],
        ['provider registers meta templates editor', "Livewire::component('sseo.meta-templates-editor'", $provider],
        ['provider registers guarded settings form', "Livewire::component('sseo.settings-form'", $provider],
        ['provider registers settings form preset', "config/settings/form.php', 'sseo.forms.settings'", $provider],
        ['provider registers analytics form preset', "config/analytics/form.php', 'sseo.forms.analytics'", $provider],
        ['provider registers sSeo server protocol form field', "registerFormField('sseo-server-protocol'", $provider],
        ['manager menu points at evo-ui module route', "sSeo::route('sSeo.module')", $plugin],
        ['manager menu renders Blade Icons Tabler icon', 'svg($icon)', $plugin],
        ['manager menu uses standard Evolution module icon wrapper', '<span class="menu-module-icon" aria-hidden="true">', $plugin],
        ['manager menu limits Blade Icons rendering to Tabler icons', "str_starts_with(\$icon, 'tabler-')", $plugin],
        ['manager menu uses full-size native Tabler SEO icon', "'module_icon' => 'tabler-world-search'", readText($root . '/lang/uk/global.php')],
        ['legacy dashboard route redirects to canonical module URL', "return \$this->moduleTabRedirect('dashboard');", $controller],
        ['legacy redirects route redirects to canonical module URL', "return \$this->moduleTabRedirect('redirects');", $controller],
        ['legacy redirects AJAX create route removed', "name('aredirect')", readText($root . '/src/Http/routes.php'), false],
        ['legacy redirects AJAX delete route removed', "name('dredirect')", readText($root . '/src/Http/routes.php'), false],
        ['legacy redirects AJAX controller method removed', 'public function addRedirect()', $controller, false],
        ['legacy redirects row partial render removed', 'partials.redirects.tableRow', $controller, false],
        ['legacy robots route redirects to canonical module URL', "return \$this->moduleTabRedirect('robots');", $controller],
        ['legacy analytics route redirects to Configuration', "return \$this->moduleTabRedirect('configure');", $controller],
        ['legacy configure route redirects to canonical module URL', "return \$this->moduleTabRedirect('configure');", $controller],
        ['legacy templates route redirects to canonical module URL', "return \$this->moduleTabRedirect('templates');", $controller],
        ['module shell loads evo-ui assets', "@include('evo::partials.assets')", $shell],
        ['module shell does not load sSeo scoped module stylesheet', "asset('assets/modules/sseo/module.css')", $shell, false],
        ['provider does not publish sSeo scoped module stylesheet', "public_path('assets/modules/sseo/module.css')", $provider, false],
        ['publish command prunes old sSeo module stylesheet', "public_path('assets/modules/sseo/module.css')", readText($root . '/src/Console/PublishAssets.php')],
        ['resource SEO fields avoid global evo-ui assets', "@include('evo::partials.assets')", $resourceFields, false],
        ['resource SEO fields expose compact manager form marker', 'data-sseo-resource-fields', $resourceFields],
        ['module shell mounts sSeo panel', '<livewire:sseo.module-panel', $shell],
        ['module panel renders redirects table', '<x-evo::table.livewire', $panel],
        ['redirect modal includes field help metadata', "'help' => 'sSeo::global.old_url_help'", $redirectsConfig],
        ['redirect modal includes field hints', "'hint' => 'sSeo::global.old_url_hint'", $redirectsConfig],
        ['redirect modal includes warning notice', "'body' => 'sSeo::global.message_for_large_number_redirects'", $redirectsConfig],
        ['module panel renders evo-ui forms', '<livewire:sseo.settings-form', $panel],
        ['module panel renders robots editor', '<livewire:sseo.robots-editor', $panel],
        ['module panel renders templates editor', '<livewire:sseo.meta-templates-editor', $panel],
        ['module panel renders dashboard partial', "sSeo::module.dashboard", $panel],
        ['dashboard uses shared evo-ui dashboard primitive', '<x-evo::dashboard', $dashboard],
        ['dashboard declares half-width sitemap card span', "'span' => 6", $dashboard],
        ['dashboard renders recent activity block', 'data-sseo-dashboard-activity', $dashboard],
        ['dashboard activity uses runtime controller context', "'activity' => \$this->dashboardActivity(\$sitemaps)", $controller],
        ['robots editor initializes CodeMirror', "editor: 'Codemirror'", $robotsEditor],
        ['robots editor falls back to bundled CodeMirror assets', '/assets/plugins/codemirror/', $robotsEditor],
        ['robots editor initializes CodeMirror from Alpine lifecycle', 'loadCodeMirrorAssets()', $robotsEditorView],
        ['robots editor uses shared evo-ui code editor field styling', 'evo-ui-code-editor-field', $robotsEditorView],
        ['robots editor uses named textarea for manager editor', 'name="{{ $editorId }}"', $robotsEditorView],
        ['robots editor renders initial file content before CodeMirror mount', "{{ \$contents[\$index] ?? '' }}</textarea>", $robotsEditorView],
        ['robots editor refreshes stale CodeMirror registry entries', 'delete window.myCodeMirrors[key]', $robotsEditorView],
        ['robots editor syncs CodeMirror before save', 'window.myCodeMirrors', $robotsEditorView],
    ] as $check) {
        [$label, $needle, $haystack] = $check;
        $expected = $check[3] ?? true;
        $checks[] = [$label, str_contains($haystack, $needle) === $expected];
    }

    foreach ([
        "css/tailwind.css",
        "css/tailwind.min.css",
        "css/tailwind.config.js",
        "css/theme.css",
        "js/main.js",
        "js/tooltip.js",
    ] as $legacyAsset) {
        $checks[] = ['legacy manager asset is not published: ' . $legacyAsset, !str_contains($provider, $legacyAsset)];
        $checks[] = ['legacy manager source asset is removed: ' . $legacyAsset, !is_file($root . '/' . $legacyAsset)];
    }

    $checks[] = ['legacy redirects row partial is removed', !is_file($root . '/views/partials/redirects/tableRow.blade.php')];
    $checks[] = ['sSeo manager module stylesheet source is removed', !is_file($root . '/css/module.css')];
} catch (Throwable $exception) {
    fwrite(STDERR, 'sSeo package smoke failed: ' . $exception->getMessage() . PHP_EOL);
    exit(1);
}

$failed = array_values(array_filter($checks, static fn (array $check): bool => !$check[1]));

foreach ($checks as [$label, $passed]) {
    echo ($passed ? '[OK] ' : '[FAIL] ') . $label . PHP_EOL;
}

if ($failed !== []) {
    exit(1);
}

echo 'sSeo package smoke OK' . PHP_EOL;

function assertFile(string $path, string $label): void
{
    if (!is_file($path)) {
        throw new RuntimeException($label . ': ' . $path);
    }
}

function readText(string $path): string
{
    assertFile($path, 'file exists');

    return (string) file_get_contents($path);
}
