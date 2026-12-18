<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\LeagueManage;

use DateTimeImmutable;

/**
 * A round the organiser may put into a league week (the weeks page, "Add these nights to my league"): of the league's
 * category, of an event in the league's home or one the organiser edits. Organiser-only: it names the round's puzzles.
 */
readonly final class LeagueCandidateRound
{
    /**
     * @param list<array{id: string, name: string}> $puzzles the round's puzzles (a pool for a pick round)
     */
    public function __construct(
        public string $roundId,
        public string $roundName,
        public DateTimeImmutable $startsAt,
        // RoundTimezone::resolve() of the round - the zone its day is read in
        public string $timezone,
        public string $competitionId,
        public string $competitionName,
        public bool $published,
        public array $puzzles,
        // It sits in a week of another league already
        public bool $inAnotherLeague = false,
        // false = played on one of the 7 days from $startsAt, which one is not known yet (RoundDay) - shown as its week
        public bool $dayKnown = true,
    ) {
    }

    /**
     * The local day the round is played on - what the weeks are matched by (as LeagueRounds::localDay()).
     */
    public function localDay(): DateTimeImmutable
    {
        $local = $this->startsAt->setTimezone(new \DateTimeZone($this->timezone));

        return new DateTimeImmutable($local->format('Y-m-d'), new \DateTimeZone('UTC'));
    }
}
