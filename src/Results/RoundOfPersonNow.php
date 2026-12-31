<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;
use SpeedPuzzling\Web\Value\GeneratedRoundName;
use SpeedPuzzling\Web\Value\RoundAsKnown;

/**
 * A round somebody is entered in, as the schedule has it now (GetEventsOfPeopleNow)
 */
readonly final class RoundOfPersonNow
{
    /**
     * @param DateTimeImmutable $startsAt holds only a day, or not even that, unless $now says so
     * @param bool $clockIsSet its stopwatch counts down, runs or has stopped: the clock in the hall says it now
     * @param bool $justReminded a reminder said its time and table a moment ago
     */
    public function __construct(
        public string $id,
        public string $name,
        public null|GeneratedRoundName $generatedName,
        public DateTimeImmutable $startsAt,
        public RoundAsKnown $now,
        public bool $clockIsSet,
        public bool $justReminded,
    ) {
    }
}
