<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use Seiger\sSeo\Support\ManagerSettings;
use Seiger\sSeo\Support\SeoTextFileWriter;

/** Exercise the manager save paths in isolation from an installed site. */
final class EvoUiRegressionFlowsContractTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = dirname(__DIR__, 2);
    }

    /** Inspect the serialized settings without replacing a site configuration file. */
    public function test_settings_dump_preserves_scalar_array_and_boolean_types(): void
    {
        $controller = new ManagerSettings();
        $method = new ReflectionMethod($controller, 'dumpSettingsPhp');

        $php = $method->invoke($controller, [
            'meta_tags_mode' => 'replace',
            'manage_www' => 2,
            'redirects_enabled' => 1,
            'generate_sitemap' => 0,
            'noindex_get' => ['page', 'filter'],
            'product_attribute_aliases' => ['sku', 'brand'],
            'strict' => true,
        ]);

        $this->assertStringContainsString('"meta_tags_mode" => "replace"', $php);
        $this->assertStringContainsString('"manage_www" => 2', $php);
        $this->assertStringContainsString('"redirects_enabled" => 1', $php);
        $this->assertStringContainsString('"generate_sitemap" => 0', $php);
        $this->assertStringContainsString('"noindex_get" => [', $php);
        $this->assertStringContainsString('"page"', $php);
        $this->assertStringContainsString('"product_attribute_aliases" => [', $php);
        $this->assertStringContainsString('"brand"', $php);
        $this->assertStringContainsString('"strict" => true', $php);
    }

    /** Write only beneath a fresh temporary directory and remove the fixture afterwards. */
    public function test_robots_editor_writes_only_when_target_directory_is_writable(): void
    {
        $tmp = sys_get_temp_dir() . '/sseo-robots-' . bin2hex(random_bytes(4));
        $target = $tmp . '/nested/robots.txt';

        try {
            mkdir($tmp, 0700);
            $writer = new SeoTextFileWriter();
            $state = $writer->snapshot($tmp, 'robots.txt', 'nested');
            $writer->writeIfVersion($tmp, 'robots.txt', "User-agent: *\nAllow: /\n", $state['version'], 'nested');
            $this->assertFileExists($target);
            $this->assertSame("User-agent: *\nAllow: /\n", file_get_contents($target));
        } finally {
            if (is_file($target)) {
                unlink($target);
            }
            if (is_file($target . '.lock')) {
                unlink($target . '.lock');
            }
            if (is_dir(dirname($target))) {
                rmdir(dirname($target));
            }
            if (is_dir($tmp)) {
                rmdir($tmp);
            }
        }
    }

    public function test_evo_ui_crud_settings_resource_regression_contracts_are_covered(): void
    {
        $redirects = $this->read('src/Tables/RedirectsTableData.php');
        $controller = $this->read('src/Controllers/sSeoController.php');
        $seo = $this->read('src/sSeo.php');
        $templates = $this->read('src/Livewire/MetaTemplatesEditor.php');
        $robots = $this->read('src/Livewire/RobotsEditor.php');

        $this->assertStringContainsString('public function saveModal(array $data, ?int $redirectId = null', $redirects);
        $this->assertStringContainsString("whereIn('site_key', [\$siteKey, 'all'])", $redirects);
        $this->assertStringContainsString('ValidationException::withMessages', $redirects);
        $this->assertStringContainsString('public function deleteRow(int $redirectId)', $redirects);
        $this->assertSame(2, substr_count($redirects, "evo()->clearCache('full');"));

        $settings = $this->read('src/Support/ManagerSettings.php');
        $this->assertStringContainsString('(new ManagerSettings())->save(', $controller);
        $this->assertStringContainsString('ConfigureSettings::validate(', $settings);
        $this->assertStringContainsString('AnalyticsSettings::validate(', $settings);
        $this->assertStringContainsString('SettingsFormState::check(', $settings);
        $this->assertStringContainsString('ManagerTemplates::save(', $templates);
        $this->assertStringContainsString('RobotsFiles::save(', $robots);
        $this->assertStringNotContainsString('file_put_contents(', $robots);
        $this->assertStringContainsString('ResourceSeoPayload::validate(', $seo);
        $this->assertStringContainsString('->transaction(', $seo);
        $this->assertStringContainsString('!$item->save()', $seo);
    }

    private function read(string $path): string
    {
        $absolute = $this->root . '/' . $path;

        $this->assertFileExists($absolute);

        return (string) file_get_contents($absolute);
    }
}
