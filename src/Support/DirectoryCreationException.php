<?php

namespace Seiger\sSeo\Support;

/**
 * Signal that a required local directory could not be established before a file write.
 *
 * Native diagnostics are retained as the previous exception for server logging;
 * manager callers should display only a fixed translated message.
 *
 * @since 1.4.0
 */
class DirectoryCreationException extends \RuntimeException
{
}
