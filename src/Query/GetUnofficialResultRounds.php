<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\OnlineRound;
use SpeedPuzzling\Web\Results\UnofficialResults\UnofficialResultRound;
use SpeedPuzzling\Web\Value\RoundCategory;
use SpeedPuzzling\Web\Value\RoundTimezone;
use SpeedPuzzling\Web\Value\UnofficialResultWindow;

/**
 * The rounds of a venue's organisation that take unofficial results now (docs/features/online-competitions/venue-parts.md
 * §5): online rounds of its publicly visible online events (one-time events and its series' editions), whose clock has
 * ended and whose days for sending in have not run out (UnofficialResultWindow - the same rule the handler asks).
 * Names only, never a puzzle: the round's pieces are a number for the form's check. One statement; SQL narrows to the
 * rounds started in the last MAX_UNOFFICIAL_DAYS + 1 days, PHP decides.
 */
readonly final class GetUnofficialResultRounds
{
    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * @return list<UnofficialResultRound> soonest closing first
     */
    public function ofOrganization(string $organizationId, DateTimeImmutable $now): array
    {
        if (Uuid::isValid($organizationId) === false) {
            return [];
        }

        $visible = IsCompetitionPubliclyVisible::SQL_CONDITION;
        $online = EventIsOnline::sql('c', 'cs');
        $since = $now->modify('-' . (OnlineRound::MAX_UNOFFICIAL_DAYS + 1) . ' days');

        /** @var list<array{round_id: string, round_name: string, competition_id: string, competition_name: string, category: string, team_size: null|int, minutes_limit: null|int, stopwatch_status: null|string, stopwatch_started_at: null|string, stopwatch_stopped_at: null|string, unofficial_days: int, extra_minutes: null|int, timezone: null|string, country: null|string, series_country: null|string, pieces: null|int}> $rows */
        $rows = $this->database->fetchAllAssociative(
            <<<SQL
SELECT cr.id AS round_id, cr.name AS round_name, c.id AS competition_id, c.name AS competition_name, cr.category,
    cr.team_size, cr.minutes_limit, cr.stopwatch_status, cr.stopwatch_started_at, cr.stopwatch_stopped_at,
    o.unofficial_days, o.extra_minutes, cr.timezone, c.location_country_code AS country, cs.location_country_code AS series_country,
    (SELECT CASE WHEN bool_and(p.pieces_count > 0) THEN SUM(p.pieces_count) END FROM competition_round_puzzle crp INNER JOIN puzzle p ON p.id = crp.puzzle_id WHERE crp.round_id = cr.id) AS pieces
FROM competition c
LEFT JOIN competition_series cs ON cs.id = c.series_id
INNER JOIN competition_round cr ON cr.competition_id = c.id
INNER JOIN online_round o ON o.round_id = cr.id
WHERE (c.organization_id = :organizationId OR cs.organization_id = :organizationId)
    AND {$visible}
    AND {$online}
    AND o.unofficial_days > 0
    AND cr.stopwatch_started_at IS NOT NULL
    AND cr.stopwatch_started_at > CAST(:since AS timestamp)
ORDER BY cr.stopwatch_started_at, cr.id
SQL,
            ['organizationId' => strtolower($organizationId), 'since' => $since->format('Y-m-d H:i:s')],
        );

        $rounds = [];

        foreach ($rows as $row) {
            $closesAt = UnofficialResultWindow::fromColumns(
                $row['stopwatch_status'],
                $row['stopwatch_started_at'] !== null ? new DateTimeImmutable($row['stopwatch_started_at']) : null,
                $row['stopwatch_stopped_at'] !== null ? new DateTimeImmutable($row['stopwatch_stopped_at']) : null,
                $row['minutes_limit'] ?? 0,
                $row['unofficial_days'],
                $now,
                $row['extra_minutes'],
            );

            if ($closesAt === null) {
                continue;
            }

            $rounds[] = new UnofficialResultRound(
                roundId: $row['round_id'],
                roundName: $row['round_name'],
                competitionId: $row['competition_id'],
                competitionName: $row['competition_name'],
                category: RoundCategory::from($row['category']),
                teamSize: $row['team_size'],
                piecesCount: $row['pieces'] !== null ? (int) $row['pieces'] : null,
                closesAt: $closesAt,
                timezone: RoundTimezone::resolve($row['timezone'], $row['country'], $row['series_country']),
                timezoneAssumed: RoundTimezone::isAssumed($row['timezone'], $row['country'], $row['series_country']),
            );
        }

        usort($rounds, static fn (UnofficialResultRound $a, UnofficialResultRound $b): int => $a->closesAt <=> $b->closesAt);

        return $rounds;
    }

    /**
     * The venue's slug of the round's organisation - where a sender reads the answer ("Your time was accepted" leads
     * there); null when the event is not public or its organisation has no venue
     */
    public function venueSlugOfRound(string $roundId): null|string
    {
        if (Uuid::isValid($roundId) === false) {
            return null;
        }

        $visible = IsCompetitionPubliclyVisible::SQL_CONDITION;

        $slug = $this->database->fetchOne(
            <<<SQL
SELECT v.slug
FROM competition_round cr
INNER JOIN competition c ON c.id = cr.competition_id
LEFT JOIN competition_series cs ON cs.id = c.series_id
INNER JOIN online_venue v ON v.organization_id = COALESCE(c.organization_id, cs.organization_id)
WHERE cr.id = :roundId
    AND {$visible}
SQL,
            ['roundId' => strtolower($roundId)],
        );

        return is_string($slug) ? $slug : null;
    }
}
