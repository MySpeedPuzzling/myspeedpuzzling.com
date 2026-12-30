<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * What "Yes, the same" after a scanned barcode came to (SamePuzzleAnswer).
 */
enum SamePuzzleOutcome
{
    /** The two are one puzzle now - merged at once, or by somebody else meanwhile */
    case Joined;
    /** The report waits for a moderator */
    case Reported;
    /** A report of exactly these two waits already */
    case ReportedAlready;
    /** Not for the player alone to say: nothing was stored, the window asks to send it to a moderator */
    case NeedsModerator;
}
