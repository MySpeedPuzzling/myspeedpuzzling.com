<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Revenue;

use DateTimeImmutable;
use DateTimeZone;
use SpeedPuzzling\Web\Value\Revenue\RevenuePaymentFacts;
use SpeedPuzzling\Web\Value\Revenue\RevenuePaymentKind;
use SpeedPuzzling\Web\Value\Revenue\RevenueSource;
use SpeedPuzzling\Web\Value\Revenue\StripeSubscriptionFacts;
use Stripe\BalanceTransaction;
use Stripe\Charge;
use Stripe\Dispute;
use Stripe\Refund;
use Stripe\StripeClient;
use Stripe\StripeObject;
use Stripe\Subscription;

/**
 * Reads the revenue facts from the Stripe API (docs/features/revenue.md): list calls of 100, never at page render.
 *
 * - Subscriptions: `GET /subscriptions?status=all` with the discounts expanded (~15 calls for the whole history).
 * - Payments: the balance transactions (Stripe's own CZK amount, exchange rate and fee) with their charge, refund or
 *   dispute expanded. A charge names no invoice in this API version - the invoices of the same period (their
 *   `payments` name the payment intent) say which subscription it paid and why (`billing_reason`). A charge of no
 *   invoice is a gift voucher (one-time Checkout, RevenueSync tells it by the payment intent) or something else.
 * - Tax: what the invoice says (`total` against `total_excluding_tax`). We charge none on the web today, so it is 0; once
 *   Stripe adds it to the invoices, the net follows. Tax that no invoice names (prices that hold it, without Stripe Tax)
 *   would not be seen here.
 */
final readonly class StripeApiRevenueReader implements StripeRevenueReader
{
    /** An invoice is finalised before its charge - its creation never lies more than this before the payment */
    private const string INVOICE_LEAD = '-3 days';

    public function __construct(
        private StripeClient $stripeClient,
    ) {
    }

    public function subscriptions(): iterable
    {
        $list = $this->stripeClient->subscriptions->all([
            'status' => 'all',
            'limit' => 100,
            'expand' => ['data.discounts'],
        ]);

        foreach ($list->autoPagingIterator() as $subscription) {
            $facts = self::subscriptionFacts($subscription);

            if ($facts !== null) {
                yield $facts;
            }
        }
    }

    public function subscription(string $subscriptionId): null|StripeSubscriptionFacts
    {
        return self::subscriptionFacts($this->stripeClient->subscriptions->retrieve($subscriptionId, ['expand' => ['discounts']]));
    }

    public function payments(null|DateTimeImmutable $since): iterable
    {
        $invoices = $this->invoicesByPaymentIntent($since);
        $parameters = ['limit' => 100, 'expand' => ['data.source']];

        if ($since !== null) {
            $parameters['created'] = ['gte' => $since->getTimestamp()];
        }

        foreach ($this->stripeClient->balanceTransactions->all($parameters)->autoPagingIterator() as $transaction) {
            $facts = self::paymentFacts($transaction, $invoices);

            if ($facts !== null) {
                yield $facts;
            }
        }
    }

    /**
     * @return array<string, array{subscription: null|string, reason: null|string, taxShare: float}>
     */
    private function invoicesByPaymentIntent(null|DateTimeImmutable $since): array
    {
        $parameters = ['limit' => 100, 'expand' => ['data.payments']];

        if ($since !== null) {
            $parameters['created'] = ['gte' => $since->modify(self::INVOICE_LEAD)->getTimestamp()];
        }

        $byPaymentIntent = [];

        foreach ($this->stripeClient->invoices->all($parameters)->autoPagingIterator() as $invoice) {
            $subscriptionId = self::id($invoice->parent?->subscription_details->subscription ?? null);

            foreach ($invoice->payments->data ?? [] as $payment) {
                $paymentIntentId = self::id($payment->payment->payment_intent ?? null);

                if ($paymentIntentId !== null) {
                    $byPaymentIntent[$paymentIntentId] = [
                        'subscription' => $subscriptionId,
                        'reason' => is_string($invoice->billing_reason) ? $invoice->billing_reason : null,
                        'taxShare' => self::taxShare($invoice->total, $invoice->total_excluding_tax),
                    ];
                }
            }
        }

        return $byPaymentIntent;
    }

    /**
     * @param array<string, array{subscription: null|string, reason: null|string, taxShare: float}> $invoices
     */
    private static function paymentFacts(BalanceTransaction $transaction, array $invoices): null|RevenuePaymentFacts
    {
        $source = $transaction->source;
        $paidAt = self::date($transaction->created) ?? new DateTimeImmutable('@0');

        if ($source instanceof Charge) {
            $paymentIntent = self::id($source->payment_intent);
            $invoice = $paymentIntent !== null ? ($invoices[$paymentIntent] ?? null) : null;

            return new RevenuePaymentFacts(
                externalId: $transaction->id,
                source: RevenueSource::Stripe,
                kind: match ($invoice['reason'] ?? null) {
                    'subscription_create' => RevenuePaymentKind::New,
                    'subscription_cycle' => RevenuePaymentKind::Renewal,
                    'subscription_update', 'subscription_threshold' => RevenuePaymentKind::Change,
                    default => RevenuePaymentKind::Other,
                },
                paidAt: $paidAt,
                amount: $source->amount,
                currency: strtoupper($source->currency),
                amountCzk: $transaction->amount,
                feeCzk: $transaction->fee,
                subscriptionRef: $invoice['subscription'] ?? null,
                chargeRef: $source->id,
                stripeCustomerId: self::id($source->customer),
                paymentIntentId: $paymentIntent,
                taxCzk: (int) round($transaction->amount * ($invoice['taxShare'] ?? 0.0)),
            );
        }

        if ($source instanceof Refund || $source instanceof Dispute) {
            return new RevenuePaymentFacts(
                externalId: $transaction->id,
                source: RevenueSource::Stripe,
                kind: $source instanceof Refund ? RevenuePaymentKind::Refund : RevenuePaymentKind::Dispute,
                paidAt: $paidAt,
                amount: $transaction->amount < 0 ? -abs($source->amount) : abs($source->amount),
                currency: strtoupper($source->currency),
                amountCzk: $transaction->amount,
                feeCzk: $transaction->fee,
                chargeRef: self::id($source->charge),
            );
        }

        // Stripe's own charges billed apart (Billing usage fee, post-payment invoices): a fee, no money in
        if ($transaction->type === 'stripe_fee') {
            return new RevenuePaymentFacts(
                externalId: $transaction->id,
                source: RevenueSource::Stripe,
                kind: RevenuePaymentKind::Fee,
                paidAt: $paidAt,
                amount: 0,
                currency: 'CZK',
                amountCzk: 0,
                feeCzk: -$transaction->amount + $transaction->fee,
            );
        }

        // Payouts, transfers - not revenue
        return null;
    }

    private static function subscriptionFacts(Subscription $subscription): null|StripeSubscriptionFacts
    {
        $item = $subscription->items->data[0] ?? null;

        if ($item === null) {
            return null;
        }

        $price = $item->price;
        $interval = $price->recurring->interval ?? 'month';
        $intervalCount = (int) ($price->recurring->interval_count ?? 1);
        $discountPercent = 0;

        foreach ($subscription->discounts as $discount) {
            $percentOff = self::percentOff($discount);

            if (is_numeric($percentOff)) {
                $discountPercent = max($discountPercent, (int) round((float) $percentOff));
            }
        }

        return new StripeSubscriptionFacts(
            subscriptionId: $subscription->id,
            customerId: self::id($subscription->customer) ?? '',
            status: $subscription->status,
            priceLookupKey: $price->lookup_key,
            // A price of 12 months is a year, anything else is counted per month
            billingInterval: $interval === 'year' || ($interval === 'month' && $intervalCount === 12) ? 'year' : 'month',
            unitAmount: (int) ($price->unit_amount ?? 0) * max(1, (int) $item->quantity),
            currency: strtoupper($price->currency),
            discountPercent: min(100, $discountPercent),
            startedAt: self::date($subscription->start_date) ?? self::date($subscription->created) ?? new DateTimeImmutable('@0'),
            trialEndsAt: self::date($subscription->trial_end),
            cancelling: $subscription->cancel_at_period_end || $subscription->cancel_at !== null,
            canceledAt: self::date($subscription->canceled_at),
            endedAt: self::date($subscription->ended_at),
        );
    }

    /**
     * How much of an invoice's total is tax, 0 to 1
     */
    public static function taxShare(int $total, null|int $totalExcludingTax): float
    {
        return $total > 0 && $totalExcludingTax !== null ? max(0.0, ($total - $totalExcludingTax) / $total) : 0.0;
    }

    private static function id(mixed $value): null|string
    {
        if (is_string($value)) {
            return $value;
        }

        if ($value instanceof StripeObject) {
            $id = $value['id'] ?? null;

            return is_string($id) ? $id : null;
        }

        return null;
    }

    /**
     * A discount's coupon (Stripe moved it under `source` in 2025 API versions; older objects carry it directly)
     */
    private static function percentOff(mixed $discount): mixed
    {
        if (!$discount instanceof StripeObject) {
            return null;
        }

        $values = $discount->toArray();
        $source = $values['source'] ?? null;
        $coupon = (is_array($source) ? ($source['coupon'] ?? null) : null) ?? $values['coupon'] ?? null;

        return is_array($coupon) ? ($coupon['percent_off'] ?? null) : null;
    }

    private static function date(mixed $timestamp): null|DateTimeImmutable
    {
        return is_int($timestamp) ? (new DateTimeImmutable('@' . $timestamp))->setTimezone(new DateTimeZone('UTC')) : null;
    }
}
