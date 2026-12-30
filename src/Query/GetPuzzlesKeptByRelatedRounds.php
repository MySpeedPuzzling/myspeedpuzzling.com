<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Doctrine\AmongUuidsFunction;
use SpeedPuzzling\Web\Results\PuzzleKeptByRound;
use SpeedPuzzling\Web\Value\RoundPuzzleReveal;
use SpeedPuzzling\Web\Value\RoundTimezone;

/**
 * Which of these puzzles another round near this one still keeps secret (its name or its picture): a round of the same
 * event, of an event of its series, or of an event of its league. A secret on the event's own pages counts too
 * (CompetitionRoundPuzzle::$hidesEverywhere false) - the puzzle's site-wide dates (Puzzle::isImageHiddenAt()) say nothing
 * of that one.
 *
 * Events with nothing in common are left out on purpose: an answer about them would tell that somebody hides the puzzle.
 * An unboxed puzzle that is not secret is no secret - only its picture waits for the results.
 */
readonly final class GetPuzzlesKeptByRelatedRounds
{
    public function __construct(
        private Connection $database,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @param array<string> $puzzleIds
     * @return array<string, PuzzleKeptByRound> by puzzle id, the round that keeps it the longest
     */
    public function among(array $puzzleIds, string $roundId): array
    {
        if ($puzzleIds === []) {
            return [];
        }

        // A secret one of an unboxed round keeps its picture until the results, as in SecretPuzzleHides::hideOf()
        $kept = 'crp.hide_until_round_starts AND ' . RoundPuzzleReveal::sqlImageHidden('crp', 'cr');
        $waitsForResults = '((cr.unboxed OR crp.unboxed) AND cr.results_first_published_at IS NULL)';
        $revealAt = RoundPuzzleReveal::sqlRevealAt('crp', 'cr');

        /** @var list<array{puzzle_id: string, puzzle_name: string, round_id: string, round_name: string, competition_id: string, competition_name: string, waits_for_results: bool, reveal_at: null|string, timezone: null|string, competition_country: null|string, series_country: null|string}> $rows */
        $rows = $this->database->fetchAllAssociative(
            <<<SQL
WITH own_event AS (
    SELECT c.id, c.series_id
    FROM competition_round cr
    INNER JOIN competition c ON c.id = cr.competition_id
    WHERE cr.id = :roundId
), own_league AS (
    SELECT l.id, l.series_id
    FROM league l
    INNER JOIN own_event ON own_event.series_id = l.series_id
    UNION
    SELECT l.id, l.series_id
    FROM own_event
    INNER JOIN competition_round cr ON cr.competition_id = own_event.id
    INNER JOIN league_week_round lwr ON lwr.round_id = cr.id
    INNER JOIN league_week lw ON lw.id = lwr.week_id
    INNER JOIN league l ON l.id = lw.league_id
)
SELECT DISTINCT ON (crp.puzzle_id)
    crp.puzzle_id::text AS puzzle_id,
    p.name AS puzzle_name,
    cr.id::text AS round_id,
    cr.name AS round_name,
    c.id::text AS competition_id,
    c.name AS competition_name,
    {$waitsForResults} AS waits_for_results,
    {$revealAt} AS reveal_at,
    cr.timezone,
    c.location_country_code AS competition_country,
    cs.location_country_code AS series_country
FROM competition_round_puzzle crp
INNER JOIN puzzle p ON p.id = crp.puzzle_id
INNER JOIN competition_round cr ON cr.id = crp.round_id
INNER JOIN competition c ON c.id = cr.competition_id
LEFT JOIN competition_series cs ON cs.id = c.series_id
CROSS JOIN own_event
WHERE crp.puzzle_id = ANY(CAST(:puzzleIds AS uuid[]))
    AND cr.id <> :roundId
    AND {$kept}
    AND (
        c.id = own_event.id
        OR c.series_id = own_event.series_id
        OR EXISTS (SELECT 1 FROM own_league WHERE own_league.series_id = c.series_id)
        OR EXISTS (
            SELECT 1
            FROM competition_round league_round
            INNER JOIN league_week_round lwr ON lwr.round_id = league_round.id
            INNER JOIN league_week lw ON lw.id = lwr.week_id
            INNER JOIN own_league ON own_league.id = lw.league_id
            WHERE league_round.competition_id = c.id
        )
    )
ORDER BY crp.puzzle_id, waits_for_results DESC, reveal_at DESC NULLS FIRST, cr.id
SQL,
            [
                'puzzleIds' => AmongUuidsFunction::listOf($puzzleIds),
                'roundId' => $roundId,
                'now' => $this->clock->now()->format('Y-m-d H:i:s'),
            ],
        );

        $keptBy = [];

        foreach ($rows as $row) {
            $keptBy[$row['puzzle_id']] = new PuzzleKeptByRound(
                puzzleId: $row['puzzle_id'],
                roundId: $row['round_id'],
                roundName: $row['round_name'],
                competitionId: $row['competition_id'],
                competitionName: $row['competition_name'],
                puzzleName: $row['puzzle_name'],
                until: $row['waits_for_results'] || $row['reveal_at'] === null ? null : new DateTimeImmutable($row['reveal_at']),
                waitsForResults: $row['waits_for_results'],
                timezone: RoundTimezone::resolve($row['timezone'], $row['competition_country'], $row['series_country']),
                timezoneAssumed: RoundTimezone::isAssumed($row['timezone'], $row['competition_country'], $row['series_country']),
            );
        }

        return $keptBy;
    }
}
