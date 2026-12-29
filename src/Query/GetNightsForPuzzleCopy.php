<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Value\League\LeagueRules;
use SpeedPuzzling\Web\Value\League\LeagueSeasonWord;
use SpeedPuzzling\Web\Value\RoundDay;
use SpeedPuzzling\Web\Value\RoundPuzzleFormat;
use SpeedPuzzling\Web\Value\RoundPuzzleLabel;
use SpeedPuzzling\Web\Value\RoundPuzzleSet;
use SpeedPuzzling\Web\Value\RoundTimezone;

/**
 * The other nights of a night's leagues that nothing has happened on yet - no result, never published, no stopwatch or
 * countdown, not online - and that are not over by their day; each with its places in the leagues and its puzzles. Whose
 * they are and whether they have begun: PuzzleCopyNights. Organiser side only.
 *
 * @phpstan-type NightForPuzzleCopy array{
 *     round_id: string,
 *     round_name: string,
 *     competition_id: string,
 *     competition_name: string,
 *     starts_at: DateTimeImmutable,
 *     timezone: string,
 *     time_known: bool,
 *     day_known: bool,
 *     puzzles: RoundPuzzleSet,
 *     placed: non-empty-list<array{league_id: string, league_name: string, season_word: LeagueSeasonWord, week: int, week_name: null|string, same_week: bool, division: null|string, place: null|string}>,
 * }
 */
readonly final class GetNightsForPuzzleCopy
{
    public function __construct(
        private Connection $database,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return array<string, NightForPuzzleCopy> by round id, by start
     */
    public function ofRound(string $roundId): array
    {
        $latestStart = RoundDay::sqlLatestStart('cr');
        $order = RoundPuzzleLabel::sqlOrder('crp');
        $seasonWord = LeagueRules::SEASON_WORD;

        /** @var list<array{round_id: string, round_name: string, competition_id: string, competition_name: string, starts_at: string, timezone: null|string, competition_country: null|string, series_country: null|string, time_known: bool, day_known: bool, puzzle_format: string, puzzles_to_solve: null|int, puzzles: string, league_id: string, league_name: string, season_word: null|string, week: int, week_name: null|string, same_week: bool, division: null|string, place: null|string}> $rows */
        $rows = $this->database->fetchAllAssociative(<<<SQL
WITH own_week AS (
    SELECT lw.id, lw.league_id
    FROM league_week_round lwr
    INNER JOIN league_week lw ON lw.id = lwr.week_id
    WHERE lwr.round_id = :roundId
)
SELECT
    cr.id::text AS round_id,
    cr.name AS round_name,
    c.id::text AS competition_id,
    c.name AS competition_name,
    cr.starts_at,
    cr.timezone,
    c.location_country_code AS competition_country,
    cs.location_country_code AS series_country,
    cr.start_time_known AS time_known,
    cr.day_known,
    cr.puzzle_format,
    cr.puzzles_to_solve,
    COALESCE((
        SELECT json_agg(json_build_object('id', crp.puzzle_id, 'label', crp.label) ORDER BY {$order})
        FROM competition_round_puzzle crp
        WHERE crp.round_id = cr.id
    ), '[]') AS puzzles,
    l.id::text AS league_id,
    l.name AS league_name,
    l.rules->>'{$seasonWord}' AS season_word,
    lw.position AS week,
    lw.name AS week_name,
    lw.id IN (SELECT id FROM own_week) AS same_week,
    ld.name AS division,
    lwr.place
FROM league_week lw
INNER JOIN league l ON l.id = lw.league_id
INNER JOIN league_week_round lwr ON lwr.week_id = lw.id
INNER JOIN competition_round cr ON cr.id = lwr.round_id
INNER JOIN competition c ON c.id = cr.competition_id
LEFT JOIN competition_series cs ON cs.id = c.series_id
LEFT JOIN league_division ld ON ld.id = lwr.league_division_id
WHERE lw.league_id IN (SELECT league_id FROM own_week)
    AND cr.id <> :roundId
    AND {$latestStart} > CAST(:notOver AS timestamp)
    AND cr.stopwatch_status IS NULL
    AND cr.results_published_at IS NULL
    AND cr.results_first_published_at IS NULL
    AND c.is_online = false
    AND NOT EXISTS (SELECT 1 FROM online_round timed WHERE timed.round_id = cr.id)
    AND NOT EXISTS (
        SELECT 1 FROM competition_participant_round entry
        WHERE entry.round_id = cr.id AND (entry.result_seconds IS NOT NULL OR entry.result_pieces_placed IS NOT NULL OR entry.result_did_not_start)
    )
    AND NOT EXISTS (
        SELECT 1 FROM competition_team entry
        WHERE entry.round_id = cr.id AND (entry.result_seconds IS NOT NULL OR entry.result_pieces_placed IS NOT NULL OR entry.result_did_not_start)
    )
ORDER BY cr.starts_at, c.name, lw.position, ld.position, cr.id, l.name, l.id
SQL, [
            'roundId' => $roundId,
            // A night with only its day known stands at noon of it: it is over with its day, not at noon
            'notOver' => $this->clock->now()->modify('-1 day')->format('Y-m-d H:i:s'),
        ]);

        $nights = [];

        foreach ($rows as $row) {
            $id = $row['round_id'];
            $placed = [
                'league_id' => $row['league_id'],
                'league_name' => $row['league_name'],
                'season_word' => LeagueSeasonWord::tryFrom($row['season_word'] ?? '') ?? LeagueSeasonWord::Week,
                'week' => $row['week'],
                'week_name' => $row['week_name'],
                'same_week' => $row['same_week'],
                'division' => $row['division'],
                'place' => $row['place'],
            ];

            if (isset($nights[$id])) {
                $nights[$id]['placed'][] = $placed;

                continue;
            }

            /** @var list<array{id: string, label: null|string}> $puzzles */
            $puzzles = json_decode($row['puzzles'], true, flags: JSON_THROW_ON_ERROR);

            $nights[$id] = [
                'round_id' => $id,
                'round_name' => $row['round_name'],
                'competition_id' => $row['competition_id'],
                'competition_name' => $row['competition_name'],
                'starts_at' => new DateTimeImmutable($row['starts_at'], new DateTimeZone('UTC')),
                'timezone' => RoundTimezone::resolve($row['timezone'], $row['competition_country'], $row['series_country']),
                'time_known' => $row['time_known'],
                'day_known' => $row['day_known'],
                'puzzles' => new RoundPuzzleSet(
                    array_column($puzzles, 'id'),
                    array_column($puzzles, 'label'),
                    RoundPuzzleFormat::from($row['puzzle_format']),
                    $row['puzzles_to_solve'],
                ),
                'placed' => [$placed],
            ];
        }

        return $nights;
    }
}
