<?php

namespace Seiger\sSeo\Tests\Unit;

use EvolutionCMS\Core;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionProperty;
use Seiger\sSeo\sSeo;
use Seiger\sSeo\Support\FastTagParser;
use Seiger\sSeo\Tests\Fixtures\ResourceSeo\Context;
use Seiger\sSeo\Tests\Fixtures\TemplateParser\Context as PackageConfig;

require_once dirname(__DIR__) . '/Fixtures/ResourceSeoContext.php';
require_once dirname(__DIR__) . '/Fixtures/TemplateParserContext.php';

/**
 * Exercise real token scanning, policy and caches with inert resolver callbacks.
 *
 * Frontend cases use the real metadata fallback methods and constructor-free Core
 * doubles. No registered CMS snippets, database, HTTP or CMS lifecycle is invoked.
 *
 * @since 1.4.0
 */
class FastTagParserTest extends TestCase
{
    private array $state;
    private array $calls = [];
    private mixed $previousCore;
    private array $previousConfig;

    /**
     * Isolate every static callback/cache/filter and external context per test.
     *
     * @since 1.4.0
     */
    protected function setUp(): void
    {
        $class = new ReflectionClass(FastTagParser::class);
        $this->state = $class->getStaticProperties();
        foreach ($class->getDefaultProperties() as $name => $value) {
            $class->getProperty($name)->setValue(null, $value);
        }
        $this->previousCore = Context::$core;
        $this->previousConfig = PackageConfig::$settings;
        PackageConfig::$settings = [];
        FastTagParser::setResolvers(
            static fn(string $name, array $ctx): mixed => $ctx[$name] ?? null,
            static fn(string $name, array $ctx): mixed => $ctx[$name] ?? null,
            static fn(string $name, array $ctx): string => $ctx['chunk:' . $name] ?? '',
            function (string $name, array $params, array $ctx): string {
                $this->calls[] = [$name, $params];
                return $ctx['result:' . $name] ?? 'ran:' . $name;
            },
            static fn(string $ref, array $ctx): string => $ctx['link:' . $ref] ?? '/page/' . $ref
        );
    }

    /**
     * Restore shared production parser and fixture state after each isolated case.
     *
     * @since 1.4.0
     */
    protected function tearDown(): void
    {
        foreach ($this->state as $name => $value) {
            (new ReflectionProperty(FastTagParser::class, $name))->setValue(null, $value);
        }
        Context::$core = $this->previousCore;
        PackageConfig::$settings = $this->previousConfig;
    }

    /**
     * Deny both snippet forms unless an exact name was explicitly approved.
     *
     * @since 1.4.0
     */
    public function testSnippetsDefaultToDisabledAndAllowlistIsExact(): void
    {
        $source = 'A[[Allowed]]B[[!Other]]C[[allowed]]D';
        self::assertSame('ABCD', FastTagParser::parse($source));
        self::assertSame([], $this->calls);
        self::assertSame('Aran:AllowedBCD', FastTagParser::parse($source, [], 6, ['Allowed']));
        self::assertSame([['Allowed', []]], $this->calls);
    }

    /**
     * Reject an entire malformed policy rather than silently broadening access.
     *
     * @param mixed $policy Untrusted/misconfigured option shape.
     * @since 1.4.0
     */
    #[DataProvider('invalidPolicies')]
    public function testMalformedPolicyFailsClosed(mixed $policy): void
    {
        self::assertSame('', FastTagParser::parse('[[Allowed]]', [], 1, $policy));
        self::assertSame([], $this->calls);
    }

    /**
     * Supply coercion, wildcard, associative and malformed-name policy variants.
     *
     * @return iterable<string, array{mixed}>
     * @since 1.4.0
     */
    public static function invalidPolicies(): iterable
    {
        foreach ([null, false, true, 1, 'Allowed', '*', ['Allowed' => true], ['*'], ['Allowed', '*'],
            [' Allowed'], ['Allowed '], ['Allowed,Other'], ['!Allowed'], ['Allowed', null], [[]],
            [new \stdClass()], ["Allowed\n"], ["Bad\xff"], ['Allowed.php'], [0]] as $index => $policy) {
            yield 'policy-' . $index => [$policy];
        }
    }

    /**
     * Preserve each resolver's output literally even when it contains allowed tags.
     *
     * @param string $source Original template token or adjacent tag fragments.
     * @param array $ctx Lower-trust substituted data.
     * @param string $expected Literal rendered text.
     * @since 1.4.0
     */
    #[DataProvider('literalValues')]
    public function testSubstitutionsCannotIntroduceActiveTags(string $source, array $ctx, string $expected): void
    {
        foreach ([false, true] as $cache) {
            FastTagParser::setCacheEnabled($cache);
            self::assertSame($expected, FastTagParser::parse($source, $ctx, 100, ['Allowed']));
            self::assertSame($expected, FastTagParser::parse($source, $ctx, 100, ['Allowed']));
        }
        self::assertSame([], $this->calls);
    }

    /**
     * Cover every substitution stage, recursive self-reference and joined delimiters.
     *
     * @return iterable<string, array{string, array, string}>
     * @since 1.4.0
     */
    public static function literalValues(): iterable
    {
        $payload = '[[Allowed]] {{Nested}} [*secret*] [(secret)] [+secret+] [~9~]';
        foreach (['[*value*]', '[+value+]', '[(value)]', '{{Value}}', '[~4~]'] as $token) {
            yield $token => [$token, ['value' => $payload, 'chunk:Value' => $payload, 'link:4' => $payload, 'secret' => 'LEAK'], $payload];
        }
        yield 'chain' => ['[*value*]', ['value' => '[*other*]', 'other' => '[[Allowed]]'], '[*other*]'];
        yield 'self-reference' => ['[*value*]', ['value' => '[*value*]'], '[*value*]'];
        yield 'joined-snippet' => ['[*a*][*b*]', ['a' => '[[All', 'b' => 'owed]]'], '[[Allowed]]'];
        yield 'source-plus-value' => ['[[[*value*]]]', ['value' => 'Allowed'], '[[Allowed]]'];
        yield 'joined-config' => ['[*a*][*b*]', ['a' => '[(', 'b' => 'secret)]', 'secret' => 'LEAK'], '[(secret)]'];
        yield 'placeholder-to-field' => ['[+value+]', ['value' => '[*secret*]', 'secret' => 'LEAK'], '[*secret*]'];
        yield 'chunk-to-later-stage' => ['{{Value}}', ['chunk:Value' => '[*secret*]', 'secret' => 'LEAK'], '[*secret*]'];
        yield 'trimmed-link-reference' => ['[~ 4 ~]', ['link:4' => '[[Allowed]]'], '[[Allowed]]'];
    }

    /**
     * Keep parameters and snippet results literal, including nested source syntax.
     *
     * @since 1.4.0
     */
    public function testAllowedSnippetReceivesLiteralParametersAndItsOutputIsNotParsed(): void
    {
        $source = '[[!Allowed? &name=`[*title*]` &nested=`[[Other]]` &zero=`0`]]';
        self::assertSame('{{Next}} [*title*] [[Other]]', FastTagParser::parse($source, [
            'title' => 'SECRET', 'result:Allowed' => '{{Next}} [*title*] [[Other]]',
        ], 6, ['Allowed', 'Other']));
        self::assertSame([['Allowed', ['name' => '[*title*]', 'nested' => '[[Other]]', 'zero' => '0']]], $this->calls);
    }

    /**
     * Keep custom/default filter output literal and preserve common placeholders.
     *
     * @since 1.4.0
     */
    public function testFiltersAndOrdinaryPlaceholdersRemainUsable(): void
    {
        self::assertSame('ПРИВІТ | світ | 0 | /page/5', FastTagParser::parse(
            '[*title*]:trim:upper | [(site_name)] | [+zero+] | [~5~]',
            ['title' => ' привіт ', 'site_name' => 'світ', 'zero' => '0']
        ));
        FastTagParser::registerFilter('payload', static fn(string $value, ?string $param): string => '[[Allowed]]');
        self::assertSame('[[Allowed]]', FastTagParser::parse('[*title*]:payload', ['title' => 'x'], 6, ['Allowed']));
        self::assertSame('[[Allowed]]', FastTagParser::parse('[*missing*]:default=`[[Allowed]]`', [], 6, ['Allowed']));
        self::assertSame([], $this->calls);
    }

    /**
     * Recheck policy before every cache read, including changes within one worker.
     *
     * @since 1.4.0
     */
    public function testCacheCannotRetainAnEarlierSnippetGrant(): void
    {
        self::assertSame('ran:Allowed', FastTagParser::parse('[[Allowed]]', [], 1, ['Allowed']));
        self::assertSame('ran:Allowed', FastTagParser::parse('[[Allowed]]', [], 1, ['Allowed']));
        self::assertSame('', FastTagParser::parse('[[Allowed]]', [], 1, []));
        self::assertSame('', FastTagParser::parse('[[Allowed]]', [], 1, ['Other']));
        self::assertSame('', FastTagParser::parse('[[Allowed]]', [], 1, ['Allowed', '*']));
        self::assertSame([['Allowed', []]], $this->calls);
        self::assertSame(2, FastTagParser::getCacheStats()['hits']);
    }

    /**
     * Discard stale source/snippet results when resolver or filter behavior changes.
     *
     * @since 1.4.0
     */
    public function testCallbackChangesInvalidateBothCaches(): void
    {
        self::assertSame('ran:Allowed', FastTagParser::parse('[[Allowed]]', [], 1, ['Allowed']));
        FastTagParser::setResolvers(null, null, null, static fn(): string => 'replacement', null);
        self::assertSame('replacement', FastTagParser::parse('[[Allowed]]', [], 1, ['Allowed']));
        self::assertSame('X', FastTagParser::parse('[*title*]:upper', ['title' => 'x']));
        FastTagParser::registerFilter('upper', static fn(): string => 'changed');
        self::assertSame('changed', FastTagParser::parse('[*title*]:upper', ['title' => 'x']));
    }

    /**
     * Apply server package policy through actual title/description/keyword fallbacks.
     *
     * Resource/config fields cannot self-authorize snippets; explicit resource meta
     * bypasses fallback parsing entirely. No real snippet body is ever executed.
     *
     * @since 1.4.0
     */
    public function testFrontendFallbacksUsePackagePolicyAndLiteralResourceData(): void
    {
        $config = [
            'lang' => 'base', 'site_name' => 'Site',
            'sseo_meta_title_document_base' => '[[Allowed]] [*pagetitle*]',
            'sseo_meta_description_document_base' => '[[Forbidden]] [(site_name)]',
            'sseo_meta_keywords_document_base' => '[[Allowed]]',
            'template_snippet_allowlist' => ['Forbidden'],
        ];
        $core = $this->createMock(Core::class);
        $core->method('allConfig')->willReturn($config);
        $core->method('getConfig')->willReturnCallback(static fn($key, $default = null) => $config[$key] ?? $default);
        $core->expects(self::once())->method('runSnippet')->with('Allowed', [])->willReturn('approved [*secret*]');
        Context::$core = $core;
        $seo = new sSeo();
        $document = ['resource_type' => 'document', 'lang' => 'base', 'pagetitle' => '[[Allowed]]', 'secret' => 'LEAK'];
        $property = new ReflectionProperty(sSeo::class, 'document');
        $property->setValue($seo, $document);

        self::assertSame('[[Allowed]]', $seo->checkMetaTitle());
        self::assertSame('Site', $seo->checkMetaDescription());
        PackageConfig::$settings['seiger.settings.sSeo.template_snippet_allowlist'] = ['Allowed'];
        self::assertSame('approved [*secret*] [[Allowed]]', $seo->checkMetaTitle());
        self::assertSame('approved [*secret*]', $seo->checkMetaKeywords());
        PackageConfig::$settings['seiger.settings.sSeo.template_snippet_allowlist'] = [];
        self::assertSame('[[Allowed]]', $seo->checkMetaTitle());
        $property->setValue($seo, $document + ['meta_title' => '[[Forbidden]]']);
        self::assertSame('[[Forbidden]]', $seo->checkMetaTitle());
    }

    /**
     * Ship deny-all in published configuration without relying on application state.
     *
     * @since 1.4.0
     */
    public function testPublishedConfigurationDisablesSnippets(): void
    {
        $settings = require dirname(__DIR__, 2) . '/config/sSeoSettings.php';
        self::assertSame([], $settings['template_snippet_allowlist']);
    }
}
