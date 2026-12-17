<?php

namespace Seiger\sLang\Facades;

/**
 * Stand in for the optional sLang facade in one separate PHPUnit process.
 *
 * @since 1.4.0
 */
final class sLang
{
    public static int $calls = 0;

    /**
     * Return fixed server-configured locales, independently of request data.
     *
     * @return array Configured locale fixture, including values to normalize.
     * @since 1.4.0
     */
    public static function langConfig(): array
    {
        self::$calls++;
        return [' uk ', 'en-US', '', ['bad']];
    }
}
