<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Results\LeagueManage\ManagedLeague;
use SpeedPuzzling\Web\Value\League\LeagueKind;
use SpeedPuzzling\Web\Value\League\LeagueSeasonWord;
use SpeedPuzzling\Web\Value\RoundCategory;

/**
 * The leagues an organiser may edit (LeagueEditVoter's rule in one statement: an admin any, else the leagues whose home -
 * a series or an organization - they may edit, GetCompetitionPermissions; with `$withManaged` also those they only manage,
 * LEAGUE_MANAGE - never for the wizard, which is the home's team's): "Your leagues" (optionally of one home) and
 * "Add these nights to my league" from an event (`holdsEvent` = the league holds a round of it already). Organiser
 * tooling - unpublished leagues and draft homes included on purpose.
 */
readonly final class GetManagedLeagues
{
    public function __construct(
        private Connection $database,
        private GetCompetitionPermissions $getCompetitionPermissions,
    ) {
    }

    /**
     * @param bool $withManaged the leagues the player is a manager of (LeagueManager) too
     * @param bool $withRankings rankings over time too - only where a league is listed, never where its nights matter
     *
     * @return list<ManagedLeague> by name
     */
    public function forPlayer(string $playerId, bool $isAdmin, null|string $seriesId = null, null|string $organizationId = null, null|string $competitionId = null, bool $withRankings = false, bool $withManaged = false): array
    {
        $permissions = $this->getCompetitionPermissions->forPlayer($playerId);
        $seriesIds = $permissions->editableSeriesIds();
        $organizationIds = $permissions->organizationIds();
        $leagueIds = $withManaged ? $permissions->managedLeagueIds() : [];

        if ($isAdmin === false && $seriesIds === [] && $organizationIds === [] && $leagueIds === []) {
            return [];
        }

        /** @var list<array{id: string, name: string, category: string, published: bool, home_kind: string, home_id: string, home_name: string, week_count: int, team_count: int, holds_event: bool, fits_event: bool, kind: string, season_word: null|string}> $rows */
        $rows = $this->database->fetchAllAssociative(<<<SQL
SELECT
    l.id::text AS id,
    l.name,
    l.category,
    l.published_at IS NOT NULL AS published,
    CASE WHEN l.series_id IS NOT NULL THEN 'series' ELSE 'organization' END AS home_kind,
    COALESCE(cs.id, o.id)::text AS home_id,
    COALESCE(cs.name, o.name) AS home_name,
    (SELECT COUNT(*) FROM league_week lw WHERE lw.league_id = l.id AND lw.counts) AS week_count,
    (SELECT COUNT(*) FROM league_entrant le WHERE le.league_id = l.id AND le.removed_at IS NULL) AS team_count,
    EXISTS (
        SELECT 1 FROM league_week_round lwr
        INNER JOIN league_week lw ON lw.id = lwr.week_id
        INNER JOIN competition_round cr ON cr.id = lwr.round_id
        WHERE lw.league_id = l.id AND cr.competition_id::text = :competitionId
    ) AS holds_event,
    (
        EXISTS (SELECT 1 FROM competition_round fr WHERE fr.competition_id::text = :competitionId AND fr.category = l.category)
        OR NOT EXISTS (SELECT 1 FROM competition_round fr WHERE fr.competition_id::text = :competitionId)
    ) AS fits_event,
    l.kind,
    l.rules->>'seasonWord' AS season_word
FROM league l
LEFT JOIN competition_series cs ON cs.id = l.series_id
LEFT JOIN organization o ON o.id = l.organization_id
WHERE (:isAdmin OR l.series_id::text IN (:seriesIds) OR l.organization_id::text IN (:organizationIds) OR l.id::text IN (:leagueIds))
  AND (:withRankings OR l.kind = 'season')
  AND (:seriesId = '' OR l.series_id::text = :seriesId)
  AND (:organizationId = '' OR l.organization_id::text = :organizationId)
ORDER BY l.name, l.id
SQL, [
            'isAdmin' => $isAdmin,
            'withRankings' => $withRankings,
            'seriesIds' => $seriesIds === [] ? [''] : $seriesIds,
            'organizationIds' => $organizationIds === [] ? [''] : $organizationIds,
            'leagueIds' => $leagueIds === [] ? [''] : $leagueIds,
            'seriesId' => strtolower($seriesId ?? ''),
            'organizationId' => strtolower($organizationId ?? ''),
            'competitionId' => strtolower($competitionId ?? ''),
        ], [
            'isAdmin' => \Doctrine\DBAL\ParameterType::BOOLEAN,
            'withRankings' => \Doctrine\DBAL\ParameterType::BOOLEAN,
            'seriesIds' => ArrayParameterType::STRING,
            'organizationIds' => ArrayParameterType::STRING,
            'leagueIds' => ArrayParameterType::STRING,
        ]);

        return array_map(static fn (array $row): ManagedLeague => new ManagedLeague(
            id: $row['id'],
            name: $row['name'],
            category: RoundCategory::from($row['category']),
            published: $row['published'],
            homeKind: $row['home_kind'],
            homeId: $row['home_id'],
            homeName: $row['home_name'],
            weekCount: (int) $row['week_count'],
            teamCount: (int) $row['team_count'],
            holdsEvent: $row['holds_event'],
            fitsEvent: $row['fits_event'],
            kind: LeagueKind::from($row['kind']),
            seasonWord: LeagueSeasonWord::tryFrom($row['season_word'] ?? '') ?? LeagueSeasonWord::Week,
            managedOnly: $isAdmin === false && in_array($row['home_id'], $row['home_kind'] === 'series' ? $seriesIds : $organizationIds, true) === false,
        ), $rows);
    }
}
