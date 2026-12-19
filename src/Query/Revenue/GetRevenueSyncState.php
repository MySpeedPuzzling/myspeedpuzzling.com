<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query\Revenue;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;

/**
 * What the revenue sync needs to know of what it already wrote (docs/features/revenue.md)
 */
readonly final class GetRevenueSyncState
{
    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * The newest Stripe row - the next sync reads from a day before it (a late balance transaction is still caught)
     */
    public function lastStripePaymentAt(): null|DateTimeImmutable
    {
        $value = $this->database->fetchOne("SELECT MAX(paid_at) FROM revenue_payment WHERE source = 'stripe'");

        return is_string($value) ? new DateTimeImmutable($value, new DateTimeZone('UTC')) : null;
    }

    /**
     * The newest fixing on or before the day, with its date
     *
     * @return null|array{day: string, rate: string}
     */
    public function rateOn(DateTimeImmutable $day, string $currency): null|array
    {
        /** @var false|array{day: string, rate: string} $row */
        $row = $this->database->fetchAssociative(
            'SELECT day::text AS day, czk_per_unit::text AS rate FROM exchange_rate WHERE currency = :currency AND day <= :day ORDER BY day DESC LIMIT 1',
            ['currency' => strtoupper($currency), 'day' => $day->format('Y-m-d')],
        );

        return $row === false ? null : $row;
    }

    /**
     * The store payments already in the ledger
     *
     * @return array<string, true>
     */
    public function knownExternalIds(): array
    {
        /** @var list<string> $ids */
        $ids = $this->database->fetchFirstColumn("SELECT external_id FROM revenue_payment WHERE source <> 'stripe'");

        return array_fill_keys($ids, true);
    }

    public function newestRate(string $currency): null|string
    {
        $value = $this->database->fetchOne(
            'SELECT czk_per_unit::text FROM exchange_rate WHERE currency = :currency ORDER BY day DESC LIMIT 1',
            ['currency' => strtoupper($currency)],
        );

        return is_string($value) ? $value : null;
    }

    /**
     * Real (not test) store subscription rows whose last store answer may hold a payment
     *
     * @return list<array{id: string, store: string, plan: null|string, offer_phase: null|string, player_id: null|string, revoked_at: null|string, last_snapshot: string}>
     */
    public function storeSubscriptions(): array
    {
        /** @var list<array{id: string, store: string, plan: null|string, offer_phase: null|string, player_id: null|string, revoked_at: null|string, last_snapshot: string}> $rows */
        $rows = $this->database->fetchAllAssociative(<<<SQL
SELECT id, store, plan, offer_phase, player_id, revoked_at, last_snapshot::text AS last_snapshot
FROM store_subscription
WHERE environment = 'production' AND marked_as_test_at IS NULL AND last_snapshot IS NOT NULL
SQL);

        return $rows;
    }
}
