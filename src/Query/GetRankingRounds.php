<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Results\League\Ranking\RankingRound;
use SpeedPuzzling\Web\Value\RoundTimezone;

/**
 * Which rounds make points of a ranking over time (docs/features/leagues/ranking.md): individual rounds with published
 * official results of publicly visible events of the ranking's home. The one rule of it, for the writers and - as SQL -
 * for every reader, so a round taken back, an event turned draft or moved away is gone at once, whatever is stored.
 */
readonly final class GetRankingRounds
{
    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * Needs `l` (league), `cr` (round), `c` (its event) and `cs` (the event's series).
     */
    public static function sqlInRanking(): string
    {
        $visible = IsCompetitionPubliclyVisible::SQL_CONDITION;

        return <<<SQL
(
    cr.category = 'solo' AND cr.results_published_at IS NOT NULL
    AND (c.series_id = l.series_id OR COALESCE(cs.organization_id, c.organization_id) = l.organization_id)
    AND {$visible}
)
SQL;
    }

    public static function sqlLeftOut(): string
    {
        return 'EXISTS (SELECT 1 FROM league_ranking_left_out_round lo WHERE lo.league_id = l.id AND lo.round_id = cr.id)';
    }

    /**
     * What counts as one competition toward the minimum when "a competition counts once" (RankingEventCounts::Once, Jan
     * 2026-12-20): the event and the round's set of puzzles - every solo round with a set of its own is one (sets {A,B} and
     * {A,C} are two), two rounds of an event with the same set (a qualifier and its final) are one. A round without a
     * puzzle on record adds no competition: it takes the first set (in text order) of its event's solo rounds, and only
     * in an event without any puzzle on record is it the event alone. Needs `cr` (round) and `c` (its event); a text.
     */
    public static function sqlCountKey(): string
    {
        return <<<SQL
(c.id::text || COALESCE(':' || COALESCE(
    (SELECT string_agg(crp.puzzle_id::text, ',' ORDER BY crp.puzzle_id::text) FROM competition_round_puzzle crp WHERE crp.round_id = cr.id),
    (SELECT MIN(sets.puzzles) FROM (
        SELECT string_agg(crp2.puzzle_id::text, ',' ORDER BY crp2.puzzle_id::text) AS puzzles
        FROM competition_round cr2 INNER JOIN competition_round_puzzle crp2 ON crp2.round_id = cr2.id
        WHERE cr2.competition_id = c.id AND cr2.category = 'solo'
        GROUP BY cr2.id
    ) sets)
), ''))
SQL;
    }

    /**
     * @param null|list<string> $roundIds null = every round
     *
     * @return array<string, RankingRound> round id (lower case) => round, the newest first; the left out ones are marked
     */
    public function ofLeague(string $leagueId, null|array $roundIds = null): array
    {
        $inRanking = self::sqlInRanking();
        $leftOut = self::sqlLeftOut();
        $countKey = self::sqlCountKey();
        $only = $roundIds !== null ? 'AND cr.id IN (:roundIds)' : '';

        /** @var list<array{id: string, name: string, event_name: string, starts_at: string, timezone: null|string, country: null|string, series_country: null|string, minutes_limit: null|int, left_out: bool, count_key: string}> $rows */
        $rows = $this->database->fetchAllAssociative(<<<SQL
SELECT cr.id, cr.name, c.name AS event_name, cr.starts_at, cr.timezone, c.location_country_code AS country, cs.location_country_code AS series_country, cr.minutes_limit, {$leftOut} AS left_out,
    {$countKey} AS count_key
FROM league l
INNER JOIN competition c ON c.series_id = l.series_id OR c.organization_id = l.organization_id OR c.series_id IN (SELECT hs.id FROM competition_series hs WHERE hs.organization_id = l.organization_id)
LEFT JOIN competition_series cs ON cs.id = c.series_id
INNER JOIN competition_round cr ON cr.competition_id = c.id
WHERE l.id = :leagueId AND {$inRanking} {$only}
ORDER BY cr.starts_at DESC, cr.id
SQL, ['leagueId' => $leagueId, 'roundIds' => $roundIds === [] ? ['00000000-0000-0000-0000-000000000000'] : $roundIds ?? []], ['roundIds' => ArrayParameterType::STRING]);

        $rounds = [];

        foreach ($rows as $row) {
            $rounds[strtolower($row['id'])] = new RankingRound(
                strtolower($row['id']),
                $row['name'],
                $row['event_name'],
                (new DateTimeImmutable($row['starts_at'], new DateTimeZone('UTC')))->setTimezone(new DateTimeZone(RoundTimezone::resolve($row['timezone'], $row['country'], $row['series_country'])))->format('Y-m-d'),
                $row['minutes_limit'],
                $row['left_out'],
                strtolower($row['count_key']),
            );
        }

        return $rounds;
    }

    /**
     * The rankings a round's results matter to: published ones, and those it made lines in (it may have just stopped
     * counting). Results entered before the round is published matter to none.
     *
     * @param list<string> $roundIds
     *
     * @return list<array{leagueId: string, roundId: string}>
     */
    public function rankingsOfRounds(array $roundIds): array
    {
        if ($roundIds === []) {
            return [];
        }

        /** @var list<array{league_id: string, round_id: string}> $rows */
        $rows = $this->database->fetchAllAssociative(<<<SQL
SELECT l.id AS league_id, cr.id AS round_id
FROM competition_round cr
INNER JOIN competition c ON c.id = cr.competition_id
LEFT JOIN competition_series cs ON cs.id = c.series_id
INNER JOIN league l ON l.kind = 'rolling' AND (
    (cr.category = 'solo' AND cr.results_published_at IS NOT NULL AND (l.series_id = c.series_id OR l.organization_id = COALESCE(cs.organization_id, c.organization_id)))
    OR EXISTS (SELECT 1 FROM league_ranking_point rp WHERE rp.league_id = l.id AND rp.round_id = cr.id)
)
WHERE cr.id IN (:roundIds)
ORDER BY l.id, cr.id
SQL, ['roundIds' => $roundIds], ['roundIds' => ArrayParameterType::STRING]);

        return array_map(static fn (array $row): array => ['leagueId' => strtolower($row['league_id']), 'roundId' => strtolower($row['round_id'])], $rows);
    }

    /**
     * @return list<string> every individual round of an event
     */
    public function soloRoundsOf(string $competitionId): array
    {
        /** @var list<string> $ids */
        $ids = $this->database->fetchFirstColumn("SELECT id::text FROM competition_round WHERE competition_id = :id AND category = 'solo' ORDER BY id", ['id' => $competitionId]);

        return $ids;
    }

    /**
     * @return list<string> the ids of all rankings over time
     */
    public function allRankings(): array
    {
        /** @var list<string> $ids */
        $ids = $this->database->fetchFirstColumn("SELECT id::text FROM league WHERE kind = 'rolling' ORDER BY id");

        return $ids;
    }
}
