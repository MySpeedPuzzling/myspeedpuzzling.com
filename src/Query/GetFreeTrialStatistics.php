<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Results\AnnouncementModalStatistics;
use SpeedPuzzling\Web\Results\FreeTrialCounts;
use SpeedPuzzling\Web\Results\FreeTrialStatistics;

/**
 * Admin numbers of the free trial (/admin/free-trial, docs/features/free-trial/README.md "Measurement"): what became
 * of the trials started on the web and in the apps, and how many players were shown each announcement modal.
 */
readonly final class GetFreeTrialStatistics
{
    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * @return list<AnnouncementModalStatistics>
     */
    public function modalImpressions(DateTimeImmutable $now): array
    {
        $query = <<<SQL
SELECT
    modal,
    COUNT(*) AS displayed,
    COUNT(seen_at) AS seen,
    COUNT(*) FILTER (WHERE displayed_at > :dayAgo) AS displayed_last_24_hours,
    COUNT(*) FILTER (WHERE displayed_at > :weekAgo) AS displayed_last_7_days,
    MIN(displayed_at) AS first_displayed_at,
    MAX(displayed_at) AS last_displayed_at
FROM player_modal_impression
GROUP BY modal
ORDER BY modal
SQL;

        /** @var list<array{modal: string, displayed: int|string, seen: int|string, displayed_last_24_hours: int|string, displayed_last_7_days: int|string, first_displayed_at: null|string, last_displayed_at: null|string}> $rows */
        $rows = $this->database
            ->executeQuery($query, [
                'dayAgo' => $now->modify('-24 hours')->format('Y-m-d H:i:s'),
                'weekAgo' => $now->modify('-7 days')->format('Y-m-d H:i:s'),
            ])
            ->fetchAllAssociative();

        return array_map(static fn (array $row): AnnouncementModalStatistics => new AnnouncementModalStatistics(
            modal: $row['modal'],
            displayed: (int) $row['displayed'],
            seen: (int) $row['seen'],
            displayedLast24Hours: (int) $row['displayed_last_24_hours'],
            displayedLast7Days: (int) $row['displayed_last_7_days'],
            firstDisplayedAt: $row['first_displayed_at'] !== null ? new DateTimeImmutable($row['first_displayed_at']) : null,
            lastDisplayedAt: $row['last_displayed_at'] !== null ? new DateTimeImmutable($row['last_displayed_at']) : null,
        ), $rows);
    }

    /**
     * Web trials are the `trial_*` columns of `membership` (10 free days, no card). App trials are the stores' intro
     * offer (1 week, card needed, turns paid by itself): they never write `trial_*`, their record is
     * `store_subscription.free_trial_started_at` - production chains only: sandbox purchases and the ones an admin
     * marked as a test are left out.
     */
    public function statistics(DateTimeImmutable $now): FreeTrialStatistics
    {
        $query = <<<SQL
WITH trials AS (
    SELECT
        'web' AS platform,
        COALESCE(m.trial_source, 'unknown') AS place,
        m.trial_started_at AS started_at,
        CASE
            WHEN m.trial_converted_at IS NOT NULL THEN 'subscribed'
            WHEN m.trial_ends_at > :now THEN 'in_trial'
            ELSE 'ended'
        END AS outcome,
        COALESCE(m.trial_converted_at <= m.trial_ends_at, false) AS during_trial,
        (
            m.trial_converted_at IS NOT NULL
            AND (m.stripe_subscription_id IS NOT NULL OR m.store_subscription_id IS NOT NULL)
            AND (m.ends_at IS NULL OR m.ends_at > :now)
        ) AS still_subscribed
    FROM membership m
    WHERE m.trial_started_at IS NOT NULL

    UNION ALL

    -- Subscribed = a paid period: the offer is over and the chain runs past the trial's end (a cancelled trial that
    -- lapsed never does, whatever offer phase the store reports afterwards). Only chains that ever had access count.
    SELECT
        s.store,
        NULL,
        s.free_trial_started_at,
        CASE
            WHEN s.offer_phase IS NULL AND (s.free_trial_ends_at IS NULL OR s.expires_at > s.free_trial_ends_at) THEN 'subscribed'
            WHEN s.offer_phase = 'free_trial' AND s.state IN ('active', 'grace') THEN 'in_trial'
            ELSE 'ended'
        END,
        false,
        s.offer_phase IS NULL AND (s.free_trial_ends_at IS NULL OR s.expires_at > s.free_trial_ends_at) AND s.state IN ('active', 'grace')
    FROM store_subscription s
    WHERE s.free_trial_started_at IS NOT NULL
        AND s.access_granted_at IS NOT NULL
        AND s.environment = 'production'
        AND s.marked_as_test_at IS NULL
)
SELECT
    platform,
    place,
    TO_CHAR(started_at, 'YYYY-MM') AS month,
    outcome,
    during_trial,
    still_subscribed,
    COUNT(*) AS trials,
    MIN(started_at) AS first_started_at
FROM trials
GROUP BY 1, 2, 3, 4, 5, 6
SQL;

        /** @var list<array{platform: string, place: null|string, month: string, outcome: string, during_trial: bool, still_subscribed: bool, trials: int|string, first_started_at: string}> $rows */
        $rows = $this->database
            ->executeQuery($query, ['now' => $now->format('Y-m-d H:i:s')])
            ->fetchAllAssociative();

        $empty = new FreeTrialCounts();
        $total = $empty;
        $byPlatform = [
            FreeTrialStatistics::WEB => $empty,
            FreeTrialStatistics::APP_STORE => $empty,
            FreeTrialStatistics::GOOGLE_PLAY => $empty,
        ];
        $webByPlace = [];
        $byMonth = [];
        $firstStartedAt = [];

        foreach ($rows as $row) {
            $trials = (int) $row['trials'];
            $subscribed = $row['outcome'] === 'subscribed' ? $trials : 0;
            $counts = new FreeTrialCounts(
                started: $trials,
                inTrial: $row['outcome'] === 'in_trial' ? $trials : 0,
                subscribed: $subscribed,
                subscribedDuringTrial: $row['during_trial'] ? $subscribed : 0,
                stillSubscribed: $row['still_subscribed'] ? $subscribed : 0,
                endedWithoutPaying: $row['outcome'] === 'ended' ? $trials : 0,
            );
            $platform = $row['platform'];

            $total = $total->plus($counts);
            $byPlatform[$platform] = ($byPlatform[$platform] ?? $empty)->plus($counts);
            $byMonth[$row['month']] = ($byMonth[$row['month']] ?? $empty)->plus($counts);

            if ($platform === FreeTrialStatistics::WEB) {
                $place = $row['place'] ?? 'unknown';
                $webByPlace[$place] = ($webByPlace[$place] ?? $empty)->plus($counts);
            }

            $startedAt = new DateTimeImmutable($row['first_started_at']);

            if (isset($firstStartedAt[$platform]) === false || $startedAt < $firstStartedAt[$platform]) {
                $firstStartedAt[$platform] = $startedAt;
            }
        }

        krsort($byMonth);
        uasort($webByPlace, static fn (FreeTrialCounts $a, FreeTrialCounts $b): int => $b->started <=> $a->started);

        /** @var int|string $eligiblePlayers */
        $eligiblePlayers = $this->database->fetchOne(
            'SELECT COUNT(*) FROM player WHERE NOT EXISTS (SELECT 1 FROM membership WHERE membership.player_id = player.id)',
        );

        return new FreeTrialStatistics(
            total: $total,
            byPlatform: $byPlatform,
            webByPlace: $webByPlace,
            byMonth: $byMonth,
            eligiblePlayers: (int) $eligiblePlayers,
            firstStartedAt: $firstStartedAt,
        );
    }
}
