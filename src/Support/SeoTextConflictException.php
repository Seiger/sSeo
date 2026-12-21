<?php

namespace Seiger\sSeo\Support;

/**
 * Reject a missing/stale editor version without replacing the current file.
 *
 * The manager returns its submitted text as a scoped draft. This is an optimistic
 * edit conflict, not an access decision or a request to force an overwrite.
 *
 * @since 1.4.0
 */
class SeoTextConflictException extends SeoTextWriteException
{
}
