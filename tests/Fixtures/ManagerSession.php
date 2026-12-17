<?php

namespace Seiger\sSeo\Tests\Fixtures\ManagerSession;

/**
 * Supply flash data to the production script without a session store or CMS.
 *
 * @since 1.4.0
 */
final class Flash
{
    /** @var array<string, string> Flash messages for the current render test. */
    public static array $messages = [];
}

/**
 * Resolve only the fixture flash data inside the compiled Blade namespace.
 *
 * @param string $key Success or error flash key requested by the real script.
 * @return string|null Message text, or null when no flash message is present.
 * @since 1.4.0
 */
function session(string $key): ?string
{
    return Flash::$messages[$key] ?? null;
}
