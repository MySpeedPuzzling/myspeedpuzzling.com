<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;
use SpeedPuzzling\Web\Value\CommunityPeriod;

/**
 * The facts of one scope over one period, as the community stats cron stored them (community_period_stats,
 * docs/features/home-feed/phase-1-community.md). Aggregates without identity. The window comes from the row, so a
 * panel is labelled with the month its numbers are about, never with the page's own clock.
 */
readonly final class CommunityPeriodFacts
{
    /**
     * Below this many people active in the period a country's period shows no number at all: a tiny country's week is
     * one person's activity, which a private profile otherwise hides. The world is never small.
     */
    public const int PRIVACY_FLOOR = 5;

    /**
     * Below this many active people a country gets the "small community" note - tone, not privacy (the Players page's
     * CommunityScopeStatistics::SMALL_COMMUNITY_ACTIVE, the same people: a solve in the last 30 days).
     */
    public const int SMALL_COMMUNITY = 15;

    public function __construct(
        public CommunityPeriod $period,
        public bool $isWorld,
        public null|DateTimeImmutable $periodStart,
        public DateTimeImmutable $periodEnd,
        public int $puzzles,
        public int $pieces,
        public int $seconds,
        public int $puzzlers,
        public null|int $countries,
        public int $newPuzzlers,
        public null|DateTimeImmutable $busiestDay,
        public null|int $busiestWeekday,
        public null|float $busiestPuzzles,
        public null|int $favouritePieces,
        public null|int $favouritePiecesPuzzles,
        public null|int $countryRank,
        // The world's puzzles and countries in the same period - a country's share and "#4 of 60"
        public int $worldPuzzles,
        public int $worldCountries,
    ) {
    }

    /**
     * @param array{
     *     period: string,
     *     scope: string,
     *     period_start: null|string,
     *     period_end: string,
     *     puzzles: int|string,
     *     pieces: int|string,
     *     seconds: int|string,
     *     puzzlers: int|string,
     *     countries: null|int|string,
     *     new_puzzlers: int|string,
     *     busiest_day: null|string,
     *     busiest_weekday: null|int|string,
     *     busiest_puzzles: null|float|string,
     *     favourite_pieces: null|int|string,
     *     favourite_pieces_puzzles: null|int|string,
     *     country_rank: null|int|string,
     * } $row
     */
    public static function fromDatabaseRow(array $row, int $worldPuzzles, int $worldCountries): self
    {
        return new self(
            period: CommunityPeriod::from($row['period']),
            isWorld: $row['scope'] === 'world',
            periodStart: $row['period_start'] === null ? null : new DateTimeImmutable($row['period_start']),
            periodEnd: new DateTimeImmutable($row['period_end']),
            puzzles: (int) $row['puzzles'],
            pieces: (int) $row['pieces'],
            seconds: (int) $row['seconds'],
            puzzlers: (int) $row['puzzlers'],
            countries: $row['countries'] === null ? null : (int) $row['countries'],
            newPuzzlers: (int) $row['new_puzzlers'],
            busiestDay: $row['busiest_day'] === null ? null : new DateTimeImmutable($row['busiest_day']),
            busiestWeekday: $row['busiest_weekday'] === null ? null : (int) $row['busiest_weekday'],
            busiestPuzzles: $row['busiest_puzzles'] === null ? null : (float) $row['busiest_puzzles'],
            favouritePieces: $row['favourite_pieces'] === null ? null : (int) $row['favourite_pieces'],
            favouritePiecesPuzzles: $row['favourite_pieces_puzzles'] === null ? null : (int) $row['favourite_pieces_puzzles'],
            countryRank: $row['country_rank'] === null ? null : (int) $row['country_rank'],
            worldPuzzles: $worldPuzzles,
            worldCountries: $worldCountries,
        );
    }

    /**
     * A country with fewer than PRIVACY_FLOOR people active in the period: no number of it may reach the page.
     */
    public function isBelowPrivacyFloor(): bool
    {
        return $this->isWorld === false && $this->puzzlers < self::PRIVACY_FLOOR;
    }

    public function isSmallCommunity(): bool
    {
        return $this->isWorld === false && $this->isBelowPrivacyFloor() === false && $this->puzzlers < self::SMALL_COMMUNITY;
    }

    /**
     * Nothing happened (a quiet world week): one calm line instead of zero cards.
     */
    public function isEmpty(): bool
    {
        return $this->puzzles === 0 && $this->pieces === 0;
    }

    public function hours(): int
    {
        return (int) round($this->seconds / 3600);
    }

    /**
     * A country's share of the world's puzzles in percent, one decimal; null for the world or without any.
     */
    public function worldSharePercent(): null|float
    {
        if ($this->isWorld || $this->worldPuzzles === 0 || $this->puzzles === 0) {
            return null;
        }

        return round($this->puzzles / $this->worldPuzzles * 100, 1);
    }

    /**
     * How many of the period's puzzles had the favourite piece count, in whole percent.
     */
    public function favouriteSharePercent(): null|int
    {
        if ($this->favouritePiecesPuzzles === null || $this->puzzles === 0) {
            return null;
        }

        return (int) round($this->favouritePiecesPuzzles / $this->puzzles * 100);
    }

    /**
     * The busiest weekday as a date of that weekday (for the locale's weekday name), Monday 2024-01-01 + n.
     */
    public function busiestWeekdayDate(): null|DateTimeImmutable
    {
        if ($this->busiestWeekday === null) {
            return null;
        }

        return new DateTimeImmutable(sprintf('2024-01-%02d', $this->busiestWeekday));
    }
}
