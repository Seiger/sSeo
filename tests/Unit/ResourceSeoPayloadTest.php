<?php

namespace Seiger\sSeo\Tests\Unit;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Seiger\sSeo\Support\ResourceSeoPayload;

/** Check resource SEO input as data, with no CMS, database, snippets or filesystem. @since 1.4.0 */
class ResourceSeoPayloadTest extends TestCase
{
    /** All known fields retain their exact allowed values or deliberate storage normalization. @since 1.4.0 */
    #[DataProvider('validFields')]
    public function testAllowedField(string $field, mixed $value, mixed $expected): void
    {
        $rows = $this->validate(['resource_id' => '42', 'base' => [$field => $value]]);
        self::assertSame($expected, $rows[0][$field]);
        self::assertSame(42, $rows[0]['resource_id']);
        self::assertSame('document', $rows[0]['resource_type']);
        self::assertSame('base', $rows[0]['lang']);
    }

    /** @return iterable<string,array{string,mixed,mixed}> Actual schema fields and exact form representations. @since 1.4.0 */
    public static function validFields(): iterable
    {
        foreach (array_keys(ResourceSeoPayload::TEXT) as $field) {
            yield "$field literal" => [$field, "Україна <>& \$literal\n0", "Україна <>& \$literal\n0"];
            yield "$field clear" => [$field, '', ''];
        }
        foreach (['', 'index,follow', 'index,nofollow', 'noindex,follow', 'noindex,nofollow'] as $value) { yield "robots $value" => ['robots', $value, $value]; }
        foreach (['always', 'hourly', 'daily', 'weekly', 'monthly', 'yearly', 'never'] as $value) { yield "frequency $value" => ['changefreq', $value, $value]; }
        foreach ([0, 1, false, true, '0', '1'] as $index => $value) { yield "boolean $index" => ['exclude_from_sitemap', $value, (int)(bool)$value]; }
        foreach ([0, 1, 0.0, 0.1, 1.0, '0.50', '1.000', '0.000', '0.9'] as $index => $value) {
            yield "priority $index" => ['priority', $value, number_format((float)$value, 1, '.', '')];
        }
        foreach (['2024-02-29 23:59:59', '', null] as $index => $value) { yield "date $index" => ['last_modified', $value, $value === '' ? null : $value]; }
        foreach (ResourceSeoPayload::JSON as $field) {
            foreach (['{}', '[]', '{"@type":"Thing","id":922337203685477580799,"empty":{},"nested":[0,false,null]}', ' [ {"a":1}, {"a":2} ] '] as $index => $json) {
                yield "$field text $index" => [$field, $json, $json];
            }
            yield "$field empty" => [$field, '', '[]'];
            yield "$field array" => [$field, ['named' => ['zero' => 0, 'flag' => false, 'missing' => null]], '{"named":{"zero":0,"flag":false,"missing":null}}'];
        }
    }

    /** Invalid values reject the whole submission without coercing objects or malformed data. @since 1.4.0 */
    #[DataProvider('invalidFields')]
    public function testInvalidField(string $field, mixed $value): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->validate(['resource_id' => 42, 'base' => [$field => $value]]);
    }

    /** @return iterable<string,array{string,mixed}> Unknown columns and strict field contracts. @since 1.4.0 */
    public static function invalidFields(): iterable
    {
        foreach (['meta_title', 'og_type', 'twitter_card'] as $field) {
            foreach ([null, false, 12, [], (object)[], "\xff", "a\0b"] as $index => $value) { yield "$field type $index" => [$field, $value]; }
        }
        foreach (['meta_title' => 256, 'canonical_url' => 256, 'og_title' => 256, 'og_image' => 256, 'og_type' => 51, 'twitter_card' => 51] as $field => $length) {
            yield "$field length" => [$field, str_repeat('К', $length)];
        }
        foreach (['seoid', 'created_at', 'updated_at', 'custom_column', 'not_in_schema'] as $field) { yield "unknown $field" => [$field, 'changed']; }
        foreach (['robots' => ['INDEX,FOLLOW', 'noindex', [], 1], 'changefreq' => ['', 'Weekly', 'sometimes', false],
            'exclude_from_sitemap' => ['false', 'true', 2, -1, null, [], 1.0],
            'priority' => [true, false, null, -0.1, 1.1, '0.55', '0.01', '1e0', ' 0.5', '+0.5', INF, NAN, []],
            'last_modified' => ['2025-02-29 12:00:00', '2024-01-01 24:00:00', '2024-01-01 01:60:00', 'tomorrow', 123, [], '2024-01-01T00:00:00Z'],
            'structured_data' => ['broken', '[1,]', 'null', 'true', '42', '"text"', null, (object)[], "[\"\xff\"]", str_repeat('[', 100) . str_repeat(']', 100)],
            'extra_meta' => ['false', '0', 0, false, ['object' => (object)[]], ['float' => INF], ['bad' => "\xff"]]] as $field => $values) {
            foreach ($values as $index => $value) { yield "$field invalid $index" => [$field, $value]; }
        }
    }

    /** Unknown locales, ambiguous base aliases and malformed containers cannot bypass group validation. @since 1.4.0 */
    #[DataProvider('invalidEnvelopes')]
    public function testInvalidEnvelope(mixed $data): void
    {
        $this->expectException(InvalidArgumentException::class);
        ResourceSeoPayload::validate($data, ['uk', 'en'], 'uk', ['default', 'alpha'], static fn () => 'default');
    }

    /** @return iterable<string,array{mixed}> Identity, group and registered-domain boundaries. @since 1.4.0 */
    public static function invalidEnvelopes(): iterable
    {
        foreach ([[], null, 'text', ['resource_id' => 0], ['resource_id' => '042'], ['resource_id' => true],
            ['resource_id' => '999999999999999999999999'], ['resource_id' => 42, 'resource_type' => 'custom'],
            ['resource_id' => 42, 'fr' => ['meta_title' => 'x']], ['resource_id' => 42, 'uk' => 'text'],
            ['resource_id' => 42, 'uk' => null], ['resource_id' => 42, 'uk' => ['x']],
            ['resource_id' => 42, 'base' => [], 'uk' => []],
            ['resource_id' => 42, 'domain_key' => 'unknown', 'uk' => ['meta_title' => 'x']],
            ['resource_id' => 42, 'uk' => ['domain_key' => '../alpha', 'meta_title' => 'x']],
            ['resource_id' => 42, 'uk' => ['domain_key' => [], 'meta_title' => 'x']],
            ['resource_id' => 42, 'domain_key' => 'alpha', 'uk' => ['domain_key' => 'default', 'meta_title' => 'x']]] as $index => $value) {
            yield "envelope $index" => [$value];
        }
    }

    /** Base maps to the configured default, while identity is pinned and explicit sites may differ by locale. @since 1.4.0 */
    public function testIdentityLocaleAndRegisteredSiteSelection(): void
    {
        $rows = ResourceSeoPayload::validate(['resource_id' => 42, 'resource_type' => 'product',
            'base' => ['meta_title' => 'UK', 'resource_id' => 99, 'resource_type' => 'article', 'lang' => 'fr', 'domain_key' => 'alpha'],
            'en' => ['meta_title' => 'EN', 'domain_key' => 'beta']], ['uk', 'en'], 'uk', ['default', 'alpha', 'beta'], static fn () => 'default');
        self::assertSame(['uk', 'en'], array_column($rows, 'lang'));
        self::assertSame(['alpha', 'beta'], array_column($rows, 'domain_key'));
        self::assertSame([42, 42], array_column($rows, 'resource_id'));
        self::assertSame(['product', 'product'], array_column($rows, 'resource_type'));
    }

    /** Empty groups are no-ops; explicit empty fields remain deliberate updates. @since 1.4.0 */
    public function testPartialAndEmptyUpdates(): void
    {
        self::assertSame([], $this->validate(['resource_id' => 42, 'base' => []]));
        $row = $this->validate(['resource_id' => 42, 'base' => ['meta_title' => '']])[0];
        self::assertSame('', $row['meta_title']);
        self::assertArrayNotHasKey('meta_description', $row);
        self::assertSame(str_repeat('К', 255), $this->validate(['resource_id' => 42, 'base' => ['meta_title' => str_repeat('К', 255)]])[0]['meta_title']);
    }

    /** Cyclic arrays and executable JSON objects are rejected before any serialization callback. @since 1.4.0 */
    public function testCyclesAndObjectsDoNotExecuteCustomCode(): void
    {
        $object = new class implements \JsonSerializable {
            public int $calls = 0;
            /** A validation regression must never invoke this fixture. @since 1.4.0 */
            public function jsonSerialize(): mixed { $this->calls++; return 'executed'; }
        };
        $cycle = [];
        $cycle['cycle'] =& $cycle;
        foreach ([['object' => $object], $cycle] as $value) {
            try { $this->validate(['resource_id' => 42, 'base' => ['structured_data' => $value]]); self::fail('Expected non-JSON input rejection'); }
            catch (InvalidArgumentException) { self::assertSame(0, $object->calls); }
        }
    }

    /** Invalid server locale configuration cannot create writable groups by fallback. @since 1.4.0 */
    #[DataProvider('invalidContexts')]
    public function testInvalidServerContext(array $languages, string $default, array $domains): void
    {
        $this->expectException(InvalidArgumentException::class);
        ResourceSeoPayload::validate(['resource_id' => 42, 'base' => ['meta_title' => 'x']], $languages, $default, $domains, static fn () => 'default');
    }

    /** @return array<string,array{array,string,array}> Schema-sized locales and valid registered keys. @since 1.4.0 */
    public static function invalidContexts(): array
    {
        return ['empty locales' => [[], 'base', ['default']], 'long locale' => [['uk-UA'], 'uk-UA', ['default']],
            'unknown default' => [['uk'], 'en', ['default']], 'locale type' => [[42], 'base', ['default']],
            'missing default site' => [['base'], 'base', ['alpha']], 'bad registered key' => [['base'], 'base', ['default', '../alpha']]];
    }

    /** Bind common pure defaults for field-focused cases. @since 1.4.0 */
    private function validate(mixed $data): array
    {
        return ResourceSeoPayload::validate($data, ['base'], 'base', ['default', 'alpha'], static fn () => 'default');
    }
}
