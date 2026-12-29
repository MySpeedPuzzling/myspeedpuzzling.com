<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\Revenue;

/**
 * Subscriptions that began and stopped in a span, by platform
 */
final readonly class SubscriptionsOfSpan
{
    /**
     * @param array<string, int> $newBy web, ios, android
     * @param array<string, int> $endedBy
     */
    public function __construct(
        public array $newBy,
        public int $paidAtOnce,
        public int $freeTrials,
        public array $endedBy,
        /** Of the ended ones: a free trial that never paid */
        public int $endedFreeTrials,
    ) {
    }

    public function new(): int
    {
        return array_sum($this->newBy);
    }

    public function ended(): int
    {
        return array_sum($this->endedBy);
    }
}
