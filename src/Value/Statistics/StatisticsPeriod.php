<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\Statistics;

use DateTimeImmutable;

/**
 * The period the statistics page counts (docs/features/player-statistics.md "Period"): a month, a year, all time, or
 * a member's own dates. It decides how the activity chart groups (days, months, years) and which period the numbers
 * are compared with.
 */
readonly final class StatisticsPeriod
{
    public const string MONTH = 'month';
    public const string YEAR = 'year';
    public const string ALL = 'all';
    public const string RANGE = 'range';

    /** A range up to this many days is drawn day by day */
    private const int DAILY_UP_TO_DAYS = 62;

    /** All time or a range up to this many months is drawn month by month, longer ones year by year */
    private const int MONTHLY_UP_TO_MONTHS = 36;

    /**
     * @param self::MONTH|self::YEAR|self::ALL|self::RANGE $kind
     */
    private function __construct(
        public string $kind,
        public DateTimeImmutable $from,
        public DateTimeImmutable $to,
    ) {
    }

    public static function month(int $year, int $month): self
    {
        $from = new DateTimeImmutable(sprintf('%04d-%02d-01 00:00:00', $year, $month));

        return new self(self::MONTH, $from, $from->modify('last day of this month')->setTime(23, 59, 59));
    }

    public static function year(int $year): self
    {
        return new self(
            self::YEAR,
            new DateTimeImmutable(sprintf('%04d-01-01 00:00:00', $year)),
            new DateTimeImmutable(sprintf('%04d-12-31 23:59:59', $year)),
        );
    }

    public static function allTime(DateTimeImmutable $firstResult, DateTimeImmutable $now): self
    {
        return new self(self::ALL, $firstResult->setTime(0, 0), $now->setTime(23, 59, 59));
    }

    public static function range(DateTimeImmutable $from, DateTimeImmutable $to): self
    {
        return new self(self::RANGE, $from->setTime(0, 0), $to->setTime(23, 59, 59));
    }

    public static function restore(string $kind, DateTimeImmutable $from, DateTimeImmutable $to): self
    {
        $kind = match ($kind) {
            self::MONTH, self::YEAR, self::ALL => $kind,
            default => self::RANGE,
        };

        return new self($kind, $from, $to);
    }

    /**
     * The period the numbers are compared with: the month or year before, the same number of days before a range;
     * all time has none
     */
    public function previous(): null|self
    {
        return match ($this->kind) {
            self::MONTH => self::month((int) $this->from->modify('-1 month')->format('Y'), (int) $this->from->modify('-1 month')->format('n')),
            self::YEAR => self::year((int) $this->from->format('Y') - 1),
            self::RANGE => self::range(
                $this->from->modify(sprintf('-%d days', $this->days())),
                $this->from->modify('-1 day'),
            ),
            default => null,
        };
    }

    /**
     * What the numbers are compared with today: while a month or a year is still running, the same stretch of the one
     * before (1-12 December against 1-12 November, not the whole of November), else the whole previous period. The
     * stretch counts days like daysSoFar(), so the tile's "of 12 days so far" and the comparison agree.
     */
    public function comparison(DateTimeImmutable $now): null|self
    {
        $previous = $this->previous();

        if ($previous === null || !in_array($this->kind, [self::MONTH, self::YEAR], true) || $now >= $this->to || $now < $this->from) {
            return $previous;
        }

        $end = $previous->from->modify(sprintf('+%d days', $this->daysSoFar($now) - 1))->setTime(23, 59, 59);

        return $end < $previous->to ? new self($previous->kind, $previous->from, $end) : $previous;
    }

    /**
     * Whether this comparison period stops before its month or year ends (comparison())
     */
    public function isCut(): bool
    {
        return match ($this->kind) {
            self::MONTH => $this->to < $this->from->modify('last day of this month')->setTime(23, 59, 59),
            self::YEAR => $this->to->format('m-d') !== '12-31',
            default => false,
        };
    }

    /**
     * Days in the period, both ends included
     */
    public function days(): int
    {
        return (int) $this->from->setTime(0, 0)->diff($this->to->setTime(0, 0))->days + 1;
    }

    /**
     * Days of the period up to today - "138 of 345 days"
     */
    public function daysSoFar(DateTimeImmutable $now): int
    {
        if ($now < $this->from) {
            return 0;
        }

        $end = $now < $this->to ? $now : $this->to;

        return (int) $this->from->setTime(0, 0)->diff($end->setTime(0, 0))->days + 1;
    }

    /**
     * @return 'day'|'month'|'year'
     */
    public function granularity(): string
    {
        if ($this->kind === self::MONTH) {
            return 'day';
        }

        if ($this->kind === self::YEAR) {
            return 'month';
        }

        if ($this->kind === self::RANGE && $this->days() <= self::DAILY_UP_TO_DAYS) {
            return 'day';
        }

        $months = ((int) $this->to->format('Y') - (int) $this->from->format('Y')) * 12
            + (int) $this->to->format('n') - (int) $this->from->format('n') + 1;

        return $months <= self::MONTHLY_UP_TO_MONTHS ? 'month' : 'year';
    }

    public function contains(DateTimeImmutable $date): bool
    {
        return $date >= $this->from && $date <= $this->to;
    }
}
