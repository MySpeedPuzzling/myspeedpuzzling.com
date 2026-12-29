<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Revenue;

use DateTimeImmutable;
use DateTimeZone;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Query\Revenue\GetRevenueDashboard;
use SpeedPuzzling\Web\Results\Revenue\RevenueNow;
use SpeedPuzzling\Web\Results\Revenue\RevenueOfPeriod;
use SpeedPuzzling\Web\Value\Revenue\RevenuePeriod;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

/**
 * The numbers of one /admin/revenue page (docs/features/revenue.md "One answer"). Two rules:
 * - what does not depend on the chosen period is counted once, at one moment, for all periods - and what does depend on
 *   it takes the same moment. Counted per period it told two amounts for "Last month by the 29th": each was asked at its
 *   own minute, and last month a subscription had ended between the two;
 * - no page is put together from before and after a write: written meanwhile = counted again.
 */
readonly final class RevenueNumbers
{
    private const int MONTHS = 24;

    // Raise when the cached numbers change shape - a deploy must not read the old shape under the same data version
    private const int CACHE_SHAPE = 6;

    private const int KEPT_SECONDS = 3600;

    /** A sync writes in batches: after so many tries the next load shows the rest */
    private const int TRIES = 3;

    public function __construct(
        private GetRevenueDashboard $getRevenueDashboard,
        private CacheInterface $cache,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return array{RevenueNow, RevenueOfPeriod}
     */
    public function of(RevenuePeriod $period, DateTimeImmutable $month, DateTimeImmutable $today): array
    {
        $version = $this->getRevenueDashboard->version();

        for ($try = 1; ; $try++) {
            $now = $this->now($version, $today);
            $ofPeriod = $this->ofPeriod($version, $now->at, $period, $month, $today);
            $versionAfter = $this->getRevenueDashboard->version();

            if ($versionAfter === $version || $try === self::TRIES) {
                return [$now, $ofPeriod];
            }

            $version = $versionAfter;
        }
    }

    private function now(string $version, DateTimeImmutable $today): RevenueNow
    {
        return $this->cache->get(sprintf('revenue_now_v%d_%s_%s', self::CACHE_SHAPE, $version, $today->format('Y-m-d')), function (ItemInterface $item) use ($today): RevenueNow {
            $item->expiresAfter(self::KEPT_SECONDS);
            $at = $this->clock->now()->setTimezone(new DateTimeZone('UTC'));

            return new RevenueNow(
                at: $at,
                mrr: $this->getRevenueDashboard->mrr($at),
                months: $this->getRevenueDashboard->months($today->modify(sprintf('first day of -%d months', self::MONTHS - 1)), $at),
            );
        });
    }

    private function ofPeriod(string $version, DateTimeImmutable $at, RevenuePeriod $period, DateTimeImmutable $month, DateTimeImmutable $today): RevenueOfPeriod
    {
        [$from, $to] = $period->days($today);
        $key = sprintf('revenue_period_v%d_%s_%s_%s_%s', self::CACHE_SHAPE, $version, $at->format('YmdHisu'), $period->value, $month->format('Y-m'));

        return $this->cache->get($key, function (ItemInterface $item) use ($from, $to, $month, $at): RevenueOfPeriod {
            $item->expiresAfter(self::KEPT_SECONDS);

            return new RevenueOfPeriod(
                revenue: $this->getRevenueDashboard->revenue($from, $to),
                subscriptions: $this->getRevenueDashboard->subscriptions($from, $to),
                days: $this->getRevenueDashboard->days($month),
                latestPayments: $this->getRevenueDashboard->latestPayments($from, $to),
                newSubscriptions: $this->getRevenueDashboard->newSubscriptions($from, $to, $at),
            );
        });
    }
}
