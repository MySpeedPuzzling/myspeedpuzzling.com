<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\HomeFeed;

use DateTimeImmutable;

/**
 * The request-time side of feed_daily_stats (docs/features/home-feed/ranking.md): add() runs once per feed request after
 * the response is sent (FeedStatsRecorder), totals() is read by the daily copy into Postgres
 */
interface FeedStatsCounter
{
    /**
     * @param array<string, int> $increments "platform|chip|metric" => how many to add
     */
    public function add(DateTimeImmutable $day, array $increments): void;

    /**
     * @return array<string, int> "platform|chip|metric" => the day's total so far
     */
    public function totals(DateTimeImmutable $day): array;
}
