<?php

namespace Seiger\sSeo\Tests\Unit;

use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Exercise dependency operations that previously deprecated under PHP 8.6.
 *
 * These are real Illuminate/Carbon calls with fresh strings and objects. The
 * normal PHPUnit error handler stays active for warnings, notices, and deprecations.
 *
 * @since 1.4.0
 */
class DependencyCompatibilityTest extends TestCase
{
    /**
     * Preserve Unicode word boundaries in the backported studly conversion.
     *
     * @param string $input Attribute-like name with separators or Unicode whitespace.
     * @param string $expected Converted name used by Eloquent mutator lookup.
     * @since 1.4.0
     */
    #[DataProvider('names')]
    public function testStudlyConversion(string $input, string $expected): void
    {
        Str::flushCache();
        $this->assertSame($expected, Str::studly($input));
        $this->assertSame($expected, Str::studly($input));
    }

    /**
     * Cover empty, repeated, ASCII, and UTF-8 separators without the mbregex engine.
     *
     * @return array<string, array{string, string}> Conversion cases.
     * @since 1.4.0
     */
    public static function names(): array
    {
        return [
            'empty' => ['', ''],
            'attribute' => ['meta_title', 'MetaTitle'],
            'hyphens and repeats' => ['--meta__title--', 'MetaTitle'],
            'ASCII whitespace' => [" meta\t\ntitle\r ", 'MetaTitle'],
            'NBSP' => ["мета\u{00A0}назва", 'МетаНазва'],
            'em space' => ["ім’я\u{2003}ресурсу", 'Ім’яРесурсу'],
            'multibyte letters' => ['über_élan_назва', 'ÜberÉlanНазва'],
        ];
    }

    /**
     * Fresh mutable/immutable dates and clones must retain independent identities.
     *
     * Mutating a clone also exercises Carbon's constructed-object identity check.
     *
     * @since 1.4.0
     */
    public function testCarbonConstructionCloneAndMutation(): void
    {
        $original = new Carbon('2026-12-17 12:34:56', 'UTC');
        $clone = clone $original;
        $clone->year = 2027;
        $this->assertSame('2026-12-17 12:34:56', $original->format('Y-m-d H:i:s'));
        $this->assertSame('2027-12-17 12:34:56', $clone->format('Y-m-d H:i:s'));
        $this->assertNotSame($original, $clone);

        $immutable = CarbonImmutable::instance($original);
        $immutableClone = clone $immutable;
        $this->assertSame($immutable->format('c'), $immutableClone->format('c'));
        $this->assertNotSame($immutable, $immutableClone);
        $restored = unserialize(serialize($clone));
        $this->assertInstanceOf(Carbon::class, $restored);
        $restored->year = 2028;
        $this->assertSame(2028, $restored->year);
        $this->assertSame(2027, $clone->year);
    }
}
