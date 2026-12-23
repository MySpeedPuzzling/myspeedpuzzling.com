<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\UnofficialResults;

use DateTimeImmutable;

/**
 * The results desk's "Unofficial results" section of an online round (venue-parts.md §5): its rows, who a host may add
 * one for from the list, the round's days for sending in and when they end (null = not taking any now), in the round's
 * own time zone (`timezoneAssumed`: RoundTimezone::isAssumed() - zoned_datetime() says so)
 */
readonly final class UnofficialResultsDesk
{
    /**
     * @param list<HostUnofficialResult> $results
     * @param array<string, string> $participants participant id => name
     */
    public function __construct(
        public array $results,
        public array $participants,
        public int $days,
        public null|DateTimeImmutable $closesAt,
        public int $namesAllowed,
        public string $timezone,
        public bool $timezoneAssumed,
    ) {
    }

    public function waitingCount(): int
    {
        return count(array_filter($this->results, static fn (HostUnofficialResult $result): bool => $result->isWaiting()));
    }
}
