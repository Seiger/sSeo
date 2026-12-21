<?php

namespace Seiger\sSeo\Tests\Unit;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Seiger\sSeo\Support\TemplateSettings;

/**
 * Check the exact global-template schema without CMS, SQL or template execution.
 *
 * @since 1.4.0
 */
class TemplateSettingsTest extends TestCase
{
    /**
     * Match the actual editor names and add commerce only when enabled.
     *
     * @since 1.4.0
     */
    public function testKeysMatchTheEditorAndEnabledModules(): void
    {
        $document = TemplateSettings::keys(['base'], false);
        $this->assertSame(['sseo_meta_title_document_base', 'sseo_meta_description_document_base', 'sseo_meta_keywords_document_base'], $document);
        $editor = new class extends \Seiger\sSeo\Livewire\MetaTemplatesEditor {
            /** Build the same commerce editor without loading the CMS. @since 2.0.0 */
            public function names(): array
            {
                return array_column(array_merge(...array_column($this->templateSections(), 'fields')), 'key');
            }

            protected function evoConfig(string $key, mixed $default = null): mixed { return $key === 'check_sCommerce'; }
            protected function productPlaceholders(): string { return ''; }
            protected function langs(): array { return ['base']; }
        };
        $names = $editor->names();
        $all = TemplateSettings::keys(['base'], true);
        sort($names);
        sort($all);
        $this->assertSame($names, $all);
        $this->assertCount(9, $all);
        $this->assertCount(18, TemplateSettings::keys(['uk', 'en'], true));
    }

    /**
     * Configured locale identifiers stay bounded by the CMS setting-name schema.
     *
     * @since 1.4.0
     */
    public function testConfiguredLanguagesAreNormalizedAndBounded(): void
    {
        $this->assertSame(['uk', 'en-US', 'pt_BR', 'base'], TemplateSettings::languages([
            ' uk ', 'en-US', 'pt_BR', 'base', 'uk', '', null, ['en'], 42, 'en.bad', 'bad key', str_repeat('a', 20),
        ]));
        $this->assertSame([], TemplateSettings::keys(['bad key', []], true));
        foreach (TemplateSettings::keys([str_repeat('a', 19)], true) as $key) {
            $this->assertLessThanOrEqual(50, strlen($key));
        }
    }

    /**
     * Partial updates, explicit clearing and inert template syntax remain literal.
     *
     * @since 1.4.0
     */
    public function testAcceptedValuesRemainLiteral(): void
    {
        $values = ['sseo_meta_title_document_base' => '', 'sseo_meta_description_document_base' => '0',
            'sseo_meta_keywords_document_base' => "[*pagetitle*] [(site_name)] [[NeverRun]] {{chunk}} <?php literal ?>\nКиїв 🦅"];
        $this->assertSame($values, TemplateSettings::validate(['_token' => 'fixture'] + $values, TemplateSettings::keys(['base'], false)));
        $partial = ['sseo_meta_title_document_base' => 'One field'];
        $this->assertSame($partial, TemplateSettings::validate($partial, TemplateSettings::keys(['base'], false)));
    }

    /**
     * Reject any unknown key or nonstring value before returning a write batch.
     *
     * @param array $payload Hostile or empty POST.
     * @since 1.4.0
     */
    #[DataProvider('invalidPayloads')]
    public function testInvalidPayloadsRejectTheWholeBatch(array $payload): void
    {
        $this->expectException(InvalidArgumentException::class);
        TemplateSettings::validate($payload, TemplateSettings::keys(['base'], false));
    }

    /**
     * Include feature switches, unsupported entities/locales and mixed submissions.
     *
     * @return array<string, array{array}> Invalid batches.
     * @since 1.4.0
     */
    public static function invalidPayloads(): array
    {
        $key = 'sseo_meta_title_document_base';
        $cases = [
            'empty' => [], 'CSRF only' => ['_token' => 'fixture'], 'feature flag' => ['sseo_pro' => '1'],
            'unknown prefix' => ['sseo_unknown' => 'value'], 'other setting' => ['site_name' => 'changed'],
            'unknown locale' => ['sseo_meta_title_document_zz' => 'value'],
            'unknown field' => ['sseo_meta_og_title_document_base' => 'value'],
            'article outside editor' => ['sseo_meta_title_article_base' => 'value'],
            'disabled commerce' => ['sseo_meta_title_product_base' => 'value'],
            'key suffix' => ['sseo_meta_title_document_base_extra' => 'value'],
            'valid followed by bad' => [$key => 'valid', 'sseo_pro' => '1'],
            'method override' => [$key => 'valid', '_method' => 'POST'],
            'integer key' => [42 => 'value'],
        ];
        foreach ([null, true, false, 42, 3.14, ['value'], (object)['value' => 1], "bad\xffUTF8"] as $index => $value) {
            $cases['invalid value ' . $index] = [$key => $value];
        }
        return array_map(static fn (array $payload): array => [$payload], $cases);
    }
}
