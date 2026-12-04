<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\League;

/**
 * One round mapped into a league week (SetLeagueWeeks, AddRoundsToLeague): for a league division (null = the league has
 * no divisions), a regular night or a make-up. A shared round (both divisions in one room) is mapped once per league
 * division; the team's division decides which table an entry counts in.
 */
final readonly class LeagueWeekRoundSetting
{
    public function __construct(
        public string $roundId,
        public null|string $leagueDivisionId = null,
        public bool $makeUp = false,
    ) {
    }

    /**
     * @return array{roundId: string, leagueDivisionId: null|string, makeUp: bool}
     */
    public function toArray(): array
    {
        return [
            'roundId' => strtolower($this->roundId),
            'leagueDivisionId' => $this->leagueDivisionId === null ? null : strtolower($this->leagueDivisionId),
            'makeUp' => $this->makeUp,
        ];
    }
}
