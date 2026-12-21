<?php

namespace Seiger\sSeo\Support;

/** Reject an obsolete global editor state without staging config or clearing CMS cache. @since 1.4.0 */
class SettingsConflictException extends SettingsWriteException
{
}
