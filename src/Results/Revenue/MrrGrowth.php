<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\Revenue;

use SpeedPuzzling\Web\Value\Revenue\WholeCrowns;

/**
 * The monthly recurring revenue now and how it came from the start of the month (docs/features/revenue.md "MRR"). Net,
 * whole crowns; `$started + $ended + $freeMonths` is exactly `$growth`.
 */
final readonly class MrrGrowth
{
    /**
     * @param array<string, int> $platforms
     * @param array<string, int> $payingBy
     * @param array<string, int> $trialsBy
     */
    public function __construct(
        public int $now,
        public array $platforms,
        public int $atMonthStart,
        public int $growth,
        public int $startedCount,
        public int $started,
        public int $endedCount,
        /** Negative */
        public int $ended,
        /** Paying players whose free months of a voucher began (less) or ran out (more) this month */
        public int $freeMonths,
        /** The growth of last month up to the same day and hour */
        public int $lastMonthByNow,
        public int $paying,
        public array $payingBy,
        public int $wontRenew,
        public int $wontRenewAmount,
        /** The store or Stripe still tries to charge them - they count as paying */
        public int $trouble,
        /** Have paid, and have free months of a voucher now - not counted as paying */
        public int $onFreeMonths,
        public int $trials,
        public array $trialsBy,
    ) {
    }

    public function growthPercent(): null|float
    {
        return self::percent($this->growth, $this->atMonthStart);
    }

    public static function percent(int $growth, int $before): null|float
    {
        return $before > 0 ? round($growth / $before * 100, 1) : null;
    }

    /**
     * @param list<array<string, int|string>> $rows one per platform
     */
    public static function fromRows(array $rows): self
    {
        $by = [];

        foreach ($rows as $row) {
            foreach ($row as $column => $value) {
                if ($column !== 'platform') {
                    $by[$column][(string) $row['platform']] = (int) $value;
                }
            }
        }

        $of = static fn (string $column): array => ($by[$column] ?? []) + ['web' => 0, 'ios' => 0, 'android' => 0];
        $sum = static fn (string $column): int => array_sum($of($column));

        $now = WholeCrowns::of($sum('mrr_czk'));
        $atMonthStart = WholeCrowns::of($sum('start_czk'));
        $growth = $now - $atMonthStart;
        $parts = WholeCrowns::split($growth, ['started' => $sum('started_czk'), 'ended' => -$sum('ended_czk'), 'free' => $sum('free_czk')]);

        return new self(
            now: $now,
            platforms: WholeCrowns::split($now, $of('mrr_czk')),
            atMonthStart: $atMonthStart,
            growth: $growth,
            startedCount: $sum('started'),
            started: $parts['started'],
            endedCount: $sum('ended'),
            ended: $parts['ended'],
            freeMonths: $parts['free'],
            lastMonthByNow: WholeCrowns::of($sum('last_same_czk')) - WholeCrowns::of($sum('last_start_czk')),
            paying: $sum('paying'),
            payingBy: $of('paying'),
            wontRenew: $sum('wont_renew'),
            wontRenewAmount: WholeCrowns::of($sum('wont_renew_czk')),
            trouble: $sum('trouble'),
            onFreeMonths: $sum('on_free_months'),
            trials: $sum('trials'),
            trialsBy: $of('trials'),
        );
    }
}
