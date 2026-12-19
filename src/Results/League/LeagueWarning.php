<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\League;

use SpeedPuzzling\Web\Value\League\LeagueWarningKind;

/**
 * One organiser warning (organiser view only - never public). `family` names the rule family of an `unknown_rule` / `rule_param_dropped`, `param` the dropped param.
 */
readonly final class LeagueWarning
{
    /**
     * @param list<string> $participantIds
     */
    public function __construct(
        public LeagueWarningKind $kind,
        public null|string $weekId = null,
        public null|string $entrantId = null,
        public null|string $roundId = null,
        public array $participantIds = [],
        public null|string $family = null,
        public null|string $param = null,
        // How many results the warning stands for (`result_without_division`, `event_division_not_mapped` - per night)
        public null|int $count = null,
    ) {
    }
}
