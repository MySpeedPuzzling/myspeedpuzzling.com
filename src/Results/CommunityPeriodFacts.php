<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;
use InvalidArgumentException;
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
     * Below this many active people a country gets the "small community" note - tone, not privacy (the old Players
     * page's spotlight used the same 15 on the same people: a solve in the last 30 days).
     */
    public const int SMALL_COMMUNITY = 15;

    /**
     * Below these previous values a change reads as a difference ("+12 puzzles' worth" as "↑ 12"), not a percent: on
     * small numbers a percent swings wildly ("↑ 863 %"). Hours are hours on the clock.
     */
    public const array PERCENT_FLOORS = ['puzzles' => 50, 'pieces' => 25_000, 'hours' => 50];

    // A percent never takes more than three digits; beyond it the difference says it better
    public const int MAX_PERCENT = 999;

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
        // The previous window of the same length (null for All time and before the cron first stored it) - the deltas
        public null|int $prevPuzzles = null,
        public null|int $prevPieces = null,
        public null|int $prevSeconds = null,
        public null|int $prevPuzzlers = null,
        public null|int $prevCountries = null,
        public null|int $prevNewPuzzlers = null,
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
     *     prev_puzzles?: null|int|string,
     *     prev_pieces?: null|int|string,
     *     prev_seconds?: null|int|string,
     *     prev_puzzlers?: null|int|string,
     *     prev_countries?: null|int|string,
     *     prev_new_puzzlers?: null|int|string,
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
            prevPuzzles: self::nullableInt($row['prev_puzzles'] ?? null),
            prevPieces: self::nullableInt($row['prev_pieces'] ?? null),
            prevSeconds: self::nullableInt($row['prev_seconds'] ?? null),
            prevPuzzlers: self::nullableInt($row['prev_puzzlers'] ?? null),
            prevCountries: self::nullableInt($row['prev_countries'] ?? null),
            prevNewPuzzlers: self::nullableInt($row['prev_new_puzzlers'] ?? null),
        );
    }

    /**
     * Whether the cards compare with the previous window: not for All time, never where the numbers are hidden, and
     * for a country only when the previous window was above the privacy floor too - a change against one or two
     * people's week would give their activity away.
     */
    public function hasComparison(): bool
    {
        if ($this->period === CommunityPeriod::AllTime || $this->prevPuzzlers === null || $this->isBelowPrivacyFloor()) {
            return false;
        }

        return $this->isWorld || $this->prevPuzzlers >= self::PRIVACY_FLOOR;
    }

    /**
     * Change of a volume against the previous window in whole percent ('puzzles', 'pieces', 'hours'); null without a
     * comparison, below the volume's PERCENT_FLOORS (then changeDifference() tells it) or beyond MAX_PERCENT.
     */
    public function changePercent(string $fact): null|int
    {
        $values = $this->volume($fact);

        if ($values === null) {
            return null;
        }

        [$current, $previous] = $values;

        if ($previous < self::PERCENT_FLOORS[$fact]) {
            return null;
        }

        $percent = (int) round(($current - $previous) / $previous * 100);

        return abs($percent) > self::MAX_PERCENT ? null : $percent;
    }

    /**
     * Change of a volume as a difference in its own unit (puzzles, pieces, hours) - what a card shows when the percent
     * would mislead (changePercent() is null). Null without a comparison.
     */
    public function changeDifference(string $fact): null|int
    {
        $values = $this->volume($fact);

        return $values === null ? null : $values[0] - $values[1];
    }

    /**
     * @return null|array{int, int} the current and the previous value of a volume, null without a comparison
     */
    private function volume(string $fact): null|array
    {
        if ($this->hasComparison() === false) {
            return null;
        }

        $previous = match ($fact) {
            'puzzles' => $this->prevPuzzles,
            'pieces' => $this->prevPieces,
            'hours' => $this->prevSeconds === null ? null : (int) round($this->prevSeconds / 3600),
            default => throw new InvalidArgumentException(sprintf('No change for "%s".', $fact)),
        };

        if ($previous === null) {
            return null;
        }

        $current = match ($fact) {
            'puzzles' => $this->puzzles,
            'pieces' => $this->pieces,
            default => $this->hours(),
        };

        return [$current, $previous];
    }

    /**
     * Change of a count of people or countries against the previous window, as a difference ('countries' - the world
     * only, 'new_puzzlers'): "+3" reads better than "+150 %" on small numbers. Null without a comparison.
     */
    public function changeCount(string $fact): null|int
    {
        if ($this->hasComparison() === false) {
            return null;
        }

        return match ($fact) {
            'countries' => $this->countries === null || $this->prevCountries === null ? null : $this->countries - $this->prevCountries,
            'new_puzzlers' => $this->prevNewPuzzlers === null ? null : $this->newPuzzlers - $this->prevNewPuzzlers,
            default => throw new InvalidArgumentException(sprintf('No count change for "%s".', $fact)),
        };
    }

    private static function nullableInt(null|int|string $value): null|int
    {
        return $value === null ? null : (int) $value;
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
