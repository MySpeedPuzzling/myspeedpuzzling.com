<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Entity;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping\Column;
use Doctrine\ORM\Mapping\Entity;
use Doctrine\ORM\Mapping\Id;
use Doctrine\ORM\Mapping\Table;
use JetBrains\PhpStorm\Immutable;

/**
 * The facts of one community scope (the world or one country, CommunityScope::key()) over one period
 * (CommunityPeriod) - the Community page's fact cards (docs/features/home-feed/phase-1-community.md). Aggregates
 * without identity: private players count, blocks do not apply. Written only by the community stats cron in one bulk
 * statement (CommunityStatsCalculator::recalculatePeriods()); the entity exists for the schema alone.
 *
 * "Puzzles" counts each result once (a pair's result is one puzzle); a country counts a result once when any of its
 * registered people lives there. The window the numbers cover is stored with them, so a page labels a panel from the
 * row and never from its own clock.
 */
#[Entity]
#[Table(name: 'community_period_stats')]
class CommunityPeriodStats
{
    public function __construct(
        #[Id]
        #[Immutable]
        #[Column(length: 10)]
        public string $scope,
        #[Id]
        #[Immutable]
        #[Column(length: 12)]
        public string $period,
        // The window's start; for All time the first counted result's moment (null when there is none yet)
        #[Immutable]
        #[Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
        public null|DateTimeImmutable $periodStart,
        // The window's end: the run's moment, or the end of the closed month
        #[Immutable]
        #[Column(type: Types::DATETIME_IMMUTABLE)]
        public DateTimeImmutable $periodEnd,
        #[Immutable]
        #[Column(type: Types::INTEGER)]
        public int $puzzles,
        #[Immutable]
        #[Column(type: Types::BIGINT)]
        public int $pieces,
        // Time on the clock: each result's own time once (not person-hours); relax solves add nothing
        #[Immutable]
        #[Column(type: Types::BIGINT)]
        public int $seconds,
        // People with a finished result in the period - the privacy floor reads it
        #[Immutable]
        #[Column(type: Types::INTEGER)]
        public int $puzzlers,
        // World only: countries of the people with a finished result
        #[Immutable]
        #[Column(type: Types::INTEGER, nullable: true)]
        public null|int $countries,
        #[Immutable]
        #[Column(type: Types::INTEGER)]
        public int $newPuzzlers,
        // Week: the date with the most puzzles (UTC for the world, the country's main time zone for a country)
        #[Immutable]
        #[Column(type: Types::DATE_IMMUTABLE, nullable: true)]
        public null|DateTimeImmutable $busiestDay,
        // Month and Last month: ISO weekday 1-7 with the most puzzles per occurrence in the window
        #[Immutable]
        #[Column(type: Types::SMALLINT, nullable: true)]
        public null|int $busiestWeekday,
        // The busiest day's puzzles (Week) or the busiest weekday's average per occurrence
        #[Immutable]
        #[Column(type: Types::DECIMAL, precision: 10, scale: 2, nullable: true)]
        public null|string $busiestPuzzles,
        #[Immutable]
        #[Column(type: Types::INTEGER, nullable: true)]
        public null|int $favouritePieces,
        #[Immutable]
        #[Column(type: Types::INTEGER, nullable: true)]
        public null|int $favouritePiecesPuzzles,
        // A country's rank among countries by puzzles in the period; null for the world and a country without any
        #[Immutable]
        #[Column(type: Types::INTEGER, nullable: true)]
        public null|int $countryRank,
        #[Immutable]
        #[Column(type: Types::DATETIME_IMMUTABLE)]
        public DateTimeImmutable $computedAt,
        // The previous window of the same length (Week: the 7 days before, Month: the 30 days before, Last month: the
        // month before it) - the fact cards' "vs" deltas. Null for All time; the countries for the world only
        #[Immutable]
        #[Column(type: Types::INTEGER, nullable: true)]
        public null|int $prevPuzzles = null,
        #[Immutable]
        #[Column(type: Types::BIGINT, nullable: true)]
        public null|int $prevPieces = null,
        #[Immutable]
        #[Column(type: Types::BIGINT, nullable: true)]
        public null|int $prevSeconds = null,
        // People active in the previous window: below the privacy floor there, no delta is shown
        #[Immutable]
        #[Column(type: Types::INTEGER, nullable: true)]
        public null|int $prevPuzzlers = null,
        #[Immutable]
        #[Column(type: Types::INTEGER, nullable: true)]
        public null|int $prevCountries = null,
        #[Immutable]
        #[Column(type: Types::INTEGER, nullable: true)]
        public null|int $prevNewPuzzlers = null,
    ) {
    }
}
