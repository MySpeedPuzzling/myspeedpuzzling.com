<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\League;

/**
 * One round mapped into a league week (SetLeagueWeeks, AddRoundsToLeague): for a league division (null = the league has
 * no divisions), optionally only the entries of one division of the round's event (null = every entry of the round),
 * a regular night or a make-up.
 */
final readonly class LeagueWeekRoundSetting
{
    public function __construct(
        public string $roundId,
        public null|string $leagueDivisionId = null,
        public null|string $competitionDivisionId = null,
        public bool $makeUp = false,
    ) {
    }

    /**
     * @return array{roundId: string, leagueDivisionId: null|string, competitionDivisionId: null|string, makeUp: bool}
     */
    public function toArray(): array
    {
        return [
            'roundId' => strtolower($this->roundId),
            'leagueDivisionId' => $this->leagueDivisionId === null ? null : strtolower($this->leagueDivisionId),
            'competitionDivisionId' => $this->competitionDivisionId === null ? null : strtolower($this->competitionDivisionId),
            'makeUp' => $this->makeUp,
        ];
    }
}
