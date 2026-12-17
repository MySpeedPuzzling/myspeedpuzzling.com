<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\League;

use SpeedPuzzling\Web\Value\League\LeaguePlanGap;
use SpeedPuzzling\Web\Value\League\LeaguePlanVisibility;

/**
 * What the teams see of the puzzle plan at this moment, for its organisers (docs/features/leagues/puzzle-plan.md "Who sees
 * the plan") - decided by the same class that shows it to them, TeamPuzzlesNow.
 */
final readonly class LeaguePlanTeamsView
{
    /**
     * @param array<value-of<LeaguePlanGap>, int> $gaps why the other teams see none: reason => teams, only those that occur
     * @param array<string, list<string>> $toConfirm team id => participants whose player picked the name themselves, of
     *     the teams without a confirmed player (LeagueIdentity::participantsToConfirm()); empty while the plan is closed
     */
    public function __construct(
        public LeaguePlanVisibility $visibility,
        // Nothing is shown before the league's page is public
        public bool $leaguePublic,
        // Teams with a confirmed player that see a puzzle now, of all teams of the plan
        public int $seeing,
        public int $teams,
        public array $gaps = [],
        public array $toConfirm = [],
    ) {
    }
}
