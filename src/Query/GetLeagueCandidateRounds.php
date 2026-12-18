<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Results\LeagueManage\LeagueCandidateRound;
use SpeedPuzzling\Web\Value\RoundCategory;
use SpeedPuzzling\Web\Value\RoundTimezone;

/**
 * The rounds an organiser may put into a league's weeks (plan v2 ORG, J16): of the league's category, of an event under
 * the league's home (a series: its editions; an organization: its events and its series' editions) or of an event the
 * organiser may edit (`$competitionIds`, e.g. the other state's nights) - each with its puzzles (a pool for a pick
 * round). Organiser tooling behind LEAGUE_EDIT: drafts included, puzzles named (the organiser's own rounds). One statement.
 */
readonly final class GetLeagueCandidateRounds
{
    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * @param list<string> $competitionIds events outside the home the organiser may edit
     *
     * @return list<LeagueCandidateRound> by start, event, name
     */
    public function forLeague(string $leagueId, RoundCategory $category, null|string $seriesId, null|string $organizationId, array $competitionIds, null|string $onlyCompetitionId = null, null|string $windowOfLeagueId = null, null|DateTimeImmutable $now = null): array
    {
        /** @var list<array{round_id: string, round_name: string, starts_at: string, timezone: null|string, competition_id: string, competition_name: string, competition_country: null|string, series_country: null|string, published: bool, in_another_league: bool, puzzles: string, day_known: bool}> $rows */
        $rows = $this->database->fetchAllAssociative(<<<SQL
SELECT
    cr.id::text AS round_id,
    cr.name AS round_name,
    cr.starts_at,
    cr.day_known,
    cr.timezone,
    c.id::text AS competition_id,
    c.name AS competition_name,
    c.location_country_code AS competition_country,
    cs.location_country_code AS series_country,
    cr.results_published_at IS NOT NULL AS published,
    EXISTS (
        SELECT 1 FROM league_week_round owr INNER JOIN league_week ow ON ow.id = owr.week_id
        WHERE owr.round_id = cr.id AND ow.league_id::text <> :leagueId
    ) AS in_another_league,
    COALESCE(
        (SELECT json_agg(json_build_object('id', p.id::text, 'name', p.name) ORDER BY crp.position, p.name)
         FROM competition_round_puzzle crp INNER JOIN puzzle p ON p.id = crp.puzzle_id
         WHERE crp.round_id = cr.id),
        '[]'
    ) AS puzzles
FROM competition_round cr
INNER JOIN competition c ON c.id = cr.competition_id
LEFT JOIN competition_series cs ON cs.id = c.series_id
LEFT JOIN LATERAL (
    SELECT COALESCE(MIN(lr.starts_at), MIN(lw.starts_on)::timestamp) AS first_at, COALESCE(MAX(lr.starts_at), MAX(lw.starts_on)::timestamp) AS last_at
    FROM league_week lw
    LEFT JOIN league_week_round lwr ON lwr.week_id = lw.id
    LEFT JOIN competition_round lr ON lr.id = lwr.round_id
    WHERE lw.league_id::text = :windowOfLeagueId
) span ON TRUE
WHERE cr.category = :category
  AND (:onlyCompetitionId = '' OR c.id::text = :onlyCompetitionId)
  AND (
      c.series_id::text = :seriesId
      OR COALESCE(c.organization_id, cs.organization_id)::text = :organizationId
      OR c.id::text IN (:competitionIds)
  )
  -- The weeks page's pickers: only nights near the league's own (its nights' span, its weeks' days while they are empty, or now) +- 8 weeks,
  -- so a busy organiser's years of rounds are not offered on every week card
  AND (
      :windowOfLeagueId = ''
      OR cr.starts_at BETWEEN
          COALESCE(span.first_at, CAST(:now AS timestamp)) - INTERVAL '8 weeks'
          AND COALESCE(span.last_at, CAST(:now AS timestamp)) + INTERVAL '8 weeks'
  )
ORDER BY cr.starts_at, c.name, cr.name, cr.id
SQL, [
            'leagueId' => strtolower($leagueId),
            'category' => $category->value,
            'onlyCompetitionId' => strtolower($onlyCompetitionId ?? ''),
            'seriesId' => strtolower($seriesId ?? '-'),
            'organizationId' => strtolower($organizationId ?? '-'),
            'competitionIds' => $competitionIds === [] ? [''] : array_map(strtolower(...), $competitionIds),
            'windowOfLeagueId' => strtolower($windowOfLeagueId ?? ''),
            'now' => ($now ?? new DateTimeImmutable('2000-01-01'))->format('Y-m-d H:i:s'),
        ], [
            'competitionIds' => ArrayParameterType::STRING,
        ]);

        return array_map(static function (array $row): LeagueCandidateRound {
            /** @var list<array{id: string, name: string}> $puzzles */
            $puzzles = json_decode($row['puzzles'], true, flags: JSON_THROW_ON_ERROR);

            return new LeagueCandidateRound(
                roundId: $row['round_id'],
                roundName: $row['round_name'],
                startsAt: new DateTimeImmutable($row['starts_at'], new \DateTimeZone('UTC')),
                timezone: RoundTimezone::resolve($row['timezone'], $row['competition_country'], $row['series_country']),
                competitionId: $row['competition_id'],
                competitionName: $row['competition_name'],
                published: $row['published'],
                inAnotherLeague: $row['in_another_league'],
                puzzles: $puzzles,
                dayKnown: $row['day_known'],
            );
        }, $rows);
    }
}
