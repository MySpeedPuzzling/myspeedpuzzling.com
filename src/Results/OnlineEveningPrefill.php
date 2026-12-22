<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;

/**
 * The organisation's latest online event with rounds - a new evening starts with the same rounds, at the same times and in
 * the same zone (GetOnlineEveningPrefill): a club's evenings are mostly alike
 */
readonly final class OnlineEveningPrefill
{
    /**
     * @param non-empty-list<OnlineEveningPrefillRound> $rounds by start
     */
    public function __construct(
        public string $eventName,
        public null|DateTimeImmutable $day,
        public string $timezone,
        public array $rounds,
    ) {
    }
}
