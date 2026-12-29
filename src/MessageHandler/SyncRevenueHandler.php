<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use DateTimeImmutable;
use DateTimeZone;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Message\BookStoreReferralPayout;
use SpeedPuzzling\Web\Message\EstimateStoreShares;
use SpeedPuzzling\Web\Message\RecordExchangeRates;
use SpeedPuzzling\Web\Message\RecordRevenuePayments;
use SpeedPuzzling\Web\Message\RecordStripeSubscriptions;
use SpeedPuzzling\Web\Message\SyncRevenue;
use SpeedPuzzling\Web\Message\TakeBackStoreReferralPayout;
use SpeedPuzzling\Web\Query\Revenue\GetRevenueSyncState;
use SpeedPuzzling\Web\Query\Revenue\GetStoreReferralPayoutWork;
use SpeedPuzzling\Web\Services\Revenue\CnbExchangeRates;
use SpeedPuzzling\Web\Services\Revenue\StorePayments;
use SpeedPuzzling\Web\Services\Revenue\StripeRevenueReader;
use SpeedPuzzling\Web\Value\Revenue\FallbackExchangeRates;
use SpeedPuzzling\Web\Value\Revenue\RevenuePaymentFacts;
use SpeedPuzzling\Web\Value\Revenue\RevenuePaymentKind;
use SpeedPuzzling\Web\Value\Revenue\StoreShare;
use SpeedPuzzling\Web\Value\Revenue\StoreVat;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * docs/features/revenue.md "Sync". Reads only; every write goes through its own message (and transaction). A failing
 * part is logged and the others still run: the next sync (10 minutes) repairs it, nothing is lost - Stripe is read
 * again from a day before the newest row.
 */
#[AsMessageHandler]
readonly final class SyncRevenueHandler
{
    private const int BATCH = 100;

    /** A fixing older than this before the day it converts is fetched again (weekends, holidays) */
    private const int RATE_MAX_AGE_DAYS = 4;

    public function __construct(
        private StripeRevenueReader $stripe,
        private CnbExchangeRates $cnb,
        private GetRevenueSyncState $state,
        private MessageBusInterface $messageBus,
        private ClockInterface $clock,
        private LoggerInterface $logger,
        private GetStoreReferralPayoutWork $getStoreReferralPayoutWork,
    ) {
    }

    /** A run without --full and without any Stripe payment kept reads this far back - only --full reads all history */
    private const string FIRST_RUN_LOOKBACK = '-35 days';

    public function __invoke(SyncRevenue $message): void
    {
        // Rates found in this run, and whether the bank already failed in it: asked once at most, never per row
        $rates = new \ArrayObject();
        $startedAt = $this->clock->now();

        if ($message->stripe) {
            $this->part('Stripe subscriptions', fn () => $this->syncStripeSubscriptions($message));
            $this->part('Stripe payments', fn () => $this->syncStripePayments($message->full));
        }

        if ($message->store) {
            $this->part('exchange rates', fn () => $this->ensureRate($this->today(), 'EUR', $rates));
            $this->part('store payments', fn () => $this->syncStorePayments($rates));

            // A normal sync sees each subscription's newest payment: the older ones follow a corrected rate or share here
            if ($message->full) {
                $this->part('store shares', fn () => $this->messageBus->dispatch(new EstimateStoreShares()));
            }

            $this->part('store referral payouts', fn () => $this->syncStoreReferralPayouts($startedAt));
        }
    }

    private function syncStripeSubscriptions(SyncRevenue $message): void
    {
        if ($message->onlyStripeSubscriptionId === '') {
            return;
        }

        if ($message->onlyStripeSubscriptionId !== null) {
            $facts = $this->stripe->subscription($message->onlyStripeSubscriptionId);

            if ($facts !== null) {
                $this->messageBus->dispatch(new RecordStripeSubscriptions([$facts]));
            }

            return;
        }

        $batch = [];

        foreach ($this->stripe->subscriptions() as $facts) {
            $batch[] = $facts;

            if (count($batch) === self::BATCH) {
                $this->messageBus->dispatch(new RecordStripeSubscriptions($batch));
                $batch = [];
            }
        }

        if ($batch !== []) {
            $this->messageBus->dispatch(new RecordStripeSubscriptions($batch));
        }
    }

    private function syncStripePayments(bool $full): void
    {
        $since = $full ? null : ($this->state->lastStripePaymentAt()?->modify('-1 day') ?? $this->clock->now()->modify(self::FIRST_RUN_LOOKBACK));
        $payments = [...$this->stripe->payments($since)];

        // Stripe lists newest first - written oldest first, so a refund finds the payment it belongs to
        usort($payments, static fn (RevenuePaymentFacts $a, RevenuePaymentFacts $b): int => [$a->kind->isMoneyBack(), $a->paidAt] <=> [$b->kind->isMoneyBack(), $b->paidAt]);

        foreach (array_chunk($payments, self::BATCH) as $batch) {
            $this->messageBus->dispatch(new RecordRevenuePayments($batch));
        }
    }

    /**
     * @param \ArrayObject<string, null|string> $rates
     */
    private function syncStorePayments(\ArrayObject $rates): void
    {
        $payments = [];

        foreach ($this->state->storeSubscriptions() as $row) {
            $payment = StorePayments::latestOf($row);

            if ($payment === null) {
                continue;
            }

            // Converted again by every sync: one converted at a fallback rate gets the bank's once that is known
            $rate = $this->ensureRate($payment['paidAt'], $payment['currency'], $rates);

            if ($rate === null) {
                $this->logger->warning('No Czech National Bank rate for a store payment - it waits for the next revenue sync', [
                    'currency' => $payment['currency'],
                    'day' => $payment['paidAt']->format('Y-m-d'),
                ]);
                continue;
            }

            $amountCzk = (int) round($payment['amount'] / $payment['minorUnits'] * (float) $rate * 100);
            $share = StoreShare::of($amountCzk, $payment['source'], $payment['country'], $payment['paidAt']);

            if (!StoreVat::isKnown($payment['country'])) {
                $this->logger->info('No tax rate for the country of a store payment - it counts as a price without tax', [
                    'country' => $payment['country'],
                    'external_id' => $payment['externalId'],
                ]);
            }

            $payments[] = new RevenuePaymentFacts(
                externalId: $payment['externalId'],
                source: $payment['source'],
                // RecordRevenuePayments tells the first payment of a subscription from a renewal
                kind: RevenuePaymentKind::Renewal,
                paidAt: $payment['paidAt'],
                amount: $payment['amount'],
                currency: $payment['currency'],
                amountCzk: $amountCzk,
                feeCzk: $share->feeCzk,
                billingInterval: $payment['interval'],
                subscriptionRef: $row['id'],
                playerId: $row['player_id'],
                taxCzk: $share->taxCzk,
                country: $payment['country'],
            );

            if ($payment['revokedAt'] !== null) {
                $payments[] = new RevenuePaymentFacts(
                    externalId: $payment['externalId'] . ':refund',
                    source: $payment['source'],
                    kind: RevenuePaymentKind::Refund,
                    paidAt: $payment['revokedAt'],
                    amount: -$payment['amount'],
                    currency: $payment['currency'],
                    amountCzk: -$amountCzk,
                    feeCzk: -$share->feeCzk,
                    billingInterval: $payment['interval'],
                    subscriptionRef: $row['id'],
                    chargeRef: $payment['externalId'],
                    playerId: $row['player_id'],
                    taxCzk: -$share->taxCzk,
                    country: $payment['country'],
                );
            }
        }

        foreach (array_chunk($payments, self::BATCH) as $batch) {
            $this->messageBus->dispatch(new RecordRevenuePayments($batch));
        }
    }

    /**
     * The affiliates' share of store payments (docs/features/referral-program.md "Store payments") - each in its own
     * message, so one that fails holds back neither the ledger nor the others
     */
    private function syncStoreReferralPayouts(DateTimeImmutable $startedAt): void
    {
        foreach ($this->getStoreReferralPayoutWork->paymentsToShare($startedAt) as $externalId) {
            $this->messageBus->dispatch(new BookStoreReferralPayout($externalId));
        }

        foreach ($this->getStoreReferralPayoutWork->paymentsReturned($startedAt) as $externalId) {
            $this->messageBus->dispatch(new TakeBackStoreReferralPayout($externalId));
        }
    }

    /**
     * The CZK rate of the currency on the day: a recent kept fixing, else the bank's fixing of the day, else the newest
     * kept one of any age, else FallbackExchangeRates. The bank being down never stops the sync (it is often down).
     * A currency outside the daily fixing takes the bank's monthly list instead.
     *
     * @param \ArrayObject<string, null|string> $rates this run's answers; keys `daily-down` and `monthly-down` = that
     *                                                 list of the bank failed once already
     */
    private function ensureRate(DateTimeImmutable $day, string $currency, \ArrayObject $rates): null|string
    {
        $currency = strtoupper($currency);

        if ($currency === 'CZK') {
            return '1';
        }

        $pragueDay = $day->setTimezone(new DateTimeZone('Europe/Prague'))->setTime(0, 0);
        $key = $pragueDay->format('Y-m-d') . ' ' . $currency;

        if ($rates->offsetExists($key)) {
            return $rates[$key];
        }

        $daily = CnbExchangeRates::isFixedDaily($currency);
        $down = $daily ? 'daily-down' : 'monthly-down';
        $oldest = $daily ? $pragueDay->modify(sprintf('-%d days', self::RATE_MAX_AGE_DAYS)) : $pragueDay->modify('first day of previous month');
        $kept = $this->state->rateOn($pragueDay, $currency);

        if ($kept !== null && $kept['day'] >= $oldest->format('Y-m-d')) {
            return $rates[$key] = $kept['rate'];
        }

        if (!$rates->offsetExists($down)) {
            try {
                $fixing = $daily ? $this->cnb->fixingOn($pragueDay) : $this->cnb->otherCurrenciesOn($pragueDay);
                $this->messageBus->dispatch(new RecordExchangeRates($fixing['day'], $fixing['rates']));

                if (isset($fixing['rates'][$currency])) {
                    return $rates[$key] = $fixing['rates'][$currency];
                }
            } catch (\Throwable $e) {
                $rates[$down] = null;
                $this->logger->info('The Czech National Bank rates could not be read - older or fixed rates are used in this run', [
                    'day' => $pragueDay->format('Y-m-d'),
                    'currency' => $currency,
                    'exception' => $e,
                ]);
            }
        }

        return $rates[$key] = $kept['rate'] ?? $this->state->newestRate($currency) ?? FallbackExchangeRates::of($currency);
    }

    private function today(): DateTimeImmutable
    {
        return $this->clock->now();
    }

    private function part(string $name, callable $work): void
    {
        try {
            $work();
        } catch (\Throwable $e) {
            $this->logger->warning('A part of the revenue sync failed - the next sync tries again', [
                'part' => $name,
                'exception' => $e,
            ]);
        }
    }
}
