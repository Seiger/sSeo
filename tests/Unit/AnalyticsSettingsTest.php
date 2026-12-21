<?php

namespace Seiger\sSeo\Tests\Unit;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Seiger\sSeo\Support\AnalyticsSettings;

/** Check Analytics POST types, registered field names and ID parsing without CMS or storage. @since 1.4.0 */
class AnalyticsSettingsTest extends TestCase
{
    /** Valid forms normalize IDs while omitted fields and original text remain explicit. @since 1.4.0 */
    #[DataProvider('validBodies')]
    public function testValidPartialBody(array $body, array $sites, array $updates): void
    {
        $result = AnalyticsSettings::validate($body, $sites);
        self::assertSame($updates, $result['updates']); self::assertSame([], $result['invalid']);
        unset($body['_token']); self::assertSame($body, $result['input']);
    }

    /** @return iterable<string,array{array,array,array}> Single-site, empty, normalized, prefixed and exact-limit forms. @since 1.4.0 */
    public static function validBodies(): iterable
    {
        yield 'single normalize' => [['_token' => 'token', 'gtm_container_id' => ' gtm-ab1, GTM-AB1 ,GTM-CD2 ',
            'ga4_measurement_id' => 'g-abc12, G-ABC12'], [], ['gtm_container_id' => 'GTM-AB1, GTM-CD2', 'ga4_measurement_id' => 'G-ABC12']];
        yield 'partial single' => [['gtm_container_id' => 'GTM-A'], [], ['gtm_container_id' => 'GTM-A']];
        yield 'explicit clear' => [['ga4_measurement_id' => ''], [], ['ga4_measurement_id' => '']];
        yield 'whitespace clear' => [['gtm_container_id' => " \t,\r\n,"], [], ['gtm_container_id' => '']];
        yield 'copy paste whitespace' => [['gtm_container_id' => "\tGTM-A\r\n, GTM-B\n"], [], ['gtm_container_id' => 'GTM-A, GTM-B']];
        yield 'partial multisite' => [['alpha_gtm_container_id' => 'gtm-a', 'beta_ga4_measurement_id' => 'g-b'], ['alpha', 'beta'],
            ['alpha_gtm_container_id' => 'GTM-A', 'beta_ga4_measurement_id' => 'G-B']];
        yield 'registered default' => [['default_gtm_container_id' => 'GTM-A'], ['default'], ['default_gtm_container_id' => 'GTM-A']];
        yield 'numeric registered key' => [['0_gtm_container_id' => 'GTM-A'], ['0'], ['0_gtm_container_id' => 'GTM-A']];
        yield 'exact case key' => [['Site-A_1_ga4_measurement_id' => 'G-A'], ['Site-A_1'], ['Site-A_1_ga4_measurement_id' => 'G-A']];
        $site = str_repeat('s', 255);
        yield 'exact site length' => [[$site . '_gtm_container_id' => 'GTM-A'], [$site], [$site . '_gtm_container_id' => 'GTM-A']];
        yield 'exact byte limit' => [['gtm_container_id' => str_repeat(' ', 32763) . 'GTM-A'], [], ['gtm_container_id' => 'GTM-A']];
        $ids = array_map(static fn(int $i): string => 'G-' . $i, range(1, 128));
        yield 'exact token limit' => [['ga4_measurement_id' => implode(',', $ids)], [], ['ga4_measurement_id' => implode(', ', $ids)]];
    }

    /** Malformed shape always rejects the whole body, even with valid sibling IDs. @since 1.4.0 */
    #[DataProvider('invalidBodies')]
    public function testInvalidShape(array $body, array $sites): void
    {
        $this->expectException(InvalidArgumentException::class); AnalyticsSettings::validate($body, $sites);
    }

    /** @return iterable<string,array{array,array}> Unknown fields, wrong types and unsupported request/site spellings. @since 1.4.0 */
    public static function invalidBodies(): iterable
    {
        yield 'empty' => [[], []]; yield 'token only' => [['_token' => 'token'], []];
        foreach (['meta_tags_mode', 'redirect_trusted_origins', 'template_snippet_allowlist', 'unknown', 'return_url', 0] as $key) {
            yield 'unknown ' . $key => [['gtm_container_id' => 'GTM-A', $key => 'value'], []];
        }
        foreach (['gtm_container_id', 'ga4_measurement_id', 'alpha_gtm_container_id', 'alpha_ga4_measurement_id'] as $field) {
            $sites = str_starts_with($field, 'alpha_') ? ['alpha'] : [];
            foreach ([null, false, true, 0, 123, 1.0, [], ['GTM-A'], "\xff", "GTM-A\0", "GTM-A\x7f",
                str_repeat(' ', 32769), implode(',', array_fill(0, 129, 'GTM-A'))] as $index => $value) {
                yield "$field malformed $index" => [[$field => $value], $sites];
            }
        }
        yield 'unprefixed in multisite' => [['gtm_container_id' => 'GTM-A'], ['alpha']];
        yield 'prefixed in single' => [['alpha_gtm_container_id' => 'GTM-A'], []];
        yield 'unregistered site' => [['beta_gtm_container_id' => 'GTM-A'], ['alpha']];
        yield 'site case mismatch' => [['Alpha_gtm_container_id' => 'GTM-A'], ['alpha']];
        foreach ([null, false, 0, '', 'site.key', 'site key', 'site[key]', '../alpha', "bad\0", str_repeat('s', 256)] as $index => $site) {
            yield "malformed registry $index" => [['gtm_container_id' => 'GTM-A'], [$site]];
        }
        yield 'duplicate registry' => [['alpha_gtm_container_id' => 'GTM-A'], ['alpha', 'alpha']];
        yield 'associative registry' => [['alpha_gtm_container_id' => 'GTM-A'], ['site' => 'alpha']];
    }

    /** Malformed ID strings keep the form-error path; literal 0 must not disappear from errors. @since 1.4.0 */
    public function testInvalidIdsRemainDistinctFromShapeErrors(): void
    {
        $body = ['alpha_gtm_container_id' => 'gtm-ok, 0, bad, bad', 'beta_ga4_measurement_id' => 'GTM-WRONG'];
        $result = AnalyticsSettings::validate($body, ['alpha', 'beta']);
        self::assertSame(['alpha: 0', 'alpha: bad', 'beta: GTM-WRONG'], $result['invalid']);
        self::assertSame(['alpha_gtm_container_id' => 'GTM-OK', 'beta_ga4_measurement_id' => ''], $result['updates']);
        self::assertSame($body, $result['input']);
        self::assertSame(['0'], AnalyticsSettings::validate(['gtm_container_id' => '0'])['invalid']);
    }

    /** Nonstring values never execute stringification or serialization callbacks. @since 1.4.0 */
    public function testObjectsAndResourcesAreNotCoerced(): void
    {
        $object = new class {
            public int $calls = 0;
            /** Detect accidental Analytics coercion. @since 1.4.0 */
            public function __toString(): string { $this->calls++; return 'GTM-A'; }
        };
        $stream = fopen('php://memory', 'r+');
        try {
            foreach ([$object, $stream] as $value) {
                try { AnalyticsSettings::validate(['gtm_container_id' => $value]); self::fail('Expected shape refusal'); }
                catch (InvalidArgumentException) { self::assertSame(0, $object->calls); }
            }
        } finally { fclose($stream); }
    }
}
