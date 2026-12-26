<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use DateTimeImmutable;
use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Value\GeneratedRoundName;
use SpeedPuzzling\Web\Value\RoundCategory;
use SpeedPuzzling\Web\Value\RoundPuzzleReveal;

readonly final class AddCompetitionRound
{
    public function __construct(
        public UuidInterface $roundId,
        public string $competitionId,
        public string $name,
        // null = no limit given (only the import of an organizer's results sheet)
        public null|int $minutesLimit,
        // The instant (UTC); the organiser typed it as local time in $timezone
        public DateTimeImmutable $startsAt,
        public string $timezone,
        public null|string $badgeBackgroundColor,
        public null|string $badgeTextColor,
        public RoundCategory $category = RoundCategory::Solo,
        public null|string $resultsLink = null,
        // Minutes after the start when the round's secret puzzles with an automatic reveal come out (RoundPuzzleReveal)
        public int $revealDelayMinutes = RoundPuzzleReveal::DEFAULT_DELAY_MINUTES,
        // The expected size of a team round's teams (CompetitionRound::TEAM_SIZE_MIN..TEAM_SIZE_MAX), null = not set;
        // ignored for solo and pair rounds
        public null|int $teamSize = null,
        // false = only the day is known, $startsAt is noon of it (CompetitionRound::$startTimeKnown)
        public bool $startTimeKnown = true,
        // Minutes after the stopwatch start with "Reveal the puzzles" ticked when the round's secret puzzles with a
        // stopwatch reveal come out (RoundPuzzleReveal::stopwatchRevealAt()) - 0 = at the start
        public int $stopwatchRevealDelayMinutes = RoundPuzzleReveal::DEFAULT_STOPWATCH_DELAY_MINUTES,
        // false = played on one of the 7 days from $startsAt, which one is not known yet (CompetitionRound::$dayKnown)
        public bool $dayKnown = true,
        // What $name says when we made it ourselves (the event wizard), null = somebody typed it
        public null|GeneratedRoundName $generatedName = null,
    ) {
    }
}
