<?php

namespace Seiger\sSeo\Support;

/**
 * Report a failed settings transaction without exposing filesystem diagnostics to managers.
 *
 * The previous exception retains the diagnostic for server-side inspection.
 *
 * @since 1.4.0
 */
class SettingsWriteException extends \RuntimeException
{
}
