<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\TestDouble;

use DateTimeImmutable;
use SpeedPuzzling\Web\Services\Revenue\StripeRevenueReader;
use SpeedPuzzling\Web\Value\Revenue\RevenuePaymentFacts;
use SpeedPuzzling\Web\Value\Revenue\StripeSubscriptionFacts;

/**
 * Stripe for the revenue sync in tests - the subscriptions and balance rows a test gives it, `since` honoured like the
 * API's `created[gte]`. Static: the test browser reboots the kernel.
 */
final class FakeStripeRevenueReader implements StripeRevenueReader
{
    /** @var array<string, StripeSubscriptionFacts> */
    public static array $subscriptions = [];

    /** @var list<RevenuePaymentFacts> */
    public static array $payments = [];

    public static bool $failing = false;

    /** @var list<string> what was asked: subscriptions, subscription:<id>, payments */
    public static array $calls = [];

    public static function reset(): void
    {
        self::$subscriptions = [];
        self::$payments = [];
        self::$failing = false;
        self::$calls = [];
    }

    public function subscriptions(): iterable
    {
        self::$calls[] = 'subscriptions';
        self::failIfAsked();

        return array_values(self::$subscriptions);
    }

    public function subscription(string $subscriptionId): null|StripeSubscriptionFacts
    {
        self::$calls[] = 'subscription:' . $subscriptionId;
        self::failIfAsked();

        return self::$subscriptions[$subscriptionId] ?? null;
    }

    public function payments(null|DateTimeImmutable $since): iterable
    {
        self::$calls[] = 'payments';
        self::failIfAsked();

        return array_values(array_filter(
            self::$payments,
            static fn (RevenuePaymentFacts $payment): bool => $since === null || $payment->paidAt >= $since,
        ));
    }

    private static function failIfAsked(): void
    {
        if (self::$failing) {
            throw new \RuntimeException('Stripe is down (test)');
        }
    }
}
