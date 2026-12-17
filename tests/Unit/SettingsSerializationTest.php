<?php

namespace Seiger\sSeo\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Seiger\sSeo\Controllers\sSeoController;

/**
 * Check that generated settings remain data when the PHP config is loaded.
 *
 * Exercises the controller serializer and reader with inert fixtures in temporary
 * files, without bootstrapping Evolution CMS or changing an installed config.
 *
 * @since 1.4.0
 */
class SettingsSerializationTest extends TestCase
{
    /**
     * Keep interpolation syntax literal in top-level and nested keys and values.
     *
     * @param string $value Inert text used at each string position in the config.
     * @since 1.4.0
     */
    #[DataProvider('literalStrings')]
    public function testStringsRoundTripWithoutInterpolation(string $value): void
    {
        $settings = [
            'paginates_get' => $value,
            'noindex_get' => [$value],
            $value => [
                $value => $value,
            ],
        ];

        $this->assertSame($settings, $this->roundTrip($settings));
    }

    /**
     * Supply ordinary editor text and PHP interpolation/escape boundaries.
     *
     * The markers name no functions and perform no actions when read as data.
     *
     * @return array<string, array{string}>
     * @since 1.4.0
     */
    public static function literalStrings(): array
    {
        return [
            'plain text' => ['page'],
            'empty string' => [''],
            'variable marker' => ['$sseoAuditMarker'],
            'braced marker' => ['{$sseoAuditMarker}'],
            'dollar braced marker' => ['$' . '{sseoAuditMarker}'],
            'one backslash before dollar' => ['\\$sseoAuditMarker'],
            'two backslashes before dollar' => ['\\\\$sseoAuditMarker'],
            'mixed quotes' => ['"literal" \'$sseoAuditMarker\''],
            'line endings and tab' => ["first\r\nsecond\nthird\tend"],
            'literal escape sequences' => ['\r\n\t\$sseoAuditMarker'],
            'trailing backslash' => ['path\\'],
            'unicode and dollar' => ['Поле $sseoAuditMarker — Київ'],
        ];
    }

    /**
     * Preserve the existing scalar and nested-array config contract.
     *
     * @since 1.4.0
     */
    public function testNestedSettingsKeepTheirTypesAndKeys(): void
    {
        $settings = [
            'manage_www' => 1,
            'redirects_enabled' => true,
            'generate_sitemap' => false,
            'nullable' => null,
            'weight' => 0.5,
            'empty' => [],
            'nested' => [
                'list' => [0, -2, false, null, 'Київ'],
                'sparse' => [2 => 'second', 7 => '$sseoAuditMarker'],
                '$sseoAuditMarker' => ['{$sseoAuditMarker}' => '$sseoAuditMarker'],
            ],
        ];

        $this->assertSame($settings, $this->roundTrip($settings));
    }

    /**
     * Write and read only a temporary config using the production serializer.
     *
     * The reader's require sees benign literals only; the file is removed even
     * when serialization, writing, reading, or an assertion fails.
     *
     * @param array<string, mixed> $settings Values to serialize without CMS state.
     * @return array<string, mixed> Settings returned by the controller reader.
     * @since 1.4.0
     */
    private function roundTrip(array $settings): array
    {
        $controller = new sSeoController();
        $path = tempnam(sys_get_temp_dir(), 'sseo-settings-');
        if ($path === false) {
            $this->fail('Cannot create a temporary settings file.');
        }

        try {
            $php = (new ReflectionMethod($controller, 'dumpSettingsPhp'))->invoke($controller, $settings);
            $this->assertIsString($php);
            $this->assertSame(strlen($php), file_put_contents($path, $php));

            $loaded = (new ReflectionMethod($controller, 'loadSettingsArray'))->invoke($controller, $path);
            $this->assertIsArray($loaded);

            return $loaded;
        } finally {
            unlink($path);
        }
    }
}
