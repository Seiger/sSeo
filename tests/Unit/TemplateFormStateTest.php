<?php

namespace Seiger\sSeo\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Seiger\sSeo\Support\SettingsConflictException;
use Seiger\sSeo\Support\SettingsFormState as State;
use Seiger\sSeo\Support\TemplateSettings;

if (!defined('EVO_SANITIZE_SEED')) { define('EVO_SANITIZE_SEED', '__sseo_fixture_seed__'); }

/** Exercise shared per-key form state with literal templates, browser newlines and nullable DB rows. @since 1.4.0 */
class TemplateFormStateTest extends TestCase
{
    private const KEY = 'sseo_meta_title_document_base';

    /** Preserve explicit empty/null text while missing rows alone receive the existing field defaults. @since 1.4.0 */
    public function testDefaultsAndNullPresence(): void
    {
        $keys = TemplateSettings::keys(['base', 'pt_BR'], true); $defaults = TemplateSettings::defaults($keys);
        self::assertCount(18, $defaults);
        self::assertSame('[*pagetitle*], [*longtitle*]', $defaults['sseo_meta_keywords_product_pt_BR']);
        $missing = State::capture('templates', [], $defaults, [self::KEY]);
        $null = State::capture('templates', [self::KEY => null], $defaults, [self::KEY]);
        $empty = State::capture('templates', [self::KEY => ''], $defaults, [self::KEY]);
        self::assertSame('[*pagetitle*] - [(site_name)]', $missing['input'][self::KEY]);
        self::assertSame('', $null['input'][self::KEY]); self::assertSame('', $empty['input'][self::KEY]);
        self::assertNotSame($missing['versions'], $null['versions']); self::assertNotSame($null['versions'], $empty['versions']);
        self::assertSame([], State::changes('templates', [self::KEY => ''], $null['versions']));
    }

    /** Browser newline conversion and Core seed removal are comparison-only; changed save spelling is retained. @since 1.4.0 */
    public function testNormalizationAndExactDraft(): void
    {
        $saved = "\n[*pagetitle*]\r\n[[NeverRun]]\rКиїв 🦅";
        $form = State::capture('templates', [self::KEY => $saved], [], [self::KEY]);
        self::assertSame([], State::changes('templates', [self::KEY => EVO_SANITIZE_SEED . str_replace(["\r\n", "\r"], "\n", $saved)], $form['versions']));
        $draft = "\r\nДопис </textarea> &amp; [[NeverRun]]\r\n";
        self::assertSame([self::KEY => $draft], State::changes('templates', [self::KEY => $draft], $form['versions']));
        self::assertSame([self::KEY => $draft], State::draft('templates', [self::KEY => $draft], $form['versions']));
        $restored = State::restore('templates', $form, [self::KEY => $draft, 'sseo_pro' => '0']);
        self::assertSame($draft, $restored['input'][self::KEY]); self::assertSame($saved, $restored['different'][self::KEY]);
        self::assertSame($form['versions'], $restored['versions']);
    }

    /** NUL maps to the browser's replacement character for display/intent while raw storage stays version-bound. @since 1.4.0 */
    public function testNulControlDoesNotManufactureAnEdit(): void
    {
        $raw = "Left\0Right"; $shown = "Left\u{FFFD}Right";
        $form = State::capture('templates', [self::KEY => $raw], [], [self::KEY]);
        self::assertSame($shown, $form['input'][self::KEY]);
        self::assertSame([], State::changes('templates', [self::KEY => $shown], $form['versions']));
        self::assertSame([], State::draft('templates', [self::KEY => $shown], $form['versions']));
        $this->expectException(SettingsConflictException::class);
        State::check('templates', [self::KEY => $shown], [self::KEY => 'Edited'], $form['versions']);
    }

    /** Bind state to the exact template key/editor even when text is identical. @since 1.4.0 */
    #[DataProvider('wrongBindings')]
    public function testWrongBindingConflicts(string $editor, string $key): void
    {
        $raw = [$key => 'same'];
        $form = State::capture($editor, $raw, [], [$key]);
        $versions = [self::KEY => $form['versions'][$key]];
        $this->expectException(SettingsConflictException::class);
        State::check('templates', [self::KEY => 'same'], [self::KEY => 'edit'], $versions);
    }

    /** @return array<string,array{string,string}> Template sibling/locale and another editor cannot supply this baseline. @since 1.4.0 */
    public static function wrongBindings(): array
    {
        return ['sibling' => ['templates', 'sseo_meta_description_document_base'], 'locale' => ['templates', 'sseo_meta_title_document_uk'],
            'type' => ['templates', 'sseo_meta_title_product_base'], 'editor' => ['analytics', 'gtm_container_id']];
    }
}
