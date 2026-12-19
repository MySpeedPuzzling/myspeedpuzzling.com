<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * A host's answer to a report of a lounge message (venue-parts.md §4 "Moderation", block 4): Delete (the message goes),
 * Keep (it stays), Remove the person (the message goes and its writer is taken out of the lounge).
 */
enum OnlineMessageReportAnswer: string
{
    case Deleted = 'deleted';
    case Kept = 'kept';
    case Removed = 'removed';
}
