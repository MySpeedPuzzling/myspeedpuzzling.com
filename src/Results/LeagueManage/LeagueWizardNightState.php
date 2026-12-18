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
     * @param array<string, string> $puzzleRows round puzzle id → puzzle id
     * @param list<string> $secretPuzzleIds those of them kept secret on this night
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
        public bool $editable = true,
        /** The place it is played at (an event holding several places, J16) - null = the event is the place */
        public null|string $place = null,
        /** The side that plays here - null = none */
        public null|string $sideId = null,
        public array $secretPuzzleIds = [],
        public array $puzzleRows = [],
        /** false = played on one of the 7 days from its start, which one is not known yet (RoundDay) */
        public bool $dayKnown = true,
    ) {
    }

    /**
     * The puzzles not kept secret on this night, by their place in $puzzleIds
     *
     * @return array<int, string>
     */
    public function openPuzzleIds(): array
    {
        return array_diff($this->puzzleIds, $this->secretPuzzleIds);
    }

    /**
     * A night of an event the viewer may not COMPETITION_EDIT (a league may hold nights of events outside its home):
     * its puzzles are never named nor counted as the viewer's, a draft event's name is not shown - the wizard leaves it
     * as it is (LeagueWizardPages::state())
     */
    public function managedBySomeoneElse(): self
    {
        return new self(
            weekId: $this->weekId,
            week: $this->week,
            roundId: $this->roundId,
            roundName: $this->competitionDraft ? '' : $this->roundName,
            competitionId: $this->competitionId,
            competitionName: $this->competitionDraft ? '' : $this->competitionName,
            competitionDraft: $this->competitionDraft,
            startsAt: $this->startsAt,
            timezone: $this->timezone,
            minutesLimit: $this->minutesLimit,
            divisionId: $this->divisionId,
            makeUp: $this->makeUp,
            puzzleFormat: $this->puzzleFormat,
            puzzlesToSolve: $this->puzzlesToSolve,
            puzzleIds: [],
            puzzleNames: [],
            editable: false,
            place: $this->place,
            sideId: $this->sideId,
        );
    }
}
