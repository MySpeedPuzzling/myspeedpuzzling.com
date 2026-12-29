<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Value\Revenue;

use DateTimeImmutable;

/**
 * What the App Store and Google Play keep of a price (docs/features/revenue.md "Net"): first the tax goes to the tax
 * office, then the store takes its share of the rest (Apple's Paid Applications Agreement, Schedule 2, section 3.4). An
 * estimate: the stores name neither amount in a payment.
 */
final readonly class StoreShare
{
    /**
     * THE setting: each store's share in percent, from its day on. 15 % is Apple's Small Business Program and Google's
     * rate for subscriptions; Apple takes 30 % in a subscription's first year from a developer who is not in the program.
     * Corrected here (a day can be added), then `myspeedpuzzling:revenue:sync --full` works out the kept payments again.
     */
    private const array PERCENT = [
        'app_store' => ['2026-01-01' => 15],
        'google_play' => ['2026-01-01' => 15],
    ];

    /** Apple's share in mainland China for the program (licence agreement, attachment 13) */
    private const int APPLE_PERCENT_CHINA = 12;

    private function __construct(
        public int $taxCzk,
        public int $feeCzk,
    ) {
    }

    /**
     * Of a payment in haléře, negative for money given back
     */
    public static function of(int $amountCzk, RevenueSource $source, null|string $country, DateTimeImmutable $paidAt): self
    {
        $tax = StoreVat::inside($amountCzk, $country);

        return new self($tax, (int) round(($amountCzk - $tax) * self::percent($source, $country, $paidAt) / 100));
    }

    private static function percent(RevenueSource $source, null|string $country, DateTimeImmutable $paidAt): int
    {
        if ($source === RevenueSource::AppStore && $country === 'CN') {
            return self::APPLE_PERCENT_CHINA;
        }

        $days = self::PERCENT[$source->value] ?? [];
        $percent = (int) reset($days);

        foreach ($days as $from => $share) {
            if ($paidAt->format('Y-m-d') >= $from) {
                $percent = $share;
            }
        }

        return $percent;
    }
}
