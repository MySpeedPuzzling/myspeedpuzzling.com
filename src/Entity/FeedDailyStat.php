<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Entity;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping\Column;
use Doctrine\ORM\Mapping\Entity;
use Doctrine\ORM\Mapping\Id;
use Doctrine\ORM\Mapping\Table;
use Doctrine\ORM\Mapping\UniqueConstraint;
use JetBrains\PhpStorm\Immutable;
use Ramsey\Uuid\Doctrine\UuidType;
use Ramsey\Uuid\UuidInterface;

/**
 * How Home's feed is used, one counter per UTC day, platform, chip and metric (docs/features/home-feed/ranking.md
 * "How we'll know"): pages read by number, cards shown by kind, "↑ N new" taps, "Show fewer", return visits. Aggregate
 * only - no player id, no per-person row - kept forever like activity_daily_summary. Written only by the daily copy from
 * the Redis counters (FeedDailyStatRepository::storeTotals(), a native upsert that never lowers a number).
 */
#[Entity]
#[Table(name: 'feed_daily_stats')]
#[UniqueConstraint(columns: ['day', 'platform', 'chip', 'metric'])]
class FeedDailyStat
{
    public function __construct(
        #[Id]
        #[Immutable]
        #[Column(type: UuidType::NAME, unique: true)]
        public UuidInterface $id,
        #[Immutable]
        #[Column(type: Types::DATE_IMMUTABLE)]
        public DateTimeImmutable $day,
        // web, ios, android
        #[Immutable]
        #[Column(length: 10)]
        public string $platform,
        // FeedChip, or "any" for a metric of no chip
        #[Immutable]
        #[Column(length: 16)]
        public string $chip,
        #[Immutable]
        #[Column(length: 40)]
        public string $metric,
        #[Immutable]
        #[Column(type: Types::INTEGER)]
        public int $count,
    ) {
    }
}
