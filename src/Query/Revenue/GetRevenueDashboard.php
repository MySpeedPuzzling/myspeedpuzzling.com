<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query\Revenue;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Results\Revenue\MrrGrowth;
use SpeedPuzzling\Web\Results\Revenue\RevenueMonth;
use SpeedPuzzling\Web\Results\Revenue\RevenueSplit;
use SpeedPuzzling\Web\Results\Revenue\SubscriptionsOfSpan;
use SpeedPuzzling\Web\Value\Revenue\FallbackExchangeRates;
use SpeedPuzzling\Web\Value\Revenue\WholeCrowns;

/**
 * The numbers of /admin/revenue (docs/features/revenue.md "The rules"), read from our own tables only - never Stripe.
 * Every amount is net: what reaches our account, the price less its tax and the fee of Stripe or the store. Days are
 * Prague days (the Stripe account's time zone): stored times are UTC, `PRAGUE_DAY` turns one into its date.
 *
 * Every statement starts with `SUBSCRIPTIONS`, the one place that says what a subscription is:
 * - `chain`: a Google token that replaced an older one (plan change, resubscribe) goes on with the older one's subscription;
 * - `paid`: the payments of subscriptions in their order. The first one is "new" and the others are renewals, whatever the
 *   ledger's kind says: after free days Stripe calls the first payment a renewal. A store subscription that pays again after
 *   a pause (Apple keeps the same row and forgets its end) starts a new `spell`;
 * - `free_months`: a voucher's free months of somebody who pays already - they begin when the paid period is over;
 * - `subs`: one row per spell, or per subscription that has not paid yet, with the net price of a month.
 *
 * Paying at a moment (`paying()`) = from the first payment until it is over, without the free months. Card, chart, months
 * and list all ask that one condition.
 *
 * Admin page: every player is shown, blocks and private profiles do not apply.
 */
readonly final class GetRevenueDashboard
{
    public const string PRAGUE_DAY = "((%s AT TIME ZONE 'UTC') AT TIME ZONE 'Europe/Prague')::date";

    public const array PLATFORMS = ['web', 'ios', 'android'];

    /** A store payment later than this after the period before it ended is somebody who came back (Apple retries for 60 days) */
    private const string PAUSE = '60 days';

    private const string SUBSCRIPTIONS = <<<SQL
WITH RECURSIVE fallback_rate (currency, czk_per_unit) AS (VALUES %FALLBACK_RATES%),
rate AS (
    SELECT DISTINCT ON (currency) currency, czk_per_unit FROM (
        SELECT currency, czk_per_unit, day FROM exchange_rate
        UNION ALL
        SELECT currency, czk_per_unit, DATE '1970-01-01' FROM fallback_rate
    ) known
    ORDER BY currency, day DESC
),
store_row AS (
    SELECT s.id::text AS ref, older.id::text AS older_ref, s.store, s.state, s.auto_renew, s.offer_phase, s.free_trial_ends_at,
        s.created_at, s.ended_seen_at, s.plan, s.player_id
    FROM store_subscription s
    LEFT JOIN store_subscription older ON older.store = s.store AND older.store_key = s.linked_store_key AND older.id <> s.id
        AND older.environment = 'production' AND older.marked_as_test_at IS NULL
    WHERE s.environment = 'production' AND s.marked_as_test_at IS NULL
),
chain AS (
    SELECT ref AS root, ref, 0 AS depth FROM store_row WHERE older_ref IS NULL
    UNION ALL
    SELECT chain.root, store_row.ref, chain.depth + 1
    FROM chain
    JOIN store_row ON store_row.older_ref = chain.ref
    WHERE chain.depth < 50
),
ordered AS (
    SELECT p.id, COALESCE(c.root, p.subscription_ref) AS subscription, p.subscription_ref, p.source, p.kind, p.paid_at, p.player_id,
        p.amount_czk, p.amount_czk - p.tax_czk - p.fee_czk AS net_czk, p.billing_interval,
        p.paid_at + CASE WHEN p.billing_interval = 'year' THEN INTERVAL '1 year' ELSE INTERVAL '1 month' END AS paid_until
    FROM revenue_payment p
    LEFT JOIN chain c ON c.ref = p.subscription_ref
    WHERE p.kind IN ('new', 'renewal', 'change') AND p.amount_czk > 0 AND p.subscription_ref IS NOT NULL
),
followed AS (
    SELECT ordered.*,
        LAG(paid_until) OVER in_order AS before_until,
        LAG(subscription_ref) OVER in_order AS before_ref
    FROM ordered
    WINDOW in_order AS (PARTITION BY subscription ORDER BY paid_at, id)
),
spelled AS (
    SELECT followed.*,
        COUNT(*) FILTER (WHERE source <> 'stripe' AND paid_at > before_until + INTERVAL '%PAUSE%') OVER (PARTITION BY subscription ORDER BY paid_at, id) AS spell
    FROM followed
),
paid AS MATERIALIZED (
    SELECT spelled.*, ROW_NUMBER() OVER (PARTITION BY subscription, spell ORDER BY paid_at, id) = 1 AS is_first
    FROM spelled
),
spells AS MATERIALIZED (
    SELECT DISTINCT ON (subscription, spell) subscription, spell, player_id, amount_czk, net_czk, billing_interval, paid_until,
        MIN(paid_at) OVER (PARTITION BY subscription, spell) AS first_paid_at,
        spell = MAX(spell) OVER (PARTITION BY subscription) AS is_last
    FROM paid
    ORDER BY subscription, spell, paid_at DESC, id DESC
),
free_months AS MATERIALIZED (
    SELECT r.stripe_subscription_id AS subscription, v.free_period_starts_at AS starts_at, v.free_period_ends_at AS ends_at
    FROM voucher v
    JOIN stripe_subscription_record r ON r.player_id = v.used_by_id
    -- The one that was paid before them: a later subscription of the same player has none of these months
    JOIN spells ON spells.subscription = r.stripe_subscription_id AND spells.first_paid_at < v.free_period_starts_at
    WHERE v.free_period_ends_at > v.free_period_starts_at
    UNION ALL
    -- Claimed before the voucher kept its period: Stripe's trial that ends after a payment
    SELECT r.stripe_subscription_id, MAX(paid.paid_until), r.trial_ends_at
    FROM stripe_subscription_record r
    JOIN paid ON paid.subscription = r.stripe_subscription_id AND paid.paid_at < r.trial_ends_at
    WHERE r.trial_ends_at IS NOT NULL
    GROUP BY r.stripe_subscription_id, r.trial_ends_at
    HAVING MAX(paid.paid_until) < r.trial_ends_at - INTERVAL '1 day'
),
account AS (
    SELECT
        'web'::text AS platform,
        r.stripe_subscription_id AS subscription,
        NULL::text AS store_subscription_id,
        r.player_id,
        r.started_at,
        r.trial_ends_at,
        r.ended_at,
        r.status IN ('active', 'past_due', 'trialing') AS alive,
        r.status = 'past_due' AS trouble,
        r.status = 'trialing' AS trial,
        r.cancelling,
        r.billing_interval,
        r.unit_amount * (100 - r.discount_percent) / 100.0
            * CASE WHEN r.currency = 'CZK' THEN 1 ELSE COALESCE((SELECT czk_per_unit FROM rate WHERE rate.currency = r.currency), 0) END AS price_czk
    FROM stripe_subscription_record r
    WHERE r.status NOT IN ('incomplete', 'incomplete_expired')
    UNION ALL
    SELECT * FROM (
        SELECT DISTINCT ON (c.root)
            CASE WHEN newest.store = 'app_store' THEN 'ios' ELSE 'android' END,
            c.root,
            newest.ref,
            newest.player_id,
            root.created_at,
            root.free_trial_ends_at,
            newest.ended_seen_at,
            newest.state IN ('active', 'grace', 'billing_retry'),
            newest.state IN ('grace', 'billing_retry'),
            newest.state = 'active' AND newest.offer_phase IS NOT DISTINCT FROM 'free_trial',
            NOT newest.auto_renew,
            CASE WHEN newest.plan = 'puzzlership_yearly' THEN 'year' ELSE 'month' END,
            -- The stores tell a price only with a payment
            NULL::numeric
        FROM chain c
        JOIN store_row newest ON newest.ref = c.ref
        JOIN store_row root ON root.ref = c.root
        ORDER BY c.root, c.depth DESC, newest.created_at DESC
    ) of_stores
),
subs AS MATERIALIZED (
    SELECT
        a.platform,
        a.subscription,
        a.store_subscription_id,
        COALESCE(a.player_id, s.player_id) AS player_id,
        CASE WHEN s.spell > 0 THEN s.first_paid_at ELSE a.started_at END AS started_at,
        CASE WHEN s.spell > 0 THEN NULL ELSE a.trial_ends_at END AS trial_ends_at,
        s.first_paid_at,
        CASE
            WHEN s.is_last = FALSE THEN s.paid_until
            WHEN a.alive THEN NULL
            ELSE GREATEST(COALESCE(a.ended_at, s.paid_until, a.started_at), s.first_paid_at)
        END AS ended_at,
        a.trouble AND s.is_last IS NOT FALSE AS trouble,
        a.trial AND s.first_paid_at IS NULL AS trial_now,
        a.cancelling AND s.is_last IS NOT FALSE AS cancelling,
        a.billing_interval,
        CASE WHEN s.amount_czk > 0 THEN
            ROUND(COALESCE(a.price_czk, s.amount_czk) * s.net_czk / s.amount_czk
                / CASE WHEN COALESCE(CASE WHEN a.price_czk IS NULL THEN s.billing_interval END, a.billing_interval) = 'year' THEN 12 ELSE 1 END)
            ELSE 0
        END AS mrr_czk
    FROM account a
    LEFT JOIN spells s ON s.subscription = a.subscription
)
SQL;

    public function __construct(
        private Connection $database,
    ) {
    }

    private static function subscriptionsSql(): string
    {
        // A currency without a kept Czech National Bank fixing still converts (FallbackExchangeRates)
        return str_replace(['%FALLBACK_RATES%', '%PAUSE%'], [FallbackExchangeRates::sqlValues(), self::PAUSE], self::SUBSCRIPTIONS);
    }

    /**
     * Has paid, is not over and has no free months at the moment (an SQL expression)
     */
    private static function paying(string $moment): string
    {
        return "(subs.first_paid_at <= {$moment} AND (subs.ended_at IS NULL OR subs.ended_at > {$moment}) AND NOT " . self::onFreeMonths($moment) . ')';
    }

    private static function onFreeMonths(string $moment): string
    {
        return "EXISTS (SELECT 1 FROM free_months f WHERE f.subscription = subs.subscription AND f.starts_at <= {$moment} AND f.ends_at > {$moment})";
    }

    /**
     * Changes whenever anything the dashboard counts from changes. Made of the rows themselves: their times have whole
     * seconds, so of two batches of a sync written in one second only the first would be noticed.
     */
    public function version(): string
    {
        $rows = static fn (string $columns, string $from): string => "(SELECT CONCAT_WS(',', COUNT(*), SUM(hashtextextended(ROW({$columns})::text, 0))) FROM {$from})";

        $value = $this->database->fetchOne('SELECT CONCAT_WS(' . implode(', ', [
            "';'",
            $rows('p.*', 'revenue_payment p'),
            $rows('r.*', 'stripe_subscription_record r'),
            // Without the store's whole last answer
            $rows('id, store, store_key, linked_store_key, environment, marked_as_test_at, player_id, plan, state, auto_renew, offer_phase, free_trial_ends_at, ended_seen_at, created_at, updated_at', 'store_subscription'),
            $rows('id, used_by_id, free_period_starts_at, free_period_ends_at', 'voucher WHERE free_period_ends_at IS NOT NULL'),
            $rows('currency, day, czk_per_unit', 'exchange_rate'),
        ]) . ')');

        return is_string($value) ? md5($value) : 'empty';
    }

    /**
     * The MRR now and what changed it since the month began
     */
    public function mrr(DateTimeImmutable $now): MrrGrowth
    {
        $subscriptions = self::subscriptionsSql();
        [$monthStart, $lastMonthStart, $lastMonthByNow] = self::momentsBefore($now);
        $payingNow = self::paying(':now::timestamp');
        $freeNow = self::onFreeMonths(':now::timestamp');
        $payingAtStart = self::paying(':month_start::timestamp');
        $payingLastStart = self::paying(':last_start::timestamp');
        $payingLastSame = self::paying(':last_same::timestamp');

        /** @var list<array<string, int|string>> $rows */
        $rows = $this->database->fetchAllAssociative(<<<SQL
{$subscriptions},
state AS MATERIALIZED (
    SELECT subs.*,
        COALESCE({$payingNow}, FALSE) AS paying,
        COALESCE({$payingAtStart}, FALSE) AS at_start,
        COALESCE({$payingLastStart}, FALSE) AS last_start,
        COALESCE({$payingLastSame}, FALSE) AS last_same,
        COALESCE(first_paid_at > :month_start::timestamp AND first_paid_at <= :now::timestamp, FALSE) AS began,
        COALESCE(ended_at > :month_start::timestamp AND ended_at <= :now::timestamp, FALSE) AS stopped,
        COALESCE(first_paid_at <= :now::timestamp AND (ended_at IS NULL OR ended_at > :now::timestamp) AND {$freeNow}, FALSE) AS on_free_months
    FROM subs
)
SELECT platform,
    COALESCE(SUM(mrr_czk) FILTER (WHERE paying), 0)::bigint AS mrr_czk,
    COALESCE(SUM(mrr_czk) FILTER (WHERE at_start), 0)::bigint AS start_czk,
    COALESCE(SUM(mrr_czk) FILTER (WHERE last_start), 0)::bigint AS last_start_czk,
    COALESCE(SUM(mrr_czk) FILTER (WHERE last_same), 0)::bigint AS last_same_czk,
    COUNT(*) FILTER (WHERE began) AS started,
    COALESCE(SUM(mrr_czk) FILTER (WHERE began), 0)::bigint AS started_czk,
    COUNT(*) FILTER (WHERE stopped AND (at_start OR began)) AS ended,
    COALESCE(SUM(mrr_czk) FILTER (WHERE stopped AND (at_start OR began)), 0)::bigint AS ended_czk,
    COALESCE(SUM(mrr_czk) FILTER (WHERE paying AND NOT at_start AND NOT began), 0)::bigint
        - COALESCE(SUM(mrr_czk) FILTER (WHERE on_free_months AND (at_start OR began)), 0)::bigint AS free_czk,
    COUNT(*) FILTER (WHERE paying) AS paying,
    COUNT(*) FILTER (WHERE paying AND cancelling) AS wont_renew,
    COALESCE(SUM(mrr_czk) FILTER (WHERE paying AND cancelling), 0)::bigint AS wont_renew_czk,
    COUNT(*) FILTER (WHERE paying AND trouble) AS trouble,
    COUNT(*) FILTER (WHERE on_free_months) AS on_free_months,
    COUNT(*) FILTER (WHERE trial_now) AS trials
FROM state
GROUP BY platform
SQL, [
            'now' => self::utc($now),
            'month_start' => $monthStart,
            'last_start' => $lastMonthStart,
            'last_same' => $lastMonthByNow,
        ]);

        return MrrGrowth::fromRows($rows);
    }

    /**
     * Prague's start of this month and of the last one, and the same day and hour of the last month (its end when it had
     * no such day) - as the database stores times
     *
     * @return array{string, string, string}
     */
    private static function momentsBefore(DateTimeImmutable $now): array
    {
        $prague = $now->setTimezone(new DateTimeZone('Europe/Prague'));
        $monthStart = $prague->modify('first day of this month')->setTime(0, 0);
        $lastMonthStart = $monthStart->modify('-1 month');
        $sameDay = $lastMonthStart->modify(sprintf('+%d days', (int) $prague->format('j') - 1))->setTime((int) $prague->format('G'), (int) $prague->format('i'), (int) $prague->format('s'));

        return array_map(
            self::utc(...),
            [$monthStart, $lastMonthStart, min($sameDay, $monthStart)],
        );
    }

    /**
     * A moment as the database stores times
     */
    private static function utc(DateTimeImmutable $moment): string
    {
        return $moment->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    /**
     * The revenue between the two Prague days (both included) and its parts
     */
    public function revenue(DateTimeImmutable $fromDay, DateTimeImmutable $toDay): RevenueSplit
    {
        $rows = $this->revenueRows("'all'", sprintf(self::PRAGUE_DAY, 'p.paid_at') . ' BETWEEN :from AND :to', [
            'from' => $fromDay->format('Y-m-d'),
            'to' => $toDay->format('Y-m-d'),
        ]);

        return RevenueSplit::fromRows($rows['all'] ?? []);
    }

    /**
     * @param array<string, string> $parameters
     * @return array<string, list<array{span: string, platform: string, part: string, kind: string, net_czk: int|string, paid_czk: int|string, payments: int|string, came_back: int|string, plan_changes: int|string}>> by span
     */
    private function revenueRows(string $span, string $condition, array $parameters): array
    {
        $subscriptions = self::subscriptionsSql();

        /** @var list<array{span: string, platform: string, part: string, kind: string, net_czk: int|string, paid_czk: int|string, payments: int|string, came_back: int|string, plan_changes: int|string}> $rows */
        $rows = $this->database->fetchAllAssociative(<<<SQL
{$subscriptions},
money AS (
    SELECT {$span} AS span, p.platform, p.kind, p.amount_czk, p.amount_czk - p.tax_czk - p.fee_czk AS net_czk,
        CASE
            WHEN p.kind IN ('refund', 'dispute') THEN 'back'
            WHEN p.kind = 'fee' THEN 'own'
            WHEN p.kind IN ('voucher', 'other') THEN 'once'
            WHEN COALESCE(paid.is_first, p.kind = 'new') THEN 'new'
            ELSE 'renewal'
        END AS part,
        COALESCE(paid.is_first AND payer.first_paid_at < paid.paid_at, FALSE) AS came_back,
        COALESCE(NOT paid.is_first, TRUE) AND (p.kind = 'change' OR paid.before_ref <> paid.subscription_ref) AS plan_changed
    FROM revenue_payment p
    LEFT JOIN paid ON paid.id = p.id
    LEFT JOIN (SELECT player_id, MIN(first_paid_at) AS first_paid_at FROM spells GROUP BY player_id) payer ON payer.player_id = paid.player_id
    WHERE {$condition}
)
SELECT span, platform, part, kind,
    SUM(net_czk) AS net_czk,
    COALESCE(SUM(amount_czk) FILTER (WHERE part IN ('new', 'renewal', 'once')), 0) AS paid_czk,
    COUNT(*) AS payments,
    COUNT(*) FILTER (WHERE came_back) AS came_back,
    COUNT(*) FILTER (WHERE plan_changed) AS plan_changes
FROM money
GROUP BY span, platform, part, kind
SQL, $parameters);

        $bySpan = [];

        foreach ($rows as $row) {
            $bySpan[$row['span']][] = $row;
        }

        return $bySpan;
    }

    /**
     * Subscriptions that began and stopped between the two Prague days (both included), free trials included
     */
    public function subscriptions(DateTimeImmutable $fromDay, DateTimeImmutable $toDay): SubscriptionsOfSpan
    {
        $subscriptions = self::subscriptionsSql();
        $startedDay = sprintf(self::PRAGUE_DAY, 'started_at');
        $endedDay = sprintf(self::PRAGUE_DAY, 'ended_at');

        /** @var list<array{platform: string, new: int|string, at_once: int|string, trials: int|string, ended: int|string, ended_trials: int|string}> $rows */
        $rows = $this->database->fetchAllAssociative(<<<SQL
{$subscriptions},
known AS (
    SELECT platform, first_paid_at, trial_ends_at,
        {$startedDay} BETWEEN :from AND :to AS is_new,
        ended_at IS NOT NULL AND {$endedDay} BETWEEN :from AND :to AS is_ended,
        COALESCE(first_paid_at <= started_at + INTERVAL '1 day', FALSE) AS at_once
    FROM subs
)
SELECT platform,
    COUNT(*) FILTER (WHERE is_new) AS new,
    COUNT(*) FILTER (WHERE is_new AND at_once) AS at_once,
    COUNT(*) FILTER (WHERE is_new AND NOT at_once AND trial_ends_at IS NOT NULL) AS trials,
    COUNT(*) FILTER (WHERE is_ended) AS ended,
    COUNT(*) FILTER (WHERE is_ended AND first_paid_at IS NULL AND trial_ends_at IS NOT NULL) AS ended_trials
FROM known
GROUP BY platform
SQL, ['from' => $fromDay->format('Y-m-d'), 'to' => $toDay->format('Y-m-d')]);

        $new = $ended = array_fill_keys(self::PLATFORMS, 0);
        $atOnce = $trials = $endedTrials = 0;

        foreach ($rows as $row) {
            $new[$row['platform']] = (int) $row['new'];
            $ended[$row['platform']] = (int) $row['ended'];
            $atOnce += (int) $row['at_once'];
            $trials += (int) $row['trials'];
            $endedTrials += (int) $row['ended_trials'];
        }

        return new SubscriptionsOfSpan($new, $atOnce, $trials, $ended, $endedTrials);
    }

    /**
     * Each Prague day of the month: new subscriptions and net revenue by platform, gift vouchers apart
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
    COALESCE(SUM(amount_czk - tax_czk - fee_czk) FILTER (WHERE kind <> 'voucher'), 0) AS subscriptions_czk,
    COALESCE(SUM(amount_czk - tax_czk - fee_czk) FILTER (WHERE kind = 'voucher'), 0) AS vouchers_czk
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
     * Each month since the first one, the newest last: the MRR at its end (this month: now), who began and stopped, the
     * revenue and its parts. Past MRR takes today's prices and rates - no old prices are kept.
     *
     * @return list<RevenueMonth>
     */
    public function months(DateTimeImmutable $firstMonth, DateTimeImmutable $now): array
    {
        $subscriptions = self::subscriptionsSql();
        $startedDay = sprintf(self::PRAGUE_DAY, 'started_at');
        $endedDay = sprintf(self::PRAGUE_DAY, 'ended_at');
        $paying = self::paying('m.moment');

        // One month more than shown: the first one's growth needs the month before
        /** @var list<array{month: string, mrr_czk: int|string, paying: int|string, new: int|string, ended: int|string}> $rows */
        $rows = $this->database->fetchAllAssociative(<<<SQL
{$subscriptions},
months AS (
    SELECT m::date AS month_start, LEAST((m + INTERVAL '1 month')::timestamp AT TIME ZONE 'Europe/Prague' AT TIME ZONE 'UTC', :now::timestamp) AS moment
    FROM generate_series(:first::date - INTERVAL '1 month', :today::date, INTERVAL '1 month') AS m
),
at_end AS (
    SELECT m.month_start, SUM(subs.mrr_czk) AS mrr_czk, COUNT(*) AS paying
    FROM months m
    JOIN subs ON {$paying}
    GROUP BY m.month_start
),
began AS (
    SELECT DATE_TRUNC('month', {$startedDay})::date AS month_start, COUNT(*) AS subscriptions FROM subs GROUP BY 1
),
stopped AS (
    SELECT DATE_TRUNC('month', {$endedDay})::date AS month_start, COUNT(*) AS subscriptions FROM subs WHERE ended_at IS NOT NULL GROUP BY 1
)
SELECT TO_CHAR(m.month_start, 'YYYY-MM') AS month, COALESCE(e.mrr_czk, 0)::bigint AS mrr_czk, COALESCE(e.paying, 0) AS paying,
    COALESCE(b.subscriptions, 0) AS new, COALESCE(s.subscriptions, 0) AS ended
FROM months m
LEFT JOIN at_end e ON e.month_start = m.month_start
LEFT JOIN began b ON b.month_start = m.month_start
LEFT JOIN stopped s ON s.month_start = m.month_start
ORDER BY m.month_start
SQL, [
            'first' => $firstMonth->format('Y-m-01'),
            'today' => $now->setTimezone(new DateTimeZone('Europe/Prague'))->format('Y-m-d'),
            'now' => self::utc($now),
        ]);

        $paidDay = sprintf(self::PRAGUE_DAY, 'p.paid_at');
        $revenue = $this->revenueRows("TO_CHAR({$paidDay}, 'YYYY-MM')", "{$paidDay} >= :first::date", ['first' => $firstMonth->format('Y-m-01')]);

        $months = [];
        $before = 0;

        foreach ($rows as $index => $row) {
            $mrr = WholeCrowns::of((int) $row['mrr_czk']);

            if ($index > 0) {
                $months[] = new RevenueMonth(
                    month: new DateTimeImmutable($row['month'] . '-01'),
                    mrr: $mrr,
                    mrrBefore: $before,
                    paying: (int) $row['paying'],
                    new: (int) $row['new'],
                    ended: (int) $row['ended'],
                    revenue: RevenueSplit::fromRows($revenue[$row['month']] ?? []),
                );
            }

            $before = $mrr;
        }

        return $months;
    }

    /**
     * The subscriptions that started in the period, free trials included - the rows behind subscriptions()'s `new`.
     * `status` is how the subscription stands now; `net_czk` what one period of it brings us (0 = nothing paid yet)
     *
     * @return list<array{started_at: string, platform: string, billing_interval: string, status: string, trial_ends_at: null|string, cancelling: bool, net_czk: int, store_subscription_id: null|string, player_id: null|string, player_name: null|string, player_code: null|string, player_registered_at: null|string, player_registered_from: null|string}>
     */
    public function newSubscriptions(DateTimeImmutable $fromDay, DateTimeImmutable $toDay, DateTimeImmutable $now, int $limit = 100): array
    {
        $subscriptions = self::subscriptionsSql();
        $startedDay = sprintf(self::PRAGUE_DAY, 'started_at');
        $freeNow = self::onFreeMonths(':now::timestamp');

        /** @var list<array{started_at: string, platform: string, billing_interval: string, status: string, trial_ends_at: null|string, cancelling: bool, net_czk: int, store_subscription_id: null|string, player_id: null|string, player_name: null|string, player_code: null|string, player_registered_at: null|string, player_registered_from: null|string}> $rows */
        $rows = $this->database->fetchAllAssociative(<<<SQL
{$subscriptions}
SELECT subs.started_at, subs.platform, subs.billing_interval, subs.trial_ends_at, subs.cancelling, subs.store_subscription_id,
    CASE
        WHEN subs.ended_at IS NOT NULL THEN 'ended'
        WHEN subs.trial_now THEN 'trial'
        WHEN subs.first_paid_at IS NULL THEN 'waiting'
        WHEN {$freeNow} THEN 'free_months'
        WHEN subs.trouble THEN 'trouble'
        ELSE 'paid'
    END AS status,
    (subs.mrr_czk * CASE WHEN subs.billing_interval = 'year' THEN 12 ELSE 1 END)::int AS net_czk,
    p.id AS player_id, p.name AS player_name, p.code AS player_code, p.registered_at AS player_registered_at, p.registered_from AS player_registered_from
FROM subs
LEFT JOIN player p ON p.id = subs.player_id
WHERE {$startedDay} BETWEEN :from AND :to
ORDER BY subs.started_at DESC
LIMIT {$limit}
SQL, ['from' => $fromDay->format('Y-m-d'), 'to' => $toDay->format('Y-m-d'), 'now' => self::utc($now)]);

        return $rows;
    }

    /**
     * The newest ledger rows of the period, with the player. `kind` says "new" for a subscription's first payment, as the
     * parts do.
     *
     * @return list<array{paid_at: string, platform: string, kind: string, amount: int, currency: string, net_czk: int, billing_interval: null|string, player_id: null|string, player_name: null|string, player_code: null|string, player_registered_at: null|string, player_registered_from: null|string}>
     */
    public function latestPayments(DateTimeImmutable $fromDay, DateTimeImmutable $toDay, int $limit = 30): array
    {
        $subscriptions = self::subscriptionsSql();
        $paidDay = sprintf(self::PRAGUE_DAY, 'rp.paid_at');

        /** @var list<array{paid_at: string, platform: string, kind: string, amount: int, currency: string, net_czk: int, billing_interval: null|string, player_id: null|string, player_name: null|string, player_code: null|string, player_registered_at: null|string, player_registered_from: null|string}> $rows */
        $rows = $this->database->fetchAllAssociative(<<<SQL
{$subscriptions}
SELECT rp.paid_at, rp.platform, rp.amount, rp.currency, rp.amount_czk - rp.tax_czk - rp.fee_czk AS net_czk, rp.billing_interval,
    CASE
        WHEN paid.is_first THEN 'new'
        WHEN rp.kind = 'change' OR paid.before_ref <> paid.subscription_ref THEN 'change'
        WHEN paid.id IS NOT NULL THEN 'renewal'
        ELSE rp.kind
    END AS kind,
    p.id AS player_id, p.name AS player_name, p.code AS player_code, p.registered_at AS player_registered_at, p.registered_from AS player_registered_from
FROM revenue_payment rp
LEFT JOIN paid ON paid.id = rp.id
LEFT JOIN player p ON p.id = rp.player_id
WHERE {$paidDay} BETWEEN :from AND :to AND rp.kind <> 'fee'
ORDER BY rp.paid_at DESC
LIMIT {$limit}
SQL, ['from' => $fromDay->format('Y-m-d'), 'to' => $toDay->format('Y-m-d')]);

        return $rows;
    }
}
