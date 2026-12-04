<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\LeagueRoster;

use SpeedPuzzling\Web\Results\ParticipantImportPlan;
use SpeedPuzzling\Web\Value\ParticipantImportRows;

/**
 * The participant import of one venue event of a league roster - the event's own planner's plan (update only).
 */
readonly final class LeagueRosterEventPlan
{
    public function __construct(
        public LeagueRosterEvent $event,
        public ParticipantImportRows $rows,
        public ParticipantImportPlan $plan,
    ) {
    }
}
