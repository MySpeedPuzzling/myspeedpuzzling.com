<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\LeagueManage;

use DateTimeImmutable;
use SpeedPuzzling\Web\Value\RoundPuzzleFormat;

/**
 * One night of a league as the league wizard reads it (GetLeagueWizardState): a round mapped into a week, for a
 * division (null = no divisions), with its event, start, limit, format and puzzles.
 */
final readonly class LeagueWizardNightState
{
    /**
     * @param list<string> $puzzleIds the round's puzzles in their order
     * @param list<string> $puzzleNames the same, "name (pieces)" - organiser pages only
     */
    public function __construct(
        public string $weekId,
        public int $week,
        public string $roundId,
        public string $roundName,
        public string $competitionId,
        public string $competitionName,
        public bool $competitionDraft,
        public DateTimeImmutable $startsAt,
        public string $timezone,
        public null|int $minutesLimit,
        public null|string $divisionId,
        public bool $makeUp,
        public RoundPuzzleFormat $puzzleFormat,
        public null|int $puzzlesToSolve,
        public array $puzzleIds,
        public array $puzzleNames = [],
    ) {
    }
}
