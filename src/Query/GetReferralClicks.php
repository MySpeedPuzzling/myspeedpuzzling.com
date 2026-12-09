<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;

/**
 * Referral link clicks of one affiliate (docs/features/referral-program.md, "Link clicks"), bucketed in the
 * affiliate's own time zone. `clicked_at` is stored in UTC.
 */
readonly final class GetReferralClicks
{
    public function __construct(
        private Connection $database,
    ) {
    }

    public function totalCount(string $affiliatePlayerId): int
    {
        /** @var int|string|false $count */
        $count = $this->database->fetchOne(
            'SELECT COUNT(*) FROM referral_click WHERE affiliate_player_id = :playerId',
            ['playerId' => $affiliatePlayerId],
        );

        return (int) $count;
    }

    /**
     * Clicks per day from $firstDay to $lastDay (both included, local dates), days without clicks included as 0.
     *
     * @return array<string, int> Y-m-d => clicks, oldest first
     */
    public function perDay(string $affiliatePlayerId, DateTimeZone $timezone, DateTimeImmutable $firstDay, DateTimeImmutable $lastDay): array
    {
        $from = $firstDay->setTimezone($timezone)->setTime(0, 0);
        $to = $lastDay->setTimezone($timezone)->setTime(0, 0)->modify('+1 day');

        $rows = $this->database->fetchAllAssociative(<<<SQL
SELECT
    TO_CHAR((clicked_at AT TIME ZONE 'UTC') AT TIME ZONE :timezone, 'YYYY-MM-DD') AS day,
    COUNT(*) AS clicks
FROM referral_click
WHERE affiliate_player_id = :playerId
    AND clicked_at >= :from
    AND clicked_at < :to
GROUP BY day
SQL, [
            'playerId' => $affiliatePlayerId,
            'timezone' => $timezone->getName(),
            'from' => $this->utc($from),
            'to' => $this->utc($to),
        ]);

        $counts = [];
        /** @var array{day: string, clicks: int|string} $row */
        foreach ($rows as $row) {
            $counts[$row['day']] = (int) $row['clicks'];
        }

        $days = [];
        for ($day = $from; $day < $to; $day = $day->modify('+1 day')) {
            $key = $day->format('Y-m-d');
            $days[$key] = $counts[$key] ?? 0;
        }

        return $days;
    }

    /**
     * Clicks in each hour of one local day.
     *
     * @return array<int, int> hour 0-23 => clicks
     */
    public function perHour(string $affiliatePlayerId, DateTimeZone $timezone, DateTimeImmutable $day): array
    {
        $from = $day->setTimezone($timezone)->setTime(0, 0);
        $to = $from->modify('+1 day');

        $rows = $this->database->fetchAllAssociative(<<<SQL
SELECT
    EXTRACT(HOUR FROM (clicked_at AT TIME ZONE 'UTC') AT TIME ZONE :timezone)::int AS hour,
    COUNT(*) AS clicks
FROM referral_click
WHERE affiliate_player_id = :playerId
    AND clicked_at >= :from
    AND clicked_at < :to
GROUP BY hour
SQL, [
            'playerId' => $affiliatePlayerId,
            'timezone' => $timezone->getName(),
            'from' => $this->utc($from),
            'to' => $this->utc($to),
        ]);

        $hours = array_fill(0, 24, 0);
        /** @var array{hour: int|string, clicks: int|string} $row */
        foreach ($rows as $row) {
            $hours[(int) $row['hour']] = (int) $row['clicks'];
        }

        return $hours;
    }

    private function utc(DateTimeImmutable $moment): string
    {
        return $moment->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }
}
