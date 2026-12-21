<?php

namespace Seiger\sSeo\Tests\Unit;

use EvolutionCMS\Core;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Seiger\sSeo\Support\RedirectTarget;

/**
 * Check destination syntax and acceptance by the actual supported Core guard.
 *
 * These are string decisions only: no HTTP, DNS, filesystem or CMS bootstrap.
 *
 * @since 1.4.0
 */
class RedirectTargetTest extends TestCase
{
    /**
     * Preserve destination bytes after outer-space trimming and retain Core compatibility.
     *
     * @param string $input Form or stored target.
     * @param string $expected Emittable reference.
     * @since 1.4.0
     */
    #[DataProvider('accepted')]
    public function testAcceptedTarget(string $input, string $expected): void
    {
        self::assertSame($expected, RedirectTarget::normalize($input));
        $core = (new ReflectionClass(Core::class))->newInstanceWithoutConstructor();
        self::assertTrue($core->isWeblinkRedirectTarget($expected, 'https://example.test/shop/'));
        self::assertSame($expected, RedirectTarget::normalize($expected));
    }

    /**
     * Cover relative references, HTTP(S), IP/ports, fragments and opaque URI data.
     *
     * @return iterable<string, array{string, string}> Valid references.
     * @since 1.4.0
     */
    public static function accepted(): iterable
    {
        foreach (['/', '/Destination', 'Destination', '0', './Page', '../Page', '../../Page',
            '/shop/Київ', '?Page=2&Page=3', '#Section', '/Path:Segment',
            '/CaseSensitive/AbC?X=1&X=2&token=Ab%2F+Y#Part',
            '/encoded%20space/%25/%5c/%2F', '%2F%2Fpartner.test/Path',
            '/Page?entity=&amp;&quoted=%22&encoded=%250d',
            'https://partner.test', 'http://partner.test/Offer', 'https://partner.test/Offer#Part',
            'HTTPS://PARTNER.TEST:443/CaseSensitive?x=Ab%2f+Y&x=2#Part',
            'https://partner.test:8443/path', 'https://example.test:1/path',
            'https://partner.test:65535/path', 'https://198.51.100.8/Path',
            'http://[2001:db8::2]:8080/Path', 'https://xn--e1afmkfd.test/Path',
            'https://partner.test/%D0%9A%D0%B8%D1%97%D0%B2?x=%252f%252f',
            'https://partner.test/Offer?entity=&amp;&x=%250d#Fragment'] as $value) {
            yield $value => [$value, $value];
        }
        yield 'outer spaces only' => ['  https://partner.test/Case?X=Ab%2F+Y#Section  ', 'https://partner.test/Case?X=Ab%2F+Y#Section'];
    }

    /**
     * Reject malformed destinations without invoking casts or parser repairs.
     *
     * @param mixed $input Invalid request or legacy value.
     * @since 1.4.0
     */
    #[DataProvider('rejected')]
    public function testRejectedTarget(mixed $input): void
    {
        self::assertNull(RedirectTarget::normalize($input));
    }

    /**
     * Exercise type confusion, schemes, authority ambiguity and header controls.
     *
     * @return iterable<string, array{mixed}> Invalid references, never followed.
     * @since 1.4.0
     */
    public static function rejected(): iterable
    {
        foreach ([null, false, true, 0, 1.5, [], ['/target'], new \stdClass(), '', ' ',
            '//partner.test/Offer', '///partner.test', 'https:partner.test', 'http:/partner.test', 'https:///partner.test',
            'javascript:marker', 'JaVaScRiPt:marker', 'data:text/plain,marker', 'file:///fixture', 'ftp://partner.test/file',
            'mailto:user@example.test', 'tel:123', 'https://user:pass@partner.test/', 'https://user@partner.test/',
            'https://example.test@partner.test/', 'https://%65xample.test/', 'https://partner.test:0/',
            'https://partner.test:65536/', 'https://partner.test:abc/', 'https://[invalid]/',
            'http://127.1/', 'http://2130706433/', 'http://0x7f000001/', 'http://0177.0.0.1/',
            'https://bad..test/', 'https://-bad.test/', 'https://partner.test./', 'https://приклад.test/',
            'https://partner.test/Київ', 'https://partner.test/path with space', '/has space',
            '/path\\segment', '/\\partner.test/', '\\partner.test', 'https://partner.test\\@other.test/',
            '/literal<markup>', '/literal"quote', '/literal`tick', '/literal{brace}', '/literal|bar', '/literal^caret',
            '/bad%', '/bad%0', '/bad%GG', '/bad%2G', '1:relative', "invalid\xff"] as $index => $value) {
            yield "lexical-$index" => [$value];
        }
        foreach ([...range(0, 32), 127] as $control) {
            yield "raw-$control" => ['/Page' . chr($control) . 'part'];
            if ($control !== 32) {
                $encoded = sprintf('%%%02x', $control);
                yield "local-percent-$control" => ['/Page?x=' . $encoded];
                yield "external-percent-$control" => ['https://partner.test/Offer#' . strtoupper($encoded)];
            }
        }
        yield 'leading newline' => ["\n/Path"];
        yield 'trailing tab' => ["/Path\t"];
    }
}
