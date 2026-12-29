<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Revenue;

use DateTimeImmutable;
use DateTimeZone;
use SpeedPuzzling\Web\Value\MembershipPlan;
use SpeedPuzzling\Web\Value\Revenue\RevenueSource;
use SpeedPuzzling\Web\Value\Revenue\StoreVat;

/**
 * The payment a store subscription's last store answer shows (docs/features/revenue.md). The stores tell no CZK amount
 * and neither tax nor fee per payment: the price the player paid in their currency is kept, CZK comes from the Czech
 * National Bank's fixing of its day, tax and share are estimated from the country (StoreShare).
 *
 * - App Store: the latest transaction - `price` in thousandths of the currency, `purchaseDate` in ms; a free trial is
 *   price 0 and no payment.
 * - Google Play: the line item's `latestSuccessfulOrderId` and the plan's `recurringPrice` (units + nanos); the order
 *   paid the period that ends at `expiryTime`, so it was paid one plan period before it. Nothing during a free trial.
 *
 * The sync runs on every store notification and every 10 minutes, so each payment is seen while it is the latest one.
 */
final readonly class StorePayments
{
    /** Store amounts in these are kept in whole units, all others in hundredths */
    public const array WHOLE_CURRENCIES = ['JPY', 'KRW', 'HUF', 'CLP', 'ISK', 'VND', 'TWD', 'IDR'];

    /**
     * @param array{id: string, store: string, plan: null|string, offer_phase: null|string, player_id: null|string, revoked_at: null|string, last_snapshot: string} $row
     * @return null|array{externalId: string, source: RevenueSource, paidAt: DateTimeImmutable, amount: int, currency: string, minorUnits: int, interval: null|string, revokedAt: null|DateTimeImmutable, country: null|string}
     */
    public static function latestOf(array $row): null|array
    {
        $snapshot = json_decode($row['last_snapshot'], true);

        if (!is_array($snapshot) || $row['offer_phase'] === 'free_trial') {
            return null;
        }

        $interval = match ($row['plan']) {
            MembershipPlan::Yearly->value => 'year',
            MembershipPlan::Monthly->value => 'month',
            default => null,
        };
        $revokedAt = $row['revoked_at'] !== null ? new DateTimeImmutable($row['revoked_at'], new DateTimeZone('UTC')) : null;

        if ($row['store'] === 'app_store') {
            $transaction = $snapshot['transaction'] ?? null;

            if (!is_array($transaction) || !is_numeric($transaction['price'] ?? null) || (int) $transaction['price'] <= 0 || !is_scalar($transaction['transactionId'] ?? null) || !is_numeric($transaction['purchaseDate'] ?? null) || !is_string($transaction['currency'] ?? null)) {
                return null;
            }

            $currency = strtoupper($transaction['currency']);
            $minorUnits = self::minorUnits($currency);
            $paidAt = (new DateTimeImmutable('@' . intdiv((int) $transaction['purchaseDate'], 1000)))->setTimezone(new DateTimeZone('UTC'));

            // The transaction says itself when it was returned. The subscription keeps only the first revocation of its
            // whole life (StoreSubscription::rememberRevocation()): it returned the payment before it, not a later one
            if (is_numeric($transaction['revocationDate'] ?? null)) {
                $revokedAt = (new DateTimeImmutable('@' . intdiv((int) $transaction['revocationDate'], 1000)))->setTimezone(new DateTimeZone('UTC'));
            } elseif ($revokedAt !== null && $revokedAt < $paidAt) {
                $revokedAt = null;
            }

            return [
                'externalId' => 'apple:' . $transaction['transactionId'],
                'source' => RevenueSource::AppStore,
                'paidAt' => $paidAt,
                // thousandths → the currency's minor unit
                'amount' => (int) round((int) $transaction['price'] / 1000 * $minorUnits),
                'currency' => $currency,
                'minorUnits' => $minorUnits,
                'interval' => $interval,
                'revokedAt' => $revokedAt,
                'country' => StoreVat::country($transaction['storefront'] ?? null),
            ];
        }

        $lineItems = $snapshot['lineItems'] ?? null;
        $item = is_array($lineItems) ? ($lineItems[0] ?? null) : null;

        if (!is_array($item)) {
            return null;
        }

        $orderId = $item['latestSuccessfulOrderId'] ?? $snapshot['latestOrderId'] ?? null;
        $plan = $item['autoRenewingPlan'] ?? null;
        $price = is_array($plan) ? ($plan['recurringPrice'] ?? null) : null;
        $expiry = $item['expiryTime'] ?? null;
        $offerPhase = $item['offerPhase'] ?? null;

        if (!is_string($orderId) || !is_array($price) || !is_string($price['currencyCode'] ?? null) || !is_string($expiry) || (is_array($offerPhase) && isset($offerPhase['freeTrial']))) {
            return null;
        }

        $currency = strtoupper($price['currencyCode']);
        $minorUnits = self::minorUnits($currency);
        $units = $price['units'] ?? 0;
        $nanos = $price['nanos'] ?? 0;
        $amount = (int) round(((is_numeric($units) ? (float) $units : 0.0) + (is_numeric($nanos) ? (float) $nanos : 0.0) / 1_000_000_000) * $minorUnits);

        if ($amount <= 0) {
            return null;
        }

        return [
            'externalId' => 'google:' . $orderId,
            'source' => RevenueSource::GooglePlay,
            'paidAt' => (new DateTimeImmutable($expiry))->setTimezone(new DateTimeZone('UTC'))->modify($interval === 'year' ? '-1 year' : '-1 month'),
            'amount' => $amount,
            'currency' => $currency,
            'minorUnits' => $minorUnits,
            'interval' => $interval,
            'revokedAt' => $revokedAt,
            'country' => StoreVat::country($snapshot['regionCode'] ?? null),
        ];
    }

    /**
     * Currencies without a minor unit in the stores' price lists
     */
    private static function minorUnits(string $currency): int
    {
        return in_array($currency, self::WHOLE_CURRENCIES, true) ? 1 : 100;
    }
}
