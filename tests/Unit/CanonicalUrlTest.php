<?php

namespace Seiger\sSeo\Tests\Unit;

use EvolutionCMS\Core;
use EvolutionCMS\Facades\UrlProcessor as UrlFacade;
use EvolutionCMS\UrlProcessor;
use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Seiger\sSeo\sSeo;
use Seiger\sSeo\Support\CanonicalUrl;
use Seiger\sSeo\Support\MetaBuilder;
use Seiger\sSeo\Support\TrustedOrigin;
use Seiger\sSeo\Tests\Fixtures\ResourceSeo\Context;
use Seiger\sSeo\Tests\Fixtures\TemplateParser\Context as Settings;

require_once dirname(__DIR__) . '/Fixtures/ResourceSeoContext.php';
require_once dirname(__DIR__) . '/Fixtures/TemplateParserContext.php';
require_once dirname(__DIR__) . '/Fixtures/CanonicalContext.php';
require_once dirname(__DIR__) . '/Fixtures/SitemapContext.php';

/**
 * Exercise actual canonical adapter and Core UrlProcessor with trusted origin selection.
 *
 * Cached document fixtures avoid site DB access. Core construction and URL hook
 * results are controlled, while URI assembly, matching and HTML output remain real.
 *
 * @since 1.4.0
 */
class CanonicalUrlTest extends TestCase
{
    private array $previous;
    private array $settings;
    private array $reads = [];
    private array $urlCalls = [];
    private bool $backend = false;
    private ?string $generatedOverride = null;

    /**
     * Bind a constructor-free CMS and actual URL processor with a case-sensitive alias.
     *
     * @since 1.4.0
     */
    protected function setUp(): void
    {
        $this->previous = [Context::$core, Context::$request, Settings::$settings, UrlFacade::getFacadeRoot(),
            Request::getTrustedProxies(), Request::getTrustedHeaderSet()];
        Request::setTrustedProxies([], 0);
        $this->settings = ['valid_hostnames' => 'example.test', 'server_protocol' => 'https',
            'site_url' => 'https://poisoned.test/DoNotUse/', 'base_url' => '/shop/',
            'friendly_urls' => true, 'friendly_alias_urls' => true, 'friendly_url_suffix' => '.html', 'site_start' => 1];
        $core = $this->createMock(Core::class);
        $core->documentObject = ['id' => 2, 'type' => 'document'];
        $core->aliasListing = [2 => ['isfolder' => 0, 'path' => '', 'alias' => 'CaseSensitive']];
        $core->documentListing = [];
        $core->virtualDir = '';
        $core->method('getConfig')->willReturnCallback(function ($key, $default = null) {
            $this->reads[] = $key;
            return $this->settings[$key] ?? $default;
        });
        $core->method('isBackend')->willReturnCallback(fn() => $this->backend);
        $core->expects(self::never())->method('setConfig');
        $core->method('invokeEvent')->willReturnCallback(function ($event, $payload): array {
            self::assertSame('OnMakeDocUrl', $event);
            $this->urlCalls[] = $payload;
            return $this->generatedOverride === null ? [] : [$this->generatedOverride];
        });
        Context::$core = $core;
        Context::$request = Request::create('https://example.test/shop/CaseSensitive.html');
        Settings::$settings = [];
        UrlFacade::swap(new UrlProcessor($core));
    }

    /**
     * Restore facade, identity/request, package config and global proxy policy.
     *
     * @since 1.4.0
     */
    protected function tearDown(): void
    {
        [Context::$core, Context::$request, Settings::$settings, $processor, $proxies, $headers] = $this->previous;
        UrlFacade::swap($processor);
        Request::setTrustedProxies($proxies, $headers);
    }

    /**
     * Automatic canonical does not consult or mutate the polluted site_url setting.
     *
     * @since 1.4.0
     */
    public function testActualCoreGeneratedCanonicalUsesRegisteredOrigin(): void
    {
        self::assertSame('https://example.test/shop/CaseSensitive.html', $this->seo()->checkCanonical());
        self::assertNotContains('site_url', $this->reads);
        self::assertCount(1, $this->urlCalls);
    }

    /**
     * Verify owning Core provenance: relative default, site_url for full, hook override last.
     *
     * @since 1.4.0
     */
    public function testActualUrlProcessorProvenance(): void
    {
        self::assertSame('/shop/CaseSensitive.html', UrlFacade::makeUrl(2));
        self::assertSame('https://poisoned.test/DoNotUse/CaseSensitive.html', UrlFacade::makeUrl(2, '', '', 'full'));
        $this->generatedOverride = 'https://resource-site.test/shop/FromHook.html';
        self::assertSame($this->generatedOverride, UrlFacade::makeUrl(2));
    }

    /**
     * Explicit SEO/document/TV fields honor arbitrary valid HTTP(S) origins and raw URI data.
     *
     * @param array $seo Cached SEO fields.
     * @param array $document Raw CMS document/TV fields.
     * @param string $expected Exact canonical without fragments.
     * @since 1.4.0
     */
    #[DataProvider('explicitSources')]
    public function testExplicitSources(array $seo, array $document, string $expected): void
    {
        Context::$core->documentObject += $document;
        self::assertSame($expected, $this->seo($seo)->checkCanonical());
        self::assertSame([], $this->urlCalls);
    }

    /**
     * Preserve source precedence, case and TV tuple handling without unsafe coercion.
     *
     * @return array<string, array{array, array, string}>
     * @since 1.4.0
     */
    public static function explicitSources(): array
    {
        return [
            'SEO external' => [['canonical_url' => 'https://PARTNER.test/AbC?x=Ab%2F+Y&x=2#fragment'], [], 'https://partner.test/AbC?x=Ab%2F+Y&x=2'],
            'SEO wins over TV' => [['canonical_url' => 'http://first.test/Case'], ['canonical' => 'https://second.test/Other'], 'http://first.test/Case'],
            'document scalar' => [[], ['canonical' => 'https://partner.test/AbC'], 'https://partner.test/AbC'],
            'document tuple' => [[], ['canonical' => ['canonical', 'https://partner.test/AbC']], 'https://partner.test/AbC'],
            'TV scalar' => [[], ['tv_canonical' => 'https://partner.test/AbC'], 'https://partner.test/AbC'],
            'TV tuple and default' => [[], ['canonical' => ['canonical', 'default'], 'tv_canonical' => ['tv', 'https://partner.test/AbC']], 'https://partner.test/AbC'],
            'invalid SEO type is not TV tuple' => [['canonical_url' => [1 => 'https://bad.test/Bad']], ['canonical' => 'https://partner.test/Good'], 'https://partner.test/Good'],
            'invalid SEO scheme uses valid TV' => [['canonical_url' => 'javascript:alert(0)'], ['tv_canonical' => 'https://partner.test/Good'], 'https://partner.test/Good'],
        ];
    }

    /**
     * Explicit HTTP(S) addresses do not depend on a request host or a trust registration.
     *
     * @since 1.4.0
     */
    public function testExplicitExternalWithoutRegistryAndWithoutBackendMutation(): void
    {
        $this->backend = true;
        $this->settings['valid_hostnames'] = '';
        Context::$request = Request::create('https://unknown.test/manager/');
        self::assertSame('https://partner.test/Original?x=1&x=2', $this->seo(['canonical_url' => 'https://partner.test/Original?x=1&x=2'])->checkCanonical());
        self::assertSame([], $this->urlCalls);
        self::assertNotContains('site_url', $this->reads);
    }

    /**
     * Missing registrations and unknown frontend hosts cannot turn automatic links into canonical origins.
     *
     * @param string $hostnames Registered CMS list.
     * @param string $request Request URL used only to select a registration.
     * @since 1.4.0
     */
    #[DataProvider('untrustedContexts')]
    public function testAutomaticCanonicalFailsClosed(string $hostnames, string $request): void
    {
        $this->settings['valid_hostnames'] = $hostnames;
        Context::$request = Request::create($request);
        self::assertSame('', $this->seo()->checkCanonical());
        self::assertSame('', $this->seo(['canonical_url' => '/Relative'])->checkCanonical());
        self::assertNotContains('site_url', $this->reads);
    }

    /**
     * Keep registration absence, foreign host and unexpected port independent.
     *
     * @return array<string, array{string, string}>
     * @since 1.4.0
     */
    public static function untrustedContexts(): array
    {
        return ['missing' => ['', 'https://example.test/shop/Page'], 'foreign' => ['example.test', 'https://evil.test/shop/Page'],
            'wrong port' => ['example.test', 'https://example.test:9080/shop/Page']];
    }

    /**
     * Automatic product/custom links can contribute path data but never foreign origin authority.
     *
     * @since 1.4.0
     */
    public function testLinkAndUrlHookOriginsAreRebased(): void
    {
        $this->generatedOverride = 'https://poisoned.test/shop/FromHook?token=Ab%2F+X&x=2';
        self::assertSame('https://example.test/shop/FromHook?token=Ab%2F+X&x=2', $this->seo()->checkCanonical());
        Context::$core->documentObject['link'] = 'https://elsewhere.test/shop/ProductCase?x=1&x=2';
        self::assertSame('https://example.test/shop/ProductCase?x=1&x=2', $this->seo()->checkCanonical());
    }

    /**
     * Backend preview may select only a registered origin named by the resource URL hook.
     *
     * @since 1.4.0
     */
    public function testBackendMultisiteOriginSelection(): void
    {
        $this->backend = true;
        Settings::$settings['seiger.settings.sSeo.redirect_trusted_origins'] = ['https://site-a.test', 'https://site-b.test'];
        Context::$request = Request::create('https://manager.test/manager/');
        $this->generatedOverride = 'https://site-b.test/shop/ResourceCase';
        self::assertSame('https://site-b.test/shop/ResourceCase', $this->seo()->checkCanonical());
        $this->generatedOverride = 'https://unregistered.test/shop/ResourceCase';
        self::assertSame('', $this->seo()->checkCanonical());
        Context::$request = Request::create('https://site-a.test/manager/');
        self::assertSame('', $this->seo()->checkCanonical(), 'Manager Host is not resource ownership evidence.');
        Settings::$settings['seiger.settings.sSeo.redirect_trusted_origins'] = ['https://site-a.test'];
        self::assertSame('https://site-a.test/shop/ResourceCase', $this->seo()->checkCanonical());
    }

    /**
     * Query pagination overrides manual targets, includes only valid page numbers and preserves Core ID queries.
     *
     * @param mixed $page Caller query value.
     * @param string $suffix Expected page suffix, or none for page1/invalid input.
     * @since 1.4.0
     */
    #[DataProvider('pages')]
    public function testQueryPagination(mixed $page, string $suffix): void
    {
        Context::$request = Request::create('https://example.test/shop/CaseSensitive.html', 'GET', ['page' => $page, 'tracking' => 'drop']);
        self::assertSame('https://example.test/shop/CaseSensitive.html' . $suffix, $this->seo(['canonical_url' => 'https://manual.test/Other'])->checkCanonical());
        $this->settings['friendly_urls'] = false;
        self::assertSame('https://example.test/shop/index.php?id=2' . str_replace('?', '&', $suffix), $this->seo()->checkCanonical());
    }

    /**
     * Keep integer validation strict, without array/object conversion or invalid input warnings.
     *
     * @return array<string, array{mixed, string}>
     * @since 1.4.0
     */
    public static function pages(): array
    {
        return ['two' => ['2', '?page=2'], 'native three' => [3, '?page=3'], 'one' => ['1', ''], 'zero' => ['0', ''],
            'negative' => ['-2', ''], 'fraction' => ['2.5', ''], 'array' => [['2'], ''], 'huge' => [str_repeat('9', 40), ''],
            'empty' => ['', ''], 'exponent' => ['2e2', '']];
    }

    /**
     * Request path pagination uses a trusted origin and an installation prefix exactly once.
     *
     * @since 1.4.0
     */
    public function testPathPaginationAndLanguageBoundary(): void
    {
        Context::$request = Request::create('https://example.test/shop/uk/Category/page/2?tracking=drop');
        $seo = $this->seo(['canonical_url' => 'https://manual.test/Other'], 'uk');
        self::assertSame('https://example.test/shop/uk/Category/page/2', $seo->checkCanonical());
        Context::$request = Request::create('https://example.test/shop/page/2', 'GET', [], [], [], ['SCRIPT_NAME' => '/shop/index.php', 'PHP_SELF' => '/shop/index.php']);
        self::assertSame('https://example.test/shop/uk/page/2', $this->seo([], 'uk')->checkCanonical());
        Context::$request = Request::create('https://example.test/shop/Page');
        self::assertSame('https://example.test/shop/uk/CaseSensitive.html', $this->seo([], 'uk')->checkCanonical());
        self::assertSame('https://elsewhere.test/OtherLanguage', $this->seo(['canonical_url' => 'https://elsewhere.test/OtherLanguage'], 'uk')->checkCanonical());
    }

    /**
     * HTML context encoding stays downstream of origin/URI construction.
     *
     * @since 1.4.0
     */
    public function testMetaBuilderStillEscapesCanonical(): void
    {
        $canonical = $this->seo(['canonical_url' => 'https://partner.test/Case?x="quoted"&x=2'])->checkCanonical();
        $html = MetaBuilder::buildHeadHtml(['robots' => '', 'title' => '', 'description' => '', 'keywords' => '', 'canonical' => $canonical], '<html><head></head><body></body></html>');
        self::assertStringContainsString('href="https://partner.test/Case?x=&quot;quoted&quot;&amp;x=2"', $html);
    }

    /**
     * Preserve all global proxy trust while honoring only explicitly trusted forwarded metadata.
     *
     * @since 1.4.0
     */
    public function testProxyTrustRemainsOwnedByHttpFoundation(): void
    {
        Context::$request = Request::create('http://internal.test/shop/Page', 'GET', [], [], [], ['REMOTE_ADDR' => '192.0.2.5', 'HTTP_X_FORWARDED_HOST' => 'example.test', 'HTTP_X_FORWARDED_PROTO' => 'https']);
        self::assertSame('', $this->seo()->checkCanonical());
        Request::setTrustedProxies(['192.0.2.5'], Request::HEADER_X_FORWARDED_HOST | Request::HEADER_X_FORWARDED_PROTO);
        self::assertSame('https://example.test/shop/CaseSensitive.html', $this->seo()->checkCanonical());
        self::assertSame(['192.0.2.5'], Request::getTrustedProxies());
    }

    /**
     * URL parsing preserves URI bytes while refusing ambiguous or non-HTTP authorities.
     *
     * @param mixed $value Explicit raw field or generated URL.
     * @param bool $explicit Whether external origin authority is intentional metadata.
     * @param string|null $expected Absolute result or rejection.
     * @since 1.4.0
     */
    #[DataProvider('references')]
    public function testReferenceResolution(mixed $value, bool $explicit, ?string $expected): void
    {
        self::assertSame($expected, CanonicalUrl::resolve($value, 'https://example.test', '/shop/', $explicit));
    }

    /**
     * Cover exact relative resolution, default ports, IPv6/IDN and malformed caller values.
     *
     * @return iterable<string, array{mixed, bool, string|null}>
     * @since 1.4.0
     */
    public static function references(): iterable
    {
        yield 'root relative' => ['/Page?x=Ab%2F+Y&x=2', true, 'https://example.test/Page?x=Ab%2F+Y&x=2'];
        yield 'base relative' => ['Page', true, 'https://example.test/shop/Page'];
        yield 'root' => ['/', true, 'https://example.test/'];
        yield 'query only' => ['?x=1&x=2', true, 'https://example.test/shop/?x=1&x=2'];
        yield 'empty query kept' => ['/Page?', true, 'https://example.test/Page?'];
        yield 'fragment removed' => ['/Page?x=1#Anchor', true, 'https://example.test/Page?x=1'];
        yield 'outer spaces' => [' https://OTHER.test:443/Page ', true, 'https://other.test/Page'];
        yield 'HTTP default port' => ['http://OTHER.test:80/Page', true, 'http://other.test/Page'];
        yield 'nondefault port' => ['https://other.test:8443/Page', true, 'https://other.test:8443/Page'];
        yield 'IPv6' => ['https://[2001:db8::1]:443/Case', true, 'https://[2001:db8::1]/Case'];
        yield 'unicode path' => ['/Київ/Назва', true, 'https://example.test/Київ/Назва'];
        yield 'generated external is path only' => ['https://other.test/Case?x=1&x=2', false, 'https://example.test/Case?x=1&x=2'];
        yield 'generated bare host has root' => ['https://other.test', false, 'https://example.test/'];
        foreach ([null, false, 42, [], new \stdClass(), '', ' ', '#only-fragment', '//other.test/Page',
            'javascript:alert(0)', 'data:text/plain,marker', 'ftp://other.test/File', 'https:/other.test/Page',
            'https://user:pass@other.test/Page', 'https://other.test:0/Page', 'https://other.test:65536/Page',
            'https://other.test./Page', 'https://0x7f000001/Page', '/\\other.test/Page', "\t/Page", "/Page\r\nX:marker", "https://example.test/\xC3\x28"] as $index => $invalid) {
            yield 'invalid-' . $index => [$invalid, true, null];
        }
    }

    /**
     * Language adjustment is a boundary operation and never rewrites inner segments/query text.
     *
     * @param string $url Validated automatic canonical.
     * @param string|null $language Selected prefix.
     * @param string $expected URI after adjustment.
     * @since 1.4.0
     */
    #[DataProvider('languages')]
    public function testLanguageBoundary(string $url, ?string $language, string $expected): void
    {
        self::assertSame($expected, CanonicalUrl::language($url, 'https://example.test', '/shop/', $language));
    }

    /**
     * Avoid duplicates and any untrusted prefix or off-installation rewrite.
     *
     * @return array<string, array{string, string|null, string}>
     * @since 1.4.0
     */
    public static function languages(): array
    {
        return [
            'inner segment remains' => ['https://example.test/shop/Category/uk/Case?x=/uk/', 'uk', 'https://example.test/shop/uk/Category/uk/Case?x=/uk/'],
            'existing prefix' => ['https://example.test/shop/uk/Case?x=1&x=2', 'uk', 'https://example.test/shop/uk/Case?x=1&x=2'],
            'no language' => ['https://example.test/shop/Case', null, 'https://example.test/shop/Case'],
            'invalid prefix' => ['https://example.test/shop/Case', '../other', 'https://example.test/shop/Case'],
            'outside base' => ['https://example.test/Outside', 'uk', 'https://example.test/Outside'],
            'foreign origin untouched' => ['https://other.test/shop/Case', 'uk', 'https://other.test/shop/Case'],
        ];
    }

    /**
     * Shared WWW/port normalization remains the authority policy for automatic metadata.
     *
     * @since 1.4.0
     */
    public function testWwwAndAmbiguousRegistrations(): void
    {
        Settings::$settings['seiger.settings.sSeo.manage_www'] = 2;
        self::assertSame('https://www.example.test/shop/CaseSensitive.html', $this->seo()->checkCanonical());
        Settings::$settings['seiger.settings.sSeo.manage_www'] = 0;
        Settings::$settings['seiger.settings.sSeo.redirect_trusted_origins'] = ['http://example.test', 'https://example.test'];
        self::assertSame('', $this->seo()->checkCanonical());
        Settings::$settings['seiger.settings.sSeo.redirect_trusted_origins'] = ['https://example.test:443'];
        self::assertSame('https://example.test/shop/CaseSensitive.html', $this->seo()->checkCanonical());
    }

    /**
     * Configured pagination names and malformed config do not change host/URI trust.
     *
     * @since 1.4.0
     */
    public function testPaginationNameAndPostInput(): void
    {
        Settings::$settings['seiger.settings.sSeo.paginates_get'] = 'p';
        Context::$request = Request::create('https://example.test/shop/Case', 'GET', ['p' => 2, 'tracking' => 'drop']);
        self::assertSame('https://example.test/shop/CaseSensitive.html?p=2', $this->seo()->checkCanonical());
        Settings::$settings['seiger.settings.sSeo.paginates_get'] = [];
        Context::$request = Request::create('https://example.test/shop/Case', 'GET', ['page' => 2]);
        self::assertSame('https://example.test/shop/CaseSensitive.html?page=2', $this->seo()->checkCanonical());
        Context::$request = Request::create('https://example.test/shop/Case', 'POST', ['page' => 2]);
        self::assertSame('https://manual.test/Keep', $this->seo(['canonical_url' => 'https://manual.test/Keep'])->checkCanonical());
    }

    /**
     * Build a real SEO instance with the same cached-document shape as getDocument produces.
     *
     * Language fixtures replace only optional-package selection, leaving the adapter
     * and language URI assembly real. Base-language cases execute the actual selector.
     *
     * @param array $fields Cached explicit SEO data.
     * @param string|null $language Optional selected visible language.
     * @return sSeo Real adapter with no site query required.
     * @since 1.4.0
     */
    private function seo(array $fields = [], ?string $language = null): sSeo
    {
        $seo = $language === null ? new sSeo() : $this->getMockBuilder(sSeo::class)->onlyMethods(['canonicalLanguage'])->getMock();
        if ($language !== null) { $seo->method('canonicalLanguage')->willReturn($language); }
        (new ReflectionProperty(sSeo::class, 'document'))->setValue($seo, $fields + ['id' => 2, 'lang' => 'base', 'resource_type' => 'document']);
        return $seo;
    }
}
