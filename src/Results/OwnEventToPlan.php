<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;
use SpeedPuzzling\Web\Value\CountryCode;

/**
 * An event somebody is going to, with their rounds there (GetOwnEventToPlan)
 */
readonly final class OwnEventToPlan
{
    public function __construct(
        /** With the series of an edition: where its page is */
        public CompetitionReference $reference,
        public null|DateTimeImmutable $firstDay,
        public null|DateTimeImmutable $lastDay,
        public null|string $location,
        public null|CountryCode $country,
        /** Of its first round, else of its country */
        public string $timezone,
        /** @var list<OwnRoundToPlan> by their start */
        public array $rounds,
    ) {
    }
}
