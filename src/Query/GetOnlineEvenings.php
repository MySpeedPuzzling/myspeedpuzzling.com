<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Results\OnlineEveningOrganization;
use SpeedPuzzling\Web\Results\OnlineEveningPrefill;
use SpeedPuzzling\Web\Results\OnlineEveningPrefillRound;
use SpeedPuzzling\Web\Results\OnlineEveningSettings;
use SpeedPuzzling\Web\Value\OnlineCameraMode;
use SpeedPuzzling\Web\Value\RoundCategory;
use SpeedPuzzling\Web\Value\RoundTimezone;

/**
 * "An online evening" (creation-wizard.md "An online evening"): organiser tooling over the player's own organisations -
 * which of them have an online venue (the entry's card), and what the latest online event of one looked like (the new
 * evening's rounds start as its rounds). Drafts and events waiting for approval count: they are the team's own.
 */
readonly final class GetOnlineEvenings
{
    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * The organisations with an online venue whose team the player is on (the creator or a maintainer - never every
     * organisation for an admin), not rejected, by name. One statement.
     *
     * @return list<OnlineEveningOrganization>
     */
    public function organizationsOf(string $playerId): array
    {
        if (Uuid::isValid($playerId) === false) {
            return [];
        }

        $query = <<<SQL
SELECT o.id::text AS id, o.name, o.country_code, o.approved_at IS NOT NULL AS is_approved
FROM organization o
JOIN online_venue v ON v.organization_id = o.id
WHERE o.rejected_at IS NULL
    AND (o.added_by_player_id = :playerId OR EXISTS (SELECT 1 FROM organization_maintainer om WHERE om.organization_id = o.id AND om.player_id = :playerId))
ORDER BY o.name, o.id
SQL;

        /** @var list<array{id: string, name: string, country_code: null|string, is_approved: bool}> $rows */
        $rows = $this->database->fetchAllAssociative($query, ['playerId' => $playerId]);

        return array_map(static fn (array $row): OnlineEveningOrganization => new OnlineEveningOrganization(
            id: $row['id'],
            name: $row['name'],
            countryCode: $row['country_code'],
            isApproved: $row['is_approved'],
        ), $rows);
    }

    /**
     * The organisation's online event (one-time or a date of its series) whose last round started latest, with its rounds
     * - null when it has none. One statement.
     */
    public function prefillOf(string $organizationId): null|OnlineEveningPrefill
    {
        if (Uuid::isValid($organizationId) === false) {
            return null;
        }

        $online = EventIsOnline::sql('c', 'cs');

        $query = <<<SQL
WITH latest AS (
    SELECT c.id
    FROM competition c
    LEFT JOIN competition_series cs ON cs.id = c.series_id
    JOIN LATERAL (SELECT MAX(r.starts_at) AS last_start FROM competition_round r WHERE r.competition_id = c.id) rounds ON rounds.last_start IS NOT NULL
    WHERE COALESCE(c.organization_id, cs.organization_id) = :organizationId
        AND c.rejected_at IS NULL
        AND {$online}
    ORDER BY rounds.last_start DESC, c.id DESC
    LIMIT 1
)
SELECT c.name, c.date_from, c.location_country_code, cs.location_country_code AS series_country_code,
    cr.category, cr.minutes_limit, cr.starts_at, cr.timezone, cr.team_size, cr.start_time_known
FROM latest
JOIN competition c ON c.id = latest.id
LEFT JOIN competition_series cs ON cs.id = c.series_id
JOIN competition_round cr ON cr.competition_id = c.id
ORDER BY cr.starts_at, cr.id
SQL;

        /** @var list<array{name: string, date_from: null|string, location_country_code: null|string, series_country_code: null|string, category: string, minutes_limit: null|int, starts_at: string, timezone: null|string, team_size: null|int, start_time_known: bool}> $rows */
        $rows = $this->database->fetchAllAssociative($query, ['organizationId' => $organizationId]);

        if ($rows === []) {
            return null;
        }

        $first = $rows[0];
        $rounds = [];

        foreach ($rows as $row) {
            $rounds[] = new OnlineEveningPrefillRound(
                category: RoundCategory::tryFrom($row['category']) ?? RoundCategory::Solo,
                startsAt: $row['start_time_known'] ? new DateTimeImmutable($row['starts_at'], new \DateTimeZone('UTC')) : null,
                minutesLimit: $row['minutes_limit'],
                teamSize: $row['team_size'],
            );
        }

        return new OnlineEveningPrefill(
            eventName: $first['name'],
            day: $first['date_from'] !== null ? new DateTimeImmutable($first['date_from']) : null,
            timezone: RoundTimezone::resolve($first['timezone'], $first['location_country_code'], $first['series_country_code']),
            rounds: $rounds,
        );
    }

    /**
     * The organisation's latest event that has a round with online timing (by its last such round's start) - whose online
     * settings a new evening takes; null when it has none. One statement.
     */
    public function settingsOf(string $organizationId): null|OnlineEveningSettings
    {
        if (Uuid::isValid($organizationId) === false) {
            return null;
        }

        /** @var false|array{id: string, name: string, camera_mode: string} $row */
        $row = $this->database->fetchAssociative(
            <<<SQL
SELECT c.id::text AS id, c.name, o.camera_mode
FROM competition c
LEFT JOIN competition_series cs ON cs.id = c.series_id
JOIN competition_round r ON r.competition_id = c.id
JOIN online_round o ON o.round_id = r.id
WHERE COALESCE(c.organization_id, cs.organization_id) = :organizationId
    AND c.rejected_at IS NULL
ORDER BY r.starts_at DESC, c.id DESC, r.id DESC
LIMIT 1
SQL,
            ['organizationId' => $organizationId],
        );

        return $row === false ? null : new OnlineEveningSettings(
            competitionId: $row['id'],
            eventName: $row['name'],
            cameraMode: OnlineCameraMode::from($row['camera_mode']),
        );
    }
}
