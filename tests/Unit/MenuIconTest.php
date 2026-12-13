<?php

namespace Seiger\sSeo\Tests\Unit;

use PHPUnit\Framework\TestCase;

/** The manager menu entry draws its icon from the Tabler set, which the 3.6 manager has, keeping Font Awesome without svg(). */
class MenuIconTest extends TestCase
{
    public function testMenuEntryUsesTablerIconWithFontAwesomeFallback(): void
    {
        $plugin = (string) file_get_contents(dirname(__DIR__, 2) . '/plugins/sSeoPlugin.php');
        $menu = substr($plugin, (int) strpos($plugin, "OnManagerMenuPrerender"));

        $this->assertStringContainsString("svg('tabler-chart-line'", $menu);
        $this->assertStringContainsString("function_exists('svg')", $menu);
        $this->assertStringContainsString("__('sSeo::global.icon')", $menu);
    }
}
