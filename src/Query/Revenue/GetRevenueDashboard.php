<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query\Revenue;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Value\Revenue\FallbackExchangeRates;

/**
 * The numbers of /admin/revenue (docs/features/revenue.md "Dashboard"), read from our own tables only - never Stripe.
 * Days are Prague days (the Stripe account's time zone): stored times are UTC, `PRAGUE_DAY` turns one into its date.
 *
 * One subscription list for all three platforms (`SUBSCRIPTIONS`):
 * - web: `stripe_subscription_record`; paying = active or past_due, a trial ends at `trial_ends_at`; its monthly price
 *   is the price after the discount, a year's divided by 12, in CZK at the newest Czech National Bank rate;
 * - iOS / Android: real `store_subscription` rows that are not a replaced Google token; paying = has a payment in the
 *   ledger; the monthly price comes from its newest payment.
 * "Active subscribers" and MRR count the paying ones that renew, like Stripe's dashboard (1,068 = active + past due,
 * minus the ones set to end) - the ones that won't renew are counted beside them.
 *
 * Admin page: every player is shown, blocks and private profiles do not apply.
 */
readonly final class GetRevenueDashboard
{
    public const string PRAGUE_DAY = "((%s AT TIME ZONE 'UTC') AT TIME ZONE 'Europe/Prague')::date";

    private const string SUBSCRIPTIONS = <<<SQL
WITH fallback_rate (currency, czk_per_unit) AS (VALUES %FALLBACK_RATES%),
rate AS (
    SELECT DISTINCT ON (currency) currency, czk_per_unit FROM (
        SELECT currency, czk_per_unit, day FROM exchange_rate
        UNION ALL
        SELECT currency, czk_per_unit, DATE '1970-01-01' FROM fallback_rate
    ) known
    ORDER BY currency, day DESC
),
store_paid AS (
    SELECT DISTINCT ON (subscription_ref) subscription_ref, amount_czk, billing_interval,
        MIN(paid_at) OVER (PARTITION BY subscription_ref) AS first_paid_at
    FROM revenue_payment
    WHERE source <> 'stripe' AND kind IN ('new', 'renewal', 'change')
    ORDER BY subscription_ref, paid_at DESC
),
subs AS (
    SELECT
        'web'::text AS platform,
        r.started_at,
        r.trial_ends_at,
        COALESCE(r.trial_ends_at, r.started_at) AS paying_from,
        r.ended_at,
        r.cancelling,
        r.status IN ('active', 'past_due') AS paying_now,
        r.status = 'trialing' AS trial_now,
        r.status IN ('past_due', 'unpaid') AS trouble_now,
        r.billing_interval,
        ROUND(r.unit_amount * (100 - r.discount_percent) / 100.0
            / CASE WHEN r.billing_interval = 'year' THEN 12 ELSE 1 END
            * CASE WHEN r.currency = 'CZK' THEN 1 ELSE COALESCE((SELECT czk_per_unit FROM rate WHERE rate.currency = r.currency), 0) END
        ) AS mrr_czk,
        r.player_id,
        NULL::text AS store_subscription_id
    FROM stripe_subscription_record r
    WHERE r.status NOT IN ('incomplete', 'incomplete_expired')
    UNION ALL
    SELECT
        CASE WHEN s.store = 'app_store' THEN 'ios' ELSE 'android' END,
        s.created_at,
        s.free_trial_ends_at,
        p.first_paid_at,
        s.ended_seen_at,
        NOT s.auto_renew,
        p.subscription_ref IS NOT NULL AND s.state IN ('active', 'grace', 'billing_retry') AND s.offer_phase IS DISTINCT FROM 'free_trial',
        s.state = 'active' AND s.offer_phase = 'free_trial',
        s.state IN ('grace', 'billing_retry', 'pending', 'paused'),
        COALESCE(p.billing_interval, CASE WHEN s.plan = 'puzzlership_yearly' THEN 'year' ELSE 'month' END),
        ROUND(COALESCE(p.amount_czk, 0) / CASE WHEN p.billing_interval = 'year' THEN 12.0 ELSE 1 END),
        s.player_id,
        s.id::text
    FROM store_subscription s
    LEFT JOIN store_paid p ON p.subscription_ref = s.id::text
    WHERE s.environment = 'production' AND s.marked_as_test_at IS NULL AND s.linked_store_key IS NULL
)
SQL;

    public function __construct(
        private Connection $database,
    ) {
    }

    private static function subscriptionsSql(): string
    {
        // A currency without a kept Czech National Bank fixing still converts (FallbackExchangeRates)
        return str_replace('%FALLBACK_RATES%', FallbackExchangeRates::sqlValues(), self::SUBSCRIPTIONS);
    }

    /**
     * Changes whenever anything the dashboard reads changes - the cache key of the whole page
     */
    public function version(): string
    {
        $value = $this->database->fetchOne(<<<SQL
SELECT CONCAT_WS('|',
    (SELECT CONCAT_WS(',', MAX(recorded_at), COUNT(*), MAX(id::text), SUM(amount_czk)) FROM revenue_payment),
    (SELECT CONCAT_WS(',', MAX(synced_at), COUNT(*), MAX(id::text)) FROM stripe_subscription_record),
    (SELECT MAX(updated_at) FROM store_subscription),
    (SELECT MAX(day) FROM exchange_rate))
SQL);

        return is_string($value) ? md5($value) : 'empty';
    }

    /**
     * Right now: MRR, subscribers that renew, the ones that won't, free trials, payment trouble - per platform
     *
     * @return array<string, array<string, int>> by platform: mrr_czk, active, cancelling, trials, trouble
     */
    public function now(): array
    {
        $subscriptions = self::subscriptionsSql();

        /** @var list<array{platform: string, mrr_czk: int|string, active: int|string, cancelling: int|string, trials: int|string, trouble: int|string}> $rows */
        $rows = $this->database->fetchAllAssociative(<<<SQL
{$subscriptions}
SELECT platform,
    COALESCE(SUM(mrr_czk) FILTER (WHERE paying_now AND NOT cancelling), 0) AS mrr_czk,
    COUNT(*) FILTER (WHERE paying_now AND NOT cancelling) AS active,
    COUNT(*) FILTER (WHERE paying_now AND cancelling) AS cancelling,
    COUNT(*) FILTER (WHERE trial_now) AS trials,
    COUNT(*) FILTER (WHERE trouble_now) AS trouble
FROM subs
GROUP BY platform
SQL);

        return self::byPlatform($rows, ['mrr_czk', 'active', 'cancelling', 'trials', 'trouble']);
    }

    /**
     * What happened between the two Prague days (both included)
     *
     * @return array<string, array<string, int>> by platform: new, new_trials, ended, revenue_czk, fees_czk, payments, vouchers_czk, vouchers, money_back_czk
     */
    public function period(DateTimeImmutable $fromDay, DateTimeImmutable $toDay): array
    {
        $subscriptions = self::subscriptionsSql();
        $startedDay = sprintf(self::PRAGUE_DAY, 'started_at');
        $endedDay = sprintf(self::PRAGUE_DAY, 'ended_at');
        $paidDay = sprintf(self::PRAGUE_DAY, 'paid_at');
        $parameters = ['from' => $fromDay->format('Y-m-d'), 'to' => $toDay->format('Y-m-d')];

        /** @var list<array{platform: string, new: int|string, new_trials: int|string, ended: int|string}> $subscriptionRows */
        $subscriptionRows = $this->database->fetchAllAssociative(<<<SQL
{$subscriptions}
SELECT platform,
    COUNT(*) FILTER (WHERE {$startedDay} BETWEEN :from AND :to) AS new,
    COUNT(*) FILTER (WHERE {$startedDay} BETWEEN :from AND :to AND trial_ends_at IS NOT NULL) AS new_trials,
    COUNT(*) FILTER (WHERE ended_at IS NOT NULL AND {$endedDay} BETWEEN :from AND :to) AS ended
FROM subs
GROUP BY platform
SQL, $parameters);

        /** @var list<array{platform: string, revenue_czk: int|string, fees_czk: int|string, payments: int|string, vouchers_czk: int|string, vouchers: int|string, money_back_czk: int|string}> $paymentRows */
        $paymentRows = $this->database->fetchAllAssociative(<<<SQL
SELECT platform,
    COALESCE(SUM(amount_czk), 0) AS revenue_czk,
    COALESCE(SUM(fee_czk), 0) AS fees_czk,
    COUNT(*) FILTER (WHERE amount_czk > 0) AS payments,
    COALESCE(SUM(amount_czk) FILTER (WHERE kind = 'voucher'), 0) AS vouchers_czk,
    COUNT(*) FILTER (WHERE kind = 'voucher') AS vouchers,
    COALESCE(SUM(amount_czk) FILTER (WHERE kind IN ('refund', 'dispute')), 0) AS money_back_czk
FROM revenue_payment
WHERE {$paidDay} BETWEEN :from AND :to
GROUP BY platform
SQL, $parameters);

        $subscriptionsBy = self::byPlatform($subscriptionRows, ['new', 'new_trials', 'ended']);
        $paymentsBy = self::byPlatform($paymentRows, ['revenue_czk', 'fees_czk', 'payments', 'vouchers_czk', 'vouchers', 'money_back_czk']);
        $result = [];

        foreach (self::PLATFORMS as $platform) {
            $result[$platform] = [...$subscriptionsBy[$platform], ...$paymentsBy[$platform]];
        }

        return $result;
    }

    /**
     * Each Prague day of the month: new subscriptions and revenue by platform, gift vouchers apart
     *
     * @return array<string, array{web: int, ios: int, android: int, web_czk: int, ios_czk: int, android_czk: int, vouchers_czk: int}> by Y-m-d
     */
    public function days(DateTimeImmutable $monthStart): array
    {
        $subscriptions = self::subscriptionsSql();
        $startedDay = sprintf(self::PRAGUE_DAY, 'started_at');
        $paidDay = sprintf(self::PRAGUE_DAY, 'paid_at');
        $parameters = ['from' => $monthStart->format('Y-m-01'), 'to' => $monthStart->modify('last day of this month')->format('Y-m-d')];

        /** @var list<array{day: string, platform: string, new: int|string}> $newRows */
        $newRows = $this->database->fetchAllAssociative(<<<SQL
{$subscriptions}
SELECT {$startedDay}::text AS day, platform, COUNT(*) AS new
FROM subs
WHERE {$startedDay} BETWEEN :from AND :to
GROUP BY 1, 2
SQL, $parameters);

        /** @var list<array{day: string, platform: string, subscriptions_czk: int|string, vouchers_czk: int|string}> $moneyRows */
        $moneyRows = $this->database->fetchAllAssociative(<<<SQL
SELECT {$paidDay}::text AS day, platform,
    COALESCE(SUM(amount_czk) FILTER (WHERE kind <> 'voucher'), 0) AS subscriptions_czk,
    COALESCE(SUM(amount_czk) FILTER (WHERE kind = 'voucher'), 0) AS vouchers_czk
FROM revenue_payment
WHERE {$paidDay} BETWEEN :from AND :to
GROUP BY 1, 2
SQL, $parameters);

        $days = [];

        for ($day = $monthStart->modify('first day of this month'); $day->format('Y-m') === $monthStart->format('Y-m'); $day = $day->modify('+1 day')) {
            $days[$day->format('Y-m-d')] = ['web' => 0, 'ios' => 0, 'android' => 0, 'web_czk' => 0, 'ios_czk' => 0, 'android_czk' => 0, 'vouchers_czk' => 0];
        }

        foreach ($newRows as $row) {
            if (isset($days[$row['day']]) && in_array($row['platform'], self::PLATFORMS, true)) {
                $days[$row['day']][$row['platform']] = (int) $row['new'];
            }
        }

        foreach ($moneyRows as $row) {
            if (isset($days[$row['day']]) && in_array($row['platform'], self::PLATFORMS, true)) {
                $days[$row['day']][$row['platform'] . '_czk'] = (int) $row['subscriptions_czk'];
                $days[$row['day']]['vouchers_czk'] += (int) $row['vouchers_czk'];
            }
        }

        /** @var array<string, array{web: int, ios: int, android: int, web_czk: int, ios_czk: int, android_czk: int, vouchers_czk: int}> $days */
        return $days;
    }

    /**
     * The end of each month (the current one: now): MRR and subscribers that pay, plus the month's new and ended
     * subscriptions and revenue - all platforms together, the newest month last. Past MRR uses today's prices and rates.
     *
     * @return list<array{month: string, mrr_czk: int, active: int, new: int, ended: int, revenue_czk: int}>
     */
    public function months(DateTimeImmutable $firstMonth, DateTimeImmutable $now): array
    {
        $subscriptions = self::subscriptionsSql();
        $startedDay = sprintf(self::PRAGUE_DAY, 'started_at');
        $endedDay = sprintf(self::PRAGUE_DAY, 'ended_at');
        $paidDay = sprintf(self::PRAGUE_DAY, 'p.paid_at');

        /** @var list<array{month: string, mrr_czk: int|string, active: int|string, new: int|string, ended: int|string, revenue_czk: int|string}> $rows */
        $rows = $this->database->fetchAllAssociative(<<<SQL
{$subscriptions},
months AS (
    SELECT m::date AS month_start, LEAST((m + INTERVAL '1 month')::timestamp AT TIME ZONE 'Europe/Prague' AT TIME ZONE 'UTC', :now::timestamp) AS moment
    FROM generate_series(:first::date, :now::date, INTERVAL '1 month') AS m
)
SELECT TO_CHAR(m.month_start, 'YYYY-MM') AS month,
    (SELECT COALESCE(SUM(mrr_czk), 0) FROM subs WHERE paying_from IS NOT NULL AND paying_from <= m.moment AND (ended_at IS NULL OR ended_at > m.moment)) AS mrr_czk,
    (SELECT COUNT(*) FROM subs WHERE paying_from IS NOT NULL AND paying_from <= m.moment AND (ended_at IS NULL OR ended_at > m.moment)) AS active,
    (SELECT COUNT(*) FROM subs WHERE DATE_TRUNC('month', {$startedDay}) = m.month_start) AS new,
    (SELECT COUNT(*) FROM subs WHERE ended_at IS NOT NULL AND DATE_TRUNC('month', {$endedDay}) = m.month_start) AS ended,
    (SELECT COALESCE(SUM(p.amount_czk), 0) FROM revenue_payment p WHERE DATE_TRUNC('month', {$paidDay}) = m.month_start) AS revenue_czk
FROM months m
ORDER BY m.month_start
SQL, [
            'first' => $firstMonth->format('Y-m-01'),
            'now' => $now->format('Y-m-d H:i:s'),
        ]);

        return array_map(static fn (array $row): array => [
            'month' => $row['month'],
            'mrr_czk' => (int) $row['mrr_czk'],
            'active' => (int) $row['active'],
            'new' => (int) $row['new'],
            'ended' => (int) $row['ended'],
            'revenue_czk' => (int) $row['revenue_czk'],
        ], $rows);
    }

    /**
     * The subscriptions that started in the period, free trials included - the rows behind period()'s `new`. `status` is
     * how the subscription stands now; `price_czk` one period's price (0 = a store trial, nothing paid yet)
     *
     * @return list<array{started_at: string, platform: string, billing_interval: string, status: string, trial_ends_at: null|string, cancelling: bool, price_czk: int, store_subscription_id: null|string, player_id: null|string, player_name: null|string, player_code: null|string, player_registered_at: null|string, player_registered_from: null|string}>
     */
    public function newSubscriptions(DateTimeImmutable $fromDay, DateTimeImmutable $toDay, int $limit = 100): array
    {
        $subscriptions = self::subscriptionsSql();
        $startedDay = sprintf(self::PRAGUE_DAY, 'started_at');

        /** @var list<array{started_at: string, platform: string, billing_interval: string, status: string, trial_ends_at: null|string, cancelling: bool, price_czk: int, store_subscription_id: null|string, player_id: null|string, player_name: null|string, player_code: null|string, player_registered_at: null|string, player_registered_from: null|string}> $rows */
        $rows = $this->database->fetchAllAssociative(<<<SQL
{$subscriptions}
SELECT subs.started_at, subs.platform, subs.billing_interval, subs.trial_ends_at, subs.cancelling, subs.store_subscription_id,
    CASE
        WHEN subs.ended_at IS NOT NULL THEN 'ended'
        WHEN subs.trial_now THEN 'trial'
        WHEN subs.trouble_now THEN 'trouble'
        WHEN subs.paying_now THEN 'paid'
        ELSE 'waiting'
    END AS status,
    (subs.mrr_czk * CASE WHEN subs.billing_interval = 'year' THEN 12 ELSE 1 END)::int AS price_czk,
    p.id AS player_id, p.name AS player_name, p.code AS player_code, p.registered_at AS player_registered_at, p.registered_from AS player_registered_from
FROM subs
LEFT JOIN player p ON p.id = subs.player_id
WHERE {$startedDay} BETWEEN :from AND :to
ORDER BY subs.started_at DESC
LIMIT {$limit}
SQL, ['from' => $fromDay->format('Y-m-d'), 'to' => $toDay->format('Y-m-d')]);

        return $rows;
    }

    /**
     * The newest ledger rows of the period, with the player
     *
     * @return list<array{paid_at: string, platform: string, kind: string, amount: int, currency: string, amount_czk: int, billing_interval: null|string, player_id: null|string, player_name: null|string, player_code: null|string, player_registered_at: null|string, player_registered_from: null|string}>
     */
    public function latestPayments(DateTimeImmutable $fromDay, DateTimeImmutable $toDay, int $limit = 30): array
    {
        $paidDay = sprintf(self::PRAGUE_DAY, 'rp.paid_at');

        /** @var list<array{paid_at: string, platform: string, kind: string, amount: int, currency: string, amount_czk: int, billing_interval: null|string, player_id: null|string, player_name: null|string, player_code: null|string, player_registered_at: null|string, player_registered_from: null|string}> $rows */
        $rows = $this->database->fetchAllAssociative(<<<SQL
SELECT rp.paid_at, rp.platform, rp.kind, rp.amount, rp.currency, rp.amount_czk, rp.billing_interval,
    p.id AS player_id, p.name AS player_name, p.code AS player_code, p.registered_at AS player_registered_at, p.registered_from AS player_registered_from
FROM revenue_payment rp
LEFT JOIN player p ON p.id = rp.player_id
WHERE {$paidDay} BETWEEN :from AND :to AND rp.kind <> 'fee'
ORDER BY rp.paid_at DESC
LIMIT {$limit}
SQL, ['from' => $fromDay->format('Y-m-d'), 'to' => $toDay->format('Y-m-d')]);

        return $rows;
    }

    public const array PLATFORMS = ['web', 'ios', 'android'];

    /**
     * @param list<array<string, mixed>> $rows
     * @param list<string> $columns
     * @return array<string, array<string, int>>
     */
    private static function byPlatform(array $rows, array $columns): array
    {
        $zero = array_fill_keys($columns, 0);
        $result = array_fill_keys(self::PLATFORMS, $zero);

        foreach ($rows as $row) {
            $platform = $row['platform'] ?? null;

            if (!is_string($platform) || !isset($result[$platform])) {
                continue;
            }

            foreach ($columns as $column) {
                $value = $row[$column] ?? 0;
                $result[$platform][$column] = is_numeric($value) ? (int) $value : 0;
            }
        }

        return $result;
    }
}
