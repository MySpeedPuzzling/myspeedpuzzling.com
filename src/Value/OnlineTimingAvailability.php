<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Query\EventIsOnline;

/**
 * Whether a round can use online timing (docs/features/online-competitions/README.md): a round of an online event
 * (EventIsOnline - an edition by its series) with a time limit whose entries solve the round's one puzzle (not a
 * pick-K-of-N round). Solo, pair and team rounds alike (join-link.md §3.3: a pair/team competes on one online entry,
 * keyed by its captain's member row - OnlineEntryHolder). The one rule:
 * the "Online timing" page says why not, EnableOnlineRound refuses (OnlineTimingNotAvailable), and the changes that
 * would break it for a round using online timing are refused (OnlineTimingInUse).
 */
enum OnlineTimingAvailability: string
{
    case Available = 'available';
    case InPersonEvent = 'in_person_event';
    // A round whose entries pick some of its puzzles (RoundPuzzleFormat::Pick, competition toolkit A2) - the compete
    // page, its evidence and its review are built around one puzzle
    case PickFormat = 'pick_format';
    // A round without a time limit (a past or imported event, or a copy of one) - the online clock ends the round at its limit
    case NoTimeLimit = 'no_time_limit';

    public static function ofRound(CompetitionRound $round): self
    {
        return self::of(EventIsOnline::of($round->competition), $round->category, $round->puzzleFormat, $round->minutesLimit !== null);
    }

    /**
     * The category no longer decides (every category can use online timing) - kept in the signature for the callers
     */
    public static function of(bool $competitionIsOnline, RoundCategory $category, RoundPuzzleFormat $puzzleFormat = RoundPuzzleFormat::Total, bool $hasTimeLimit = true): self
    {
        if ($competitionIsOnline === false) {
            return self::InPersonEvent;
        }

        if ($puzzleFormat !== RoundPuzzleFormat::Total) {
            return self::PickFormat;
        }

        if ($hasTimeLimit === false) {
            return self::NoTimeLimit;
        }

        return self::Available;
    }

    public function isAvailable(): bool
    {
        return $this === self::Available;
    }
}
