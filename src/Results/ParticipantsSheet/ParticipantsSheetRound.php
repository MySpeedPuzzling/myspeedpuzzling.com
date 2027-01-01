<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\ParticipantsSheet;

use SpeedPuzzling\Web\Results\RoundDivision;
use SpeedPuzzling\Web\Results\RoundPuzzleFormatView;
use SpeedPuzzling\Web\Value\TableLabels;
use DateTimeImmutable;

/**
 * One round of the event, a tab of the participants spreadsheet (ParticipantsSheetState).
 */
readonly final class ParticipantsSheetRound implements \JsonSerializable
{
    /**
     * @param array{liveEntry: string, resultsDesk: string, seating: null|string, edit: string} $urls
     * @param list<RoundDivision> $divisions the divisions the round uses, in the event's order - the JSON's `divisions`,
     *                                       absent for a round without them (shared-puzzles-and-divisions.md §3.4)
     * @param array<string, string> $plannedPuzzles
     */
    public function __construct(
        public string $id,
        public string $name,
        // RoundCategory value: solo | duo | team
        public string $category,
        // The organiser's expected team size - team rounds only (CompetitionRound::$teamSize)
        public null|int $teamSize,
        public DateTimeImmutable $startsAt,
        // The zone startsAt is shown in (RoundTimezone)
        public string $timezone,
        // Its stopwatch ran, or its start has passed - the results columns show by default from then on
        public bool $started,
        // What the round is shown in on the event pages (RoundBadgeColor)
        public string $color,
        public string $textColor,
        public bool $tableNumbersOff,
        // The piece count of the round's puzzle when it has exactly one
        public null|int $piecesCount,
        public bool $resultsPublished,
        public array $urls,
        // A `pick` round's format (competition toolkit A4) - the JSON's `puzzleFormat`, absent while null
        public null|RoundPuzzleFormatView $puzzleFormat = null,
        public array $divisions = [],
        // The names of the round's table numbers (table-labels-and-plates.md) - the JSON's `tableLabels`, absent while null
        public null|TableLabels $tableLabels = null,
        // A night of a league nobody advances from (RoundIsLeagueNight): no Qualified column while nobody is marked - the
        // JSON's `leagueNight`, absent otherwise
        public bool $isLeagueNight = false,
        // A league night's planned puzzles (entry ref => round puzzle id) - the JSON's `plannedPuzzles`, absent while none
        public array $plannedPuzzles = [],
        // How many people it takes where people choose their rounds - the JSON's `registrationCapacity`, absent while null
        public null|int $registrationCapacity = null,
        // One person registers the whole pair or team (CompetitionRound::$registersWholeTeams), and that many of them fit in -
        // the JSON's `wholeTeams: true`, absent otherwise
        public bool $registersWholeTeams = false,
    ) {
    }

    /**
     * @return array{id: string, name: string, category: string, teamSize: null|int, startsAt: string, timezone: string, started: bool, color: string, textColor: string, tableNumbersOff: bool, piecesCount: null|int, resultsPublished: bool, urls: array{liveEntry: string, resultsDesk: string, seating: null|string, edit: string}, puzzleFormat?: RoundPuzzleFormatView, divisions?: list<RoundDivision>, tableLabels?: list<string>, leagueNight?: true, plannedPuzzles?: array<string, string>, registrationCapacity?: int, wholeTeams?: true}
     */
    public function jsonSerialize(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'category' => $this->category,
            'teamSize' => $this->teamSize,
            'startsAt' => $this->startsAt->format(DateTimeImmutable::ATOM),
            'timezone' => $this->timezone,
            'started' => $this->started,
            'color' => $this->color,
            'textColor' => $this->textColor,
            'tableNumbersOff' => $this->tableNumbersOff,
            'piecesCount' => $this->piecesCount,
            'resultsPublished' => $this->resultsPublished,
            'urls' => $this->urls,
            ...($this->puzzleFormat !== null ? ['puzzleFormat' => $this->puzzleFormat] : []),
            ...($this->divisions !== [] ? ['divisions' => $this->divisions] : []),
            ...($this->tableLabels !== null ? ['tableLabels' => $this->tableLabels->labels] : []),
            ...($this->isLeagueNight ? ['leagueNight' => true] : []),
            ...($this->plannedPuzzles !== [] ? ['plannedPuzzles' => $this->plannedPuzzles] : []),
            ...($this->registrationCapacity !== null ? ['registrationCapacity' => $this->registrationCapacity] : []),
            ...($this->registersWholeTeams ? ['wholeTeams' => true] : []),
        ];
    }
}
