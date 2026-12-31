<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;
use SpeedPuzzling\Web\Value\EventAsKnown;
use SpeedPuzzling\Web\Value\EventChange;

/**
 * What EventChangesToTell found
 */
readonly final class EventComparison
{
    /**
     * @param list<EventChange> $changes to tell, none = nothing is news
     * @param EventAsKnown $meanwhile what they know as long as these are not told: what is no news is taken as known at once
     * @param EventAsKnown $afterwards what they know once they are told
     * @param string $fingerprint of the changes and what they say now: another one = somebody is still editing
     * @param null|DateTimeImmutable $soonest the next thing they are about, null = nothing is ahead
     */
    public function __construct(
        public array $changes,
        public EventAsKnown $meanwhile,
        public EventAsKnown $afterwards,
        public string $fingerprint,
        public null|DateTimeImmutable $soonest,
    ) {
    }
}
