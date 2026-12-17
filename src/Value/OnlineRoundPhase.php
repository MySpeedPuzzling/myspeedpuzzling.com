<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value;

/**
 * Where a round stands on the event's "Online timing" page (docs/features/organizer-pages.md "The online pages") - one
 * word a round (`online_rounds.links.rounds.phase.<value>`), decided by OnlineTimingRounds.
 */
enum OnlineRoundPhase: string
{
    // The round does not use online timing
    case NotUsed = 'not_used';
    case ToCome = 'to_come';
    // Starts today, or its planned time has passed and its clock never ran
    case Due = 'due';
    case CountingDown = 'counting_down';
    case Running = 'running';
    // Over, with results nobody has confirmed
    case ToReview = 'to_review';
    case Finished = 'finished';

    public function isLive(): bool
    {
        return $this === self::CountingDown || $this === self::Running;
    }

    public function isBeforeTheStart(): bool
    {
        return $this === self::ToCome || $this === self::Due;
    }
}
