<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\Revenue;

/**
 * What the Revenue page says of the chosen period, and the days of the chosen month
 */
final readonly class RevenueOfPeriod
{
    /**
     * @param array<string, array{web: int, ios: int, android: int, web_czk: int, ios_czk: int, android_czk: int, vouchers_czk: int}> $days by Y-m-d
     * @param list<array<string, mixed>> $latestPayments
     * @param list<array<string, mixed>> $newSubscriptions
     */
    public function __construct(
        public RevenueSplit $revenue,
        public SubscriptionsOfSpan $subscriptions,
        public array $days,
        public array $latestPayments,
        public array $newSubscriptions,
    ) {
    }
}
