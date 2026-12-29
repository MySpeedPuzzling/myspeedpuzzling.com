<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Value\RoundPuzzleFormat;
use SpeedPuzzling\Web\Value\RoundTimezone;
use SpeedPuzzling\Web\Value\StandingMissing;

/**
 * The nights of a league's manage pages in one statement: when and where each is, and how many of its entries have a
 * result - counted as the results desk counts them (GetRoundResultsOverview: solo = its people going to the event, pairs
 * and teams = its teams). Organiser-only: LeagueNights decides which nights' counts the viewer may read, and whether a
 * night of an event that is not `public` is named to them.
 */
readonly final class GetLeagueNightFacts
{
    public function __construct(
        private Connection $database,
    ) {
    }

    /**
     * @param list<string> $alsoRoundIds nights to describe that are not in the league (a refused save shows them)
     *
     * @return array<string, array{round_id: string, round_name: string, competition_id: string, competition_name: string, public: bool, starts_at: DateTimeImmutable, timezone: string, time_known: bool, day_known: bool, published: bool, place: string, entries: int, with_result: int, event_from: null|string, event_to: null|string, category: string, published_before: bool, online: bool, draft: bool, without_puzzle: int, no_show_standings: string, awards_night: null|string}> by round id
     */
    public function ofLeague(string $leagueId, array $alsoRoundIds = []): array
    {
        $going = CompetitionParticipantGoing::sql('cp');
        $public = IsCompetitionPubliclyVisible::SQL_CONDITION;
        $notDraft = IsCompetitionPubliclyVisible::SQL_NOT_DRAFT;
        $awardsNight = RoundAwardsNight::sqlDay('cr', ':leagueId');

        /** @var list<array{round_id: string, round_name: string, competition_id: string, competition_name: string, public: bool, starts_at: string, timezone: null|string, competition_country: null|string, series_country: null|string, time_known: bool, day_known: bool, published: bool, place: null|string, entries: int, with_result: int, event_from: null|string, event_to: null|string, category: string, published_before: bool, online: bool, draft: bool, without_puzzle: int, no_show_standings: null|string, awards_night: null|string}> $rows */
        $rows = $this->database->fetchAllAssociative(<<<SQL
SELECT
    cr.id::text AS round_id,
    cr.name AS round_name,
    c.id::text AS competition_id,
    c.name AS competition_name,
    {$public} AS public,
    NOT {$notDraft} AS draft,
    to_char(c.date_from, 'YYYY-MM-DD') AS event_from,
    to_char(c.date_to, 'YYYY-MM-DD') AS event_to,
    cr.starts_at,
    cr.timezone,
    c.location_country_code AS competition_country,
    cs.location_country_code AS series_country,
    cr.start_time_known AS time_known,
    cr.day_known,
    cr.results_published_at IS NOT NULL AS published,
    cr.results_first_published_at IS NOT NULL AS published_before,
    cr.category,
    EXISTS (SELECT 1 FROM online_round timed WHERE timed.round_id = cr.id) AS online,
    (
        SELECT MIN(placed.place)
        FROM league_week_round placed
        INNER JOIN league_week placed_week ON placed_week.id = placed.week_id
        WHERE placed.round_id = cr.id AND placed_week.league_id = :leagueId
    ) AS place,
    entries.total AS entries,
    entries.with_result,
    -- As the desk counts them: only where there was something to choose from
    CASE
        WHEN cr.puzzle_format = :pick AND (SELECT COUNT(*) FROM competition_round_puzzle choice WHERE choice.round_id = cr.id) > cr.puzzles_to_solve THEN entries.without_puzzle
        ELSE 0
    END AS without_puzzle,
    -- Public standings that score a missing result once the round is published (GetRoundStandingRules)
    (
        SELECT string_agg(s.name, ', ' ORDER BY s.position, s.created_at)
        FROM competition_standing s
        WHERE s.competition_id = cr.competition_id
            AND s.category = cr.category
            AND s.missing_rule = :noShow
            AND s.published_at IS NOT NULL
            AND s.round_ids @> jsonb_build_array(cr.id::text)
    ) AS no_show_standings,
    {$awardsNight} AS awards_night
FROM competition_round cr
INNER JOIN competition c ON c.id = cr.competition_id
LEFT JOIN competition_series cs ON cs.id = c.series_id
LEFT JOIN LATERAL (
    SELECT COUNT(*) AS total, COUNT(*) FILTER (WHERE entry.has_result) AS with_result, COUNT(*) FILTER (WHERE entry.solved AND entry.puzzle_chosen = false) AS without_puzzle
    FROM (
        SELECT (cpr.result_seconds IS NOT NULL OR cpr.result_pieces_placed IS NOT NULL OR cpr.result_did_not_start) AS has_result,
            (cpr.result_seconds IS NOT NULL OR cpr.result_pieces_placed IS NOT NULL) AS solved,
            (cpr.result_puzzles IS NOT NULL AND cpr.result_puzzles <> '[]'::jsonb) AS puzzle_chosen
        FROM competition_participant_round cpr
        INNER JOIN competition_participant cp ON cp.id = cpr.participant_id AND {$going}
        WHERE cpr.round_id = cr.id AND cr.category = 'solo'
        UNION ALL
        SELECT (ct.result_seconds IS NOT NULL OR ct.result_pieces_placed IS NOT NULL OR ct.result_did_not_start) AS has_result,
            (ct.result_seconds IS NOT NULL OR ct.result_pieces_placed IS NOT NULL) AS solved,
            (ct.result_puzzles IS NOT NULL AND ct.result_puzzles <> '[]'::jsonb) AS puzzle_chosen
        FROM competition_team ct
        WHERE ct.round_id = cr.id AND cr.category <> 'solo'
    ) entry
) entries ON TRUE
WHERE cr.id IN (
        SELECT lwr.round_id
        FROM league_week_round lwr
        INNER JOIN league_week lw ON lw.id = lwr.week_id
        WHERE lw.league_id = :leagueId
    )
    OR cr.id::text IN (:alsoRoundIds)
ORDER BY cr.starts_at, cr.name, cr.id
SQL, [
            'leagueId' => $leagueId,
            'pick' => RoundPuzzleFormat::Pick->value,
            'noShow' => StandingMissing::AsZeroPieces->value,
            'alsoRoundIds' => $alsoRoundIds === [] ? [''] : array_map(strtolower(...), $alsoRoundIds),
        ], [
            'alsoRoundIds' => ArrayParameterType::STRING,
        ]);

        $facts = [];

        foreach ($rows as $row) {
            $facts[$row['round_id']] = [
                'round_id' => $row['round_id'],
                'round_name' => $row['round_name'],
                'competition_id' => $row['competition_id'],
                'competition_name' => $row['competition_name'],
                'public' => $row['public'],
                'starts_at' => new DateTimeImmutable($row['starts_at'], new \DateTimeZone('UTC')),
                'timezone' => RoundTimezone::resolve($row['timezone'], $row['competition_country'], $row['series_country']),
                'time_known' => $row['time_known'],
                'day_known' => $row['day_known'],
                'published' => $row['published'],
                'place' => $row['place'] ?? '',
                'entries' => $row['entries'],
                'with_result' => $row['with_result'],
                'event_from' => $row['event_from'],
                'event_to' => $row['event_to'],
                'category' => $row['category'],
                'published_before' => $row['published_before'],
                'online' => $row['online'],
                'draft' => $row['draft'],
                'without_puzzle' => $row['without_puzzle'],
                'no_show_standings' => $row['no_show_standings'] ?? '',
                'awards_night' => $row['awards_night'],
            ];
        }

        return $facts;
    }
}
