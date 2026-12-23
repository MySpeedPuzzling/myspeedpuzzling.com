<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;
use SpeedPuzzling\Web\Value\TableLabels;

/**
 * One round of an event as the official results tools need it (GetRoundResultsOverview): when it runs, its stopwatch,
 * whether its results are published, and how far result entry and seating are - "Tables: 180 / 200 assigned"
 * (entriesWithTableNumber / entriesTotal), unless the organiser switched table numbers off for the round - and whether
 * the round's management pages show that line now (SeatingReadiness, `tablesReadiness` in the JSON).
 */
readonly final class RoundResultsOverview implements \JsonSerializable
{
    public function __construct(
        public string $roundId,
        public string $name,
        /** RoundCategory value: solo | duo | team */
        public string $category,
        public DateTimeImmutable $startsAt,
        // null = no limit given (CompetitionRound::$minutesLimit)
        public null|int $minutesLimit,
        public null|string $slug,
        // The stopwatch at the moment the overview was read (RoundStopwatchStatus::at()): null | scheduled | running |
        // stopped - a scheduled start that has passed is running already
        public null|string $stopwatchStatus,
        public null|DateTimeImmutable $stopwatchStartedAt,
        public null|DateTimeImmutable $stopwatchStoppedAt,
        public null|DateTimeImmutable $resultsPublishedAt,
        public null|DateTimeImmutable $resultsFirstPublishedAt,
        public bool $tableNumbersOff,
        public int $puzzlesCount,
        // The piece count of the round's puzzle when it has exactly one - unfinished results place fewer pieces
        public null|int $piecesCount,
        public int $entriesTotal,
        public int $entriesWithTableNumber,
        public int $entriesWithResult,
        public int $entriesQualified,
        public bool $competitionIsOnline = false,
        // The seating step "Tables: x / y assigned - recommended before the round starts" shows (SeatingReadiness)
        public bool $showsTablesReadiness = false,
        // People put into the round who wait on the event's waitlist - not entries until the organiser gives them a spot
        public int $peopleOnWaitlist = 0,
        // How the round's puzzles are solved (RoundPuzzleFormat value: total | pick) and K for `pick` - competition
        // toolkit A2
        public string $puzzleFormat = 'total',
        public null|int $puzzlesToSolve = null,
        // The `pick` round's format with its puzzles (RoundPuzzleFormats, the round state only) - the JSON's
        // `puzzleFormat`, absent while null
        public null|RoundPuzzleFormatView $puzzleFormatView = null,
        // Secret puzzles still hidden although the round's time is over, because its stopwatch never started with
        // "Reveal" ticked (RoundPuzzleReveal::Stopwatch without a moment - competition toolkit G3, A §4.4): the desk's
        // notice and the publish dialog's "Also reveal" offer. The JSON's `stopwatchRevealMissed`, absent while 0
        public int $stopwatchRevealMissed = 0,
        /** @var list<RoundDivision> the divisions the round uses (shared-puzzles-and-divisions.md D2) - the JSON's `divisions`, absent while none */
        public array $divisions = [],
        // The names of the round's table numbers (table-labels-and-plates.md) - the JSON's `tableLabels`, absent while null
        public null|TableLabels $tableLabels = null,
        // A night of a league nobody advances from (RoundIsLeagueNight): the desk leaves "Qualified" out while nobody is
        // marked - the JSON's `leagueNight`, absent otherwise
        public bool $isLeagueNight = false,
        // The round's own zone (RoundTimezone::resolve()): its day is the one at the venue, whatever device reads it -
        // the JSON's `timezone`
        public null|string $timezone = null,
        // Extra time after the limit of an online round (docs/features/online-competitions/extra-time.md) - the JSON's
        // `extraMinutes`, absent while off: the desk offers the "Extra time" mark then, the export its column
        public null|int $extraMinutes = null,
    ) {
    }

    public function withPuzzleFormat(RoundPuzzleFormatView $view): self
    {
        return clone($this, ['puzzleFormatView' => $view]);
    }

    /**
     * Every entry has a table number, or the round does not use them.
     */
    public function isSeated(): bool
    {
        return $this->tableNumbersOff || $this->entriesWithTableNumber >= $this->entriesTotal;
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        $json = [
            'id' => $this->roundId,
            'name' => $this->name,
            'category' => $this->category,
            'startsAt' => $this->startsAt->format(DateTimeImmutable::ATOM),
            'minutesLimit' => $this->minutesLimit,
            'slug' => $this->slug,
            'stopwatch' => [
                'status' => $this->stopwatchStatus,
                'startedAt' => $this->stopwatchStartedAt?->format(DateTimeImmutable::ATOM),
                'stoppedAt' => $this->stopwatchStoppedAt?->format(DateTimeImmutable::ATOM),
            ],
            'resultsPublished' => $this->resultsPublishedAt !== null,
            'resultsPublishedAt' => $this->resultsPublishedAt?->format(DateTimeImmutable::ATOM),
            'resultsFirstPublishedAt' => $this->resultsFirstPublishedAt?->format(DateTimeImmutable::ATOM),
            'tableNumbersOff' => $this->tableNumbersOff,
            'puzzlesCount' => $this->puzzlesCount,
            'piecesCount' => $this->piecesCount,
            'entries' => [
                'total' => $this->entriesTotal,
                'withTableNumber' => $this->entriesWithTableNumber,
                'withResult' => $this->entriesWithResult,
                'qualified' => $this->entriesQualified,
            ],
            'seated' => $this->isSeated(),
            'tablesReadiness' => $this->showsTablesReadiness,
        ];

        // Only on a `pick` round of the round state (R-review-and-plan.md §1.8) - every other answer is unchanged
        if ($this->puzzleFormatView !== null) {
            $json['puzzleFormat'] = $this->puzzleFormatView;
        }

        // Only on a round whose secret puzzles missed the stopwatch start (a count - labels and names stay where they were)
        if ($this->stopwatchRevealMissed > 0) {
            $json['stopwatchRevealMissed'] = $this->stopwatchRevealMissed;
        }

        // The zone the round's day is shown in - a display's and a competitor page's overview are read without it
        if ($this->timezone !== null) {
            $json['timezone'] = $this->timezone;
        }

        // Only on a round that uses divisions - every other answer is unchanged (RoundResultsStateGoldenTest)
        if ($this->divisions !== []) {
            $json['divisions'] = $this->divisions;
        }

        // Only on a round with table labels - every other answer is unchanged (RoundResultsStateGoldenTest)
        if ($this->tableLabels !== null) {
            $json['tableLabels'] = $this->tableLabels->labels;
        }

        // Only on a night of a league - every other answer is unchanged (RoundResultsStateGoldenTest)
        if ($this->isLeagueNight) {
            $json['leagueNight'] = true;
        }

        // Only for a round with extra time - the same
        if ($this->extraMinutes !== null) {
            $json['extraMinutes'] = $this->extraMinutes;
        }

        return $json;
    }
}
