<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\CompetitionSeriesNotFound;
use SpeedPuzzling\Web\Results\EventWizardSeriesEdition;
use SpeedPuzzling\Web\Results\EventWizardSeriesRound;
use SpeedPuzzling\Web\Results\EventWizardSeriesState;
use SpeedPuzzling\Web\Value\RoundCategory;

/**
 * What the event creation wizard's series path (W3) reads of a series. Organiser tooling - the callers check
 * COMPETITION_SERIES_EDIT; drafts (`is_draft` of the series and of its editions) are read on purpose: the wizard works on
 * a draft series and its draft editions.
 */
readonly final class GetEventWizardSeries
{
    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * @throws CompetitionSeriesNotFound
     */
    public function state(string $seriesId): EventWizardSeriesState
    {
        if (Uuid::isValid($seriesId) === false) {
            throw new CompetitionSeriesNotFound();
        }

        $query = <<<SQL
SELECT
    cs.is_draft,
    cs.added_by_player_id,
    (SELECT COUNT(*) FROM competition c WHERE c.series_id = cs.id) AS editions_count
FROM competition_series cs
WHERE cs.id = :seriesId
SQL;

        /** @var false|array{is_draft: bool, added_by_player_id: null|string, editions_count: int|string} $row */
        $row = $this->database->executeQuery($query, ['seriesId' => $seriesId])->fetchAssociative();

        if ($row === false) {
            throw new CompetitionSeriesNotFound();
        }

        return new EventWizardSeriesState(
            seriesId: strtolower($seriesId),
            isDraft: (bool) $row['is_draft'],
            editionsCount: (int) $row['editions_count'],
            addedByPlayerId: $row['added_by_player_id'] !== null ? strtolower($row['added_by_player_id']) : null,
        );
    }

    /**
     * Every edition of the series, drafts included, by day (undated last) - with its rounds by start
     *
     * @return list<EventWizardSeriesEdition>
     */
    public function editions(string $seriesId): array
    {
        if (Uuid::isValid($seriesId) === false) {
            return [];
        }

        $query = <<<SQL
SELECT
    c.id AS competition_id,
    c.name,
    c.is_draft,
    c.date_from,
    (SELECT COUNT(*) FROM competition_round cr WHERE cr.competition_id = c.id) AS rounds_count,
    (SELECT COUNT(*) FROM competition_round_puzzle crp JOIN competition_round cr ON cr.id = crp.round_id WHERE cr.competition_id = c.id) AS puzzles_count,
    (
        SELECT COALESCE(json_agg(json_build_object(
            'id', cr.id,
            'name', cr.name,
            'starts_at', cr.starts_at,
            'timezone', cr.timezone,
            'category', cr.category,
            'team_size', cr.team_size,
            'minutes_limit', cr.minutes_limit,
            'start_time_known', cr.start_time_known,
            'day_known', cr.day_known
        ) ORDER BY cr.starts_at, cr.id), '[]')
        FROM competition_round cr
        WHERE cr.competition_id = c.id
    ) AS rounds
FROM competition c
WHERE c.series_id = :seriesId
ORDER BY COALESCE(c.date_from, (SELECT MIN(cr.starts_at) FROM competition_round cr WHERE cr.competition_id = c.id)) NULLS LAST, c.id
SQL;

        /** @var list<array{competition_id: string, name: string, is_draft: bool, date_from: null|string, rounds_count: int|string, puzzles_count: int|string, rounds: string}> $rows */
        $rows = $this->database->executeQuery($query, ['seriesId' => $seriesId])->fetchAllAssociative();
        $utc = new DateTimeZone('UTC');

        return array_map(static fn (array $row): EventWizardSeriesEdition => new EventWizardSeriesEdition(
            competitionId: $row['competition_id'],
            name: $row['name'],
            isDraft: (bool) $row['is_draft'],
            dateFrom: $row['date_from'] !== null ? new DateTimeImmutable($row['date_from'], $utc) : null,
            roundsCount: (int) $row['rounds_count'],
            puzzlesCount: (int) $row['puzzles_count'],
            rounds: self::rounds($row['rounds']),
        ), $rows);
    }

    /**
     * The zone the series' latest round was set up in - null without a round with its own zone
     */
    public function latestRoundTimezone(string $seriesId): null|string
    {
        $timezone = $this->database->executeQuery(
            'SELECT cr.timezone FROM competition_round cr JOIN competition c ON c.id = cr.competition_id WHERE c.series_id = :seriesId AND cr.timezone IS NOT NULL ORDER BY cr.starts_at DESC, cr.id DESC LIMIT 1',
            ['seriesId' => $seriesId],
        )->fetchOne();

        return is_string($timezone) ? $timezone : null;
    }

    /**
     * @return list<EventWizardSeriesRound>
     */
    private static function rounds(string $json): array
    {
        /** @var list<array{id: string, name: string, starts_at: string, timezone: null|string, category: string, team_size: null|int, minutes_limit: null|int, start_time_known: bool, day_known?: bool}> $rounds */
        $rounds = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        $utc = new DateTimeZone('UTC');

        return array_map(static fn (array $round): EventWizardSeriesRound => new EventWizardSeriesRound(
            id: $round['id'],
            name: $round['name'],
            // json_build_object writes a timestamp without its zone - the column is UTC
            startsAt: new DateTimeImmutable($round['starts_at'], $utc),
            timezone: $round['timezone'],
            category: RoundCategory::from($round['category']),
            teamSize: $round['team_size'],
            minutesLimit: $round['minutes_limit'],
            startTimeKnown: $round['start_time_known'],
            dayKnown: $round['day_known'] ?? true,
        ), $rounds);
    }
}
