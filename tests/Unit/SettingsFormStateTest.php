<?php

namespace Seiger\sSeo\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Seiger\sSeo\Support\ConfigureSettings;
use Seiger\sSeo\Support\AnalyticsSettings;
use Seiger\sSeo\Support\SettingsFormState as State;
use Seiger\sSeo\Support\SettingsConflictException;

/** Compare raw per-key baselines and normalized user intent without filesystem or application I/O. @since 1.4.0 */
class SettingsFormStateTest extends TestCase
{
    /** Native flags, lists and case/deduplicated tracking IDs retain no-op semantics. @since 1.4.0 */
    #[DataProvider('normalizedInputs')]
    public function testNormalizedIntent(string $editor, array $saved, array $input): void
    {
        $snapshot = State::capture($editor, $saved, [], array_keys($saved));
        $updates = $editor === 'configure' ? ConfigureSettings::validate($input) : AnalyticsSettings::validate($input)['updates'];
        self::assertSame([], State::changes($editor, $updates, $snapshot['versions']));
        self::assertSame([], State::draft($editor, $input, $snapshot['versions']));
    }

    /** @return iterable<string,array{string,array,array}> Canonical equality across native/form spellings. @since 1.4.0 */
    public static function normalizedInputs(): iterable
    {
        yield 'flags' => ['configure', ['redirects_enabled' => false, 'manage_www' => 2], ['redirects_enabled' => '0', 'manage_www' => '2']];
        yield 'list' => ['configure', ['noindex_get' => ['search', '0']], ['noindex_get' => ' search, 0,search ']];
        yield 'empty' => ['configure', ['noindex_get' => ['']], ['noindex_get' => ' , ']];
        yield 'IDs' => ['analytics', ['gtm_container_id' => 'gtm-a, GTM-A', 'ga4_measurement_id' => 'G-B'], ['gtm_container_id' => 'GTM-A', 'ga4_measurement_id' => 'g-b, G-B']];
    }

    /** Missing/default values differ from later explicit storage, but only user-edited keys conflict. @since 1.4.0 */
    public function testPresenceAndTypeAreBoundToEachKey(): void
    {
        $base = State::capture('configure', [], ['redirects_enabled' => 1, 'paginates_get' => 'page'], ['redirects_enabled', 'paginates_get']);
        self::assertSame([], State::changes('configure', ['redirects_enabled' => 1], $base['versions']));
        State::check('configure', ['redirects_enabled' => true], [], $base['versions']);
        $this->expectException(SettingsConflictException::class);
        State::check('configure', ['redirects_enabled' => 1], ['redirects_enabled' => 0], $base['versions']);
    }

    /** Invalid legacy ID text cannot make a user's repair disappear as a no-op. @since 1.4.0 */
    public function testRepairOfInvalidLegacyIds(): void
    {
        $form = State::capture('analytics', ['gtm_container_id' => 'GTM-A, bad'], [], ['gtm_container_id']);
        self::assertSame(['gtm_container_id' => 'GTM-A'], State::changes('analytics', ['gtm_container_id' => 'GTM-A'], $form['versions']));
    }

    /** Missing, malformed, wrong-key and wrong-editor baselines cannot authorize an edited key. @since 1.4.0 */
    #[DataProvider('badVersions')]
    public function testInvalidBaseline(mixed $versions): void
    {
        $this->expectException(SettingsConflictException::class);
        $changed = State::changes('configure', ['paginates_get' => 'Changed'], $versions);
        State::check('configure', ['paginates_get' => 'page'], $changed, $versions);
    }

    /** @return iterable<string,array{mixed}> Exact token structure and editor/key binding. @since 1.4.0 */
    public static function badVersions(): iterable
    {
        foreach ([null, '', [], ['paginates_get' => []], ['paginates_get' => 'sseo-settings-v1:' . str_repeat('0', 64)],
            ['paginates_get' => "\n" . 'sseo-settings-v1:' . str_repeat('0', 64) . ':' . str_repeat('0', 64)]] as $n => $value) { yield (string)$n => [$value]; }
        $wrong = State::capture('analytics', ['gtm_container_id' => 'GTM-A'], [], ['gtm_container_id'])['versions']['gtm_container_id'];
        yield 'wrong binding' => [['paginates_get' => $wrong]];
    }

    /** Only intended drafts survive conflict; unrelated old fields refresh and foreign keys are ignored. @since 1.4.0 */
    public function testDraftIntentAndFreshRestoration(): void
    {
        $saved = ['paginates_get' => 'page', 'noindex_get' => ['search'], 'redirects_enabled' => 1];
        $old = State::capture('configure', $saved, [], array_keys($saved));
        $input = ['paginates_get' => 'NewPage', 'noindex_get' => 'search', 'redirects_enabled' => false];
        $draft = State::draft('configure', $input, $old['versions']);
        self::assertSame(['paginates_get' => 'NewPage', 'redirects_enabled' => false], $draft);
        $fresh = State::capture('configure', array_replace($saved, ['noindex_get' => ['new'], 'paginates_get' => 'Concurrent']), [], array_keys($saved));
        $restored = State::restore('configure', $fresh, $draft + ['unknown' => ['poison']]);
        self::assertSame(['paginates_get' => 'NewPage', 'noindex_get' => 'new', 'redirects_enabled' => '0'], $restored['input']);
        self::assertSame(['paginates_get' => 'Concurrent', 'redirects_enabled' => '1'], $restored['different']);
        self::assertSame($fresh['versions'], $restored['versions']);
        self::assertSame($input, State::draft('configure', $input, null));
        self::assertSame([], State::changes('configure', ['paginates_get' => 'page'], $old['versions'] + ['unknown' => []]));
    }

    /** Stored objects never invoke serialize or string-coercion callbacks while fingerprinting. @since 1.4.0 */
    public function testUnsupportedStoredValueHasNoCallbacks(): void
    {
        $poison = new class {
            /** Any object serialization would violate the primitive-only baseline. @since 1.4.0 */
            public function __serialize(): array { throw new \LogicException('Must not serialize'); }
        };
        $base = State::capture('configure', ['paginates_get' => 'page'], [], ['paginates_get']);
        $this->expectException(SettingsConflictException::class);
        State::check('configure', ['paginates_get' => $poison], ['paginates_get' => 'New'], $base['versions']);
    }
}
