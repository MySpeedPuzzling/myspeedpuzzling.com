<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\League;

use DateTimeImmutable;
use SpeedPuzzling\Web\Value\RoundDay;
use SpeedPuzzling\Web\Value\RoundTimezone;

/**
 * One round in a league week as the pages list it. `published` = its results are published; `outsideHome` = its event
 * is not under the league's home (labelled with the event, never refused - J16). `readAsOrganiser` = this viewer may
 * `COMPETITION_EDIT` its event, so the organiser view reads its unpublished results too (plan §3.4); otherwise it is
 * read as public - published results only - and labelled. Always false in the public view.
 */
readonly final class LeagueViewRound
{
    public function __construct(
        public string $roundId,
        public string $competitionId,
        public string $competitionName,
        public null|string $competitionSlug,
        public string $roundName,
        public DateTimeImmutable $startsAt,
        public bool $published,
        public bool $makeUp,
        public null|string $divisionId,
        public bool $outsideHome = false,
        public bool $readAsOrganiser = false,
        // Anything recorded in it (results entered) - the organiser's "waiting for <night>" marker
        public bool $recorded = false,
        /** @var list<null|string> every league division it is mapped to in its week ($divisionId = the first) */
        public array $divisionIds = [],
        /** @var list<null|string> the divisions it is a make-up night for in its week (a shared night may be regular for one, a make-up for another) */
        public array $makeUpDivisionIds = [],
        // Where the night is played and the side playing there (one event holding several places, J16) - null = not said
        public null|string $place = null,
        public null|string $sideId = null,
        // The IANA zone the night is shown in (RoundTimezone) and whether its start time is known (else only the day)
        public string $timezone = RoundTimezone::FALLBACK,
        public bool $startTimeKnown = true,
        // false = played on one of the 7 days from $startsAt, which one is not known yet (RoundDay)
        public bool $dayKnown = true,
    ) {
    }

    /**
     * The start clock-driven things read (RoundDay)
     */
    public function latestStartsAt(): DateTimeImmutable
    {
        return RoundDay::latestStart($this->startsAt, $this->dayKnown);
    }
}
