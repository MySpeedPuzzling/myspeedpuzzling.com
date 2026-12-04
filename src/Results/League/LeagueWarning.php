<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\League;

use SpeedPuzzling\Web\Value\League\LeagueWarningKind;

/**
 * One organiser warning (organiser view only - never public).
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
    ) {
    }
}
