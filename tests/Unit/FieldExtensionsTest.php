<?php

namespace Seiger\sSeo\Tests\Unit;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use Seiger\sSeo\Support\FieldExtensions;

/**
 * Verify the public resource extension context and listener failure isolation.
 *
 * @since 1.4.0
 */
class FieldExtensionsTest extends TestCase
{
    /** Expose only the five public values and the edited identity. @since 1.4.0 */
    public function testListenersGetTheResourceAndTheCurrentValuesOnly(): void
    {
        $seen = [];
        $listeners = [function (array $params) use (&$seen) {
            $seen[] = $params;

            return '<p>first</p>';
        }];
        $html = FieldExtensions::render([
            'id' => 9, 'resource_id' => '42', 'resource_type' => 'product', 'lang' => 'uk', 'domain_key' => 'shop',
            'meta_title' => 'Купити квартиру', 'meta_description' => null, 'priority' => '0.5', '__env' => new \stdClass(),
        ], fn () => $listeners);

        $this->assertSame('<p>first</p>', $html);
        $this->assertSame([[
            'resource_id' => 42,
            'resource_type' => 'product',
            'lang' => 'uk',
            'domain_key' => 'shop',
            'fields' => ['meta_title' => 'Купити квартиру', 'meta_description' => '', 'meta_keywords' => '', 'canonical_url' => '', 'robots' => ''],
        ]], $seen);
    }

    /**
     * A domain with no row of its own shows the default domain's values; the hook still
     * names the domain being edited, not the row's.
     */
    /** Keep the edited site when another site supplies the visible fields. @since 1.4.0 */
    public function testANonDefaultDomainWithoutItsOwnRowIsReportedAsItself(): void
    {
        $defaultRow = ['id' => 7, 'resource_id' => 42, 'resource_type' => 'document', 'domain_key' => 'default', 'lang' => 'base', 'meta_title' => 'Shared title'];
        $vars = FieldExtensions::identify($defaultRow, 42, 'document', 'shop');
        $context = FieldExtensions::context($vars);

        $this->assertSame('shop', $context['domain_key']);
        $this->assertSame(42, $context['resource_id']);
        $this->assertSame('Shared title', $context['fields']['meta_title']);
        $this->assertSame(7, $vars['id']);
    }

    /** Pass resource identity even before the first SEO row exists. @since 1.4.0 */
    public function testAResourceWithoutAnyRowStillNamesItself(): void
    {
        $context = FieldExtensions::context(FieldExtensions::identify(['lang' => 'en'], 5, 'product', 'shop'));

        $this->assertSame(['resource_id' => 5, 'resource_type' => 'product', 'lang' => 'en', 'domain_key' => 'shop'], array_slice($context, 0, 4, true));
    }

    /** Use manager defaults when optional context values are empty. @since 1.4.0 */
    public function testDefaultsForMissingValues(): void
    {
        $context = FieldExtensions::context(['resource_id' => 7, 'lang' => '', 'resource_type' => ' ']);

        $this->assertSame(['resource_id' => 7, 'resource_type' => 'document', 'lang' => 'base', 'domain_key' => 'default'], array_slice($context, 0, 4, true));
    }

    /** Skip extension discovery before the CMS assigns an ID. @since 1.4.0 */
    public function testNoResourceCallsNoListener(): void
    {
        $called = false;
        $html = FieldExtensions::render(['meta_title' => 'x'], function () use (&$called) {
            $called = true;

            return [fn () => '<p>never</p>'];
        });

        $this->assertSame('', $html);
        $this->assertFalse($called);
    }

    /** Join only rendered HTML in listener order. @since 1.4.0 */
    public function testOnlyNonEmptyStringsAreShownInOrder(): void
    {
        $this->assertSame("<a>1</a>\n<b>2</b>", FieldExtensions::join(['<a>1</a>', null, '  ', 5, ['x'], false, '<b>2</b>']));
        $this->assertSame('', FieldExtensions::join(false));
        $this->assertSame('<i>one</i>', FieldExtensions::join('<i>one</i>'));
    }

    /** Continue rendering when one extension throws. @since 1.4.0 */
    public function testAFailingListenerIsSkippedAndTheOnesAroundItStillShow(): void
    {
        $calls = [];
        $listeners = [
            function () use (&$calls) { $calls[] = 'before'; return '<p>before</p>'; },
            function () use (&$calls) { $calls[] = 'broken'; throw new RuntimeException('listener bug'); },
            function () use (&$calls) { $calls[] = 'after'; return '<p>after</p>'; },
        ];
        $html = FieldExtensions::render(['resource_id' => 1], fn () => $listeners);

        $this->assertSame("<p>before</p>\n<p>after</p>", $html);
        $this->assertSame(['before', 'broken', 'after'], $calls);
    }

    /** Leave the main fields usable when extension discovery fails. @since 1.4.0 */
    public function testListenersThatCannotBeListedGiveNoBlockButNoError(): void
    {
        $html = FieldExtensions::render(['resource_id' => 1], function () {
            throw new RuntimeException('no dispatcher');
        });

        $this->assertSame('', $html);
    }
}
