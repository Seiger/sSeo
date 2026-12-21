<?php

namespace Seiger\sSeo\Tests\Unit;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Seiger\sSeo\Support\ConfigureSettings;

/** Validate Configure form contracts without booting CMS, persistence or request services. @since 1.4.0 */
class ConfigureSettingsTest extends TestCase
{
    /** Every UI field produces explicit typed values without modifying the caller's body. @since 1.4.0 */
    public function testCompleteFormAndCasePreservingLists(): void
    {
        $body = ['_token' => 'handled-by-middleware', 'meta_tags_mode' => 'fill', 'manage_www' => '2',
            'redirects_enabled' => '0', 'generate_sitemap' => true, 'paginates_get' => 'Page_2',
            'noindex_get' => ' filter, sort,filter,,Filter, 0 ', 'product_attribute_aliases' => ' color, model-code, color,0 '];
        $original = $body;
        self::assertSame(['meta_tags_mode' => 'fill', 'manage_www' => 2, 'redirects_enabled' => 0,
            'generate_sitemap' => 1, 'paginates_get' => 'Page_2', 'noindex_get' => ['filter', 'sort', 'Filter', '0'],
            'product_attribute_aliases' => ['color', 'model-code', '0']], ConfigureSettings::validate($body));
        self::assertSame($original, $body);
    }

    /** Omitted settings do not become defaults; explicit empty CSV clears only its own list. @since 1.4.0 */
    #[DataProvider('validFields')]
    public function testPartialUpdates(string $key, mixed $input, mixed $expected): void
    {
        self::assertSame([$key => $expected], ConfigureSettings::validate([$key => $input]));
    }

    /** @return iterable<string,array{string,mixed,mixed}> Native and HTML spellings plus exact identifier/list limits. @since 1.4.0 */
    public static function validFields(): iterable
    {
        foreach (['replace', 'fill'] as $mode) { yield "mode $mode" => ['meta_tags_mode', $mode, $mode]; }
        foreach ([0, 1, 2, '0', '1', '2'] as $value) { yield 'www ' . get_debug_type($value) . $value => ['manage_www', $value, (int)$value]; }
        foreach (['redirects_enabled', 'generate_sitemap'] as $field) {
            foreach ([0, 1, '0', '1', false, true] as $index => $value) { yield "$field $index" => [$field, $value, (int)$value]; }
        }
        foreach (['Page', '0', '_', '-', str_repeat('p', 128)] as $index => $name) { yield "query key $index" => ['paginates_get', $name, $name]; }
        foreach (['noindex_get' => 128, 'product_attribute_aliases' => 255] as $field => $length) {
            yield "$field empty" => [$field, '', []];
            yield "$field separators" => [$field, ' , , ', []];
            yield "$field exact name" => [$field, str_repeat('a', $length), [str_repeat('a', $length)]];
            $names = array_map(static fn(int $i): string => 'key-' . $i, range(1, 128));
            yield "$field exact count" => [$field, implode(',', $names), $names];
        }
        yield 'exact CSV byte limit' => ['product_attribute_aliases', ' ' . implode(',', array_fill(0, 128, str_repeat('a', 255))), [str_repeat('a', 255)]];
    }

    /** Unknown fields and invalid types/values reject the complete submission, not just one key. @since 1.4.0 */
    #[DataProvider('invalidBodies')]
    public function testInvalidSubmission(array $body): void
    {
        $this->expectException(InvalidArgumentException::class);
        ConfigureSettings::validate($body);
    }

    /** @return iterable<string,array{array}> Malformed values that old casts silently converted or warned about. @since 1.4.0 */
    public static function invalidBodies(): iterable
    {
        yield 'empty body' => [[]]; yield 'only token' => [['_token' => 'token']];
        foreach (['unknown', 'redirect_trusted_origins', 'template_snippet_allowlist', 'force_lowercase',
            'sitemap_limits', 'gtm_container_id', 'settings', 'return_url', 0] as $key) {
            yield 'unknown ' . $key => [['paginates_get' => 'page', $key => 'value']];
        }
        foreach (['append', 'Fill', 'replace ', '', 0, false] as $index => $value) {
            yield "invalid mode $index" => [['meta_tags_mode' => $value]];
        }
        foreach ([3, -1, '01', '2junk', '+1', ' 1', true, false, 1.0, INF, NAN] as $index => $value) {
            yield "invalid www $index" => [['manage_www' => $value]];
        }
        foreach (['redirects_enabled', 'generate_sitemap'] as $field) {
            foreach ([2, -1, 'true', 'false', 'on', '', '01', '1junk', ' 1', 1.0] as $index => $value) {
                yield "$field bad switch $index" => [[$field => $value]];
            }
        }
        foreach (['meta_tags_mode', 'manage_www', 'redirects_enabled', 'generate_sitemap', 'paginates_get',
            'noindex_get', 'product_attribute_aliases'] as $field) {
            foreach ([null, [], ['page' => 'value']] as $index => $value) { yield "$field malformed $index" => [[$field => $value]]; }
        }
        foreach (['', ' page', 'page ', 'filter[key]', 'filter.key', 'filter key', 'page/name', 'page?x', 'page&x',
            'page=x', 'page%20', '[[tag]]', '$name', 'сторінка', "page\0", "page\t", "page\n", "\xff", str_repeat('a', 129)] as $index => $value) {
            yield "bad query key $index" => [['paginates_get' => $value]];
        }
        foreach (['noindex_get' => 128, 'product_attribute_aliases' => 255] as $field => $length) {
            foreach ([1, false, "a,\tb", "a,\nb", "a,\rb", "a,\0b", "a,\x7fb", "a,\xff", 'a,b c',
                'a,[*field*]', 'a,name:filter', 'a,foo.bar', "a,\xc2\xa0b", str_repeat('x', $length + 1),
                implode(',', array_fill(0, 129, 'x')), str_repeat(' ', 32769)] as $index => $value) {
                yield "$field bad CSV $index" => [['meta_tags_mode' => 'fill', $field => $value]];
            }
        }
    }

    /** Even stringable objects and resources never reach conversion callbacks or native string warnings. @since 1.4.0 */
    public function testObjectsAndResourcesAreNeverCoerced(): void
    {
        $object = new class {
            public int $calls = 0;
            /** Detect accidental coercion of untrusted Configure values. @since 1.4.0 */
            public function __toString(): string { $this->calls++; throw new \LogicException('Do not coerce'); }
        };
        $resource = fopen('php://memory', 'r+');
        try {
            foreach (['meta_tags_mode', 'manage_www', 'redirects_enabled', 'generate_sitemap', 'paginates_get', 'noindex_get', 'product_attribute_aliases'] as $field) {
                foreach ([$object, $resource] as $value) {
                    try { ConfigureSettings::validate([$field => $value]); self::fail('Expected invalid type'); }
                    catch (InvalidArgumentException) { self::assertSame(0, $object->calls); }
                }
            }
        } finally { fclose($resource); }
    }
}
