<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;

/**
 * One of an organisation's online events as its online venue sees it (GetVenueEvents, docs/features/
 * online-competitions/venue.md §3): the event, its first round with online timing, and the window the venue lets
 * people check in to it.
 */
readonly final class VenueEvent
{
    /**
     * @param list<VenueTeamRound> $teamRounds its pair and team rounds that have not started, by start
     */
    public function __construct(
        public string $competitionId,
        public string $name,
        public string $firstRoundId,
        public DateTimeImmutable $firstStartsAt,
        public DateTimeImmutable $opensAt,
        public DateTimeImmutable $closesAt,
        // The clock of a round with online timing has started
        public bool $hasBegun = false,
        // The clock of every one of them has ended - people may still look back, nobody arrives for it any more
        public bool $isFinished = false,
        // Its first online round's time zone (RoundTimezone), and whether that is only assumed
        public string $timezone = 'UTC',
        public bool $timezoneAssumed = false,
        // Whether the organiser set the hour of that start, not only its day
        public bool $startTimeKnown = true,
        // Its page: an edition's needs its series' slug too
        public null|string $slug = null,
        public bool $isEdition = false,
        public null|string $seriesSlug = null,
        public array $teamRounds = [],
        // No individual round: whoever checks in plays with somebody
        public bool $teamsOnly = false,
    ) {
    }

    public function teamRound(string $roundId): null|VenueTeamRound
    {
        return array_find($this->teamRounds, static fn (VenueTeamRound $round): bool => $round->id === strtolower($roundId));
    }
}
