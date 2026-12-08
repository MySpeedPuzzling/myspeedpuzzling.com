<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Query;

use DateTimeZone;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Services\Puzzled\PersonalityCalculator;
use SpeedPuzzling\Web\Services\Puzzled\RecapFacts;
use SpeedPuzzling\Web\Value\Puzzled\RankDistribution;
use SpeedPuzzling\Web\Value\PuzzledTier;

/**
 * The community's year for "Puzzled" (docs/features/puzzled-2026.md, PLAN §3-4), stored as the payload of
 * year_recap_community: ids and numbers only. About 1.2-1.5 s on production-sized data, so it is computed at most once
 * per 24 hours (ComputeYearRecapCommunityHandler).
 *
 * - `totals`: the year's solves and pieces counted from the results themselves - an imported result nobody has claimed
 *   counts like any other - and the people with a solve (trackers and registered pair/team members);
 * - `podium`: the three puzzles the most people solved (20 at least; never a secret puzzle, never a relay team's result -
 *   it is the event's, not the puzzle's: IsRelayResult);
 * - `solveCounts`: how many solves each person with one has, for "more puzzles than N %";
 * - `habits`: per personality, the distribution of the habit over everybody with 5+ solves - exactly what
 *   percent_rank() ranks against (RankDistribution);
 * - `personalities`: how many of them each personality picks (PersonalityCalculator - the same code as a player's).
 */
readonly final class GetYearRecapCommunityFacts
{
    public const int PODIUM_MINIMUM_PLAYERS = 20;

    public function __construct(
        private Connection $database,
        private ClockInterface $clock,
        private PersonalityCalculator $personalityCalculator,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function forYear(int $year): array
    {
        $parameters = $this->parameters($year);

        $isSolve = CountsAsSolve::condition('pst');
        $piecesPuzzled = CountsAsSolve::piecesPuzzled('pst', 'p.pieces_count');

        /** @var array{solves: int, pieces: null|int} $totals */
        $totals = $this->database->executeQuery(
            "SELECT COUNT(*) FILTER (WHERE {$isSolve}) AS solves, SUM({$piecesPuzzled}) AS pieces
            FROM puzzle_solving_time pst
            INNER JOIN puzzle p ON p.id = pst.puzzle_id
            WHERE pst.suspicious = false
                AND COALESCE(pst.finished_at, pst.tracked_at) >= :yearStart
                AND COALESCE(pst.finished_at, pst.tracked_at) < :yearEnd
                AND (p.hide_until IS NULL OR p.hide_until <= :now)",
            $parameters,
        )->fetchAssociative();

        $people = $this->habitsOfEveryone($parameters);

        $solveCounts = array_map(static fn (array $person): int => $person['solves'], $people);
        $regulars = array_values(array_filter($people, static fn (array $person): bool => $person['solves'] >= PuzzledTier::FULL_FROM_SOLVES));

        /** @var array<string, RankDistribution> $distributions */
        $distributions = [];

        foreach (YearRecapPersonResults::habitColumns() as $habit) {
            $distributions[$habit] = RankDistribution::of(array_map(static fn (array $person): float => $person['habits'][$habit], $regulars));
        }

        $personalities = [];

        foreach ($regulars as $person) {
            $personality = $this->personalityCalculator->pick($person['solves'], $person['habits'], $distributions);

            if ($personality !== null) {
                $personalities[$personality->value] = ($personalities[$personality->value] ?? 0) + 1;
            }
        }

        $payload = [
            'version' => RecapFacts::VERSION,
            'year' => $year,
            'totals' => [
                'puzzlers' => count($people),
                'solves' => $totals['solves'],
                'pieces' => $totals['pieces'] ?? 0,
            ],
            'podium' => $this->podium($parameters),
            'solveCounts' => RankDistribution::of($solveCounts)->toArray(),
            'habits' => array_map(static fn (RankDistribution $distribution): array => $distribution->toArray(), $distributions),
            'personalities' => $personalities,
        ];

        return array_filter($payload, static fn (mixed $fact): bool => $fact !== []);
    }

    /**
     * Everybody with a solve in the year - for the warm-up command.
     *
     * @return list<string>
     */
    public function playerIdsWithSolves(int $year): array
    {
        return array_map(static fn (array $person): string => $person['personId'], $this->habitsOfEveryone($this->parameters($year)));
    }

    /**
     * @param array{yearStart: string, yearEnd: string, now: string} $parameters
     * @return list<array{personId: string, solves: int, habits: array<string, float>}>
     */
    private function habitsOfEveryone(array $parameters): array
    {
        $personResults = YearRecapPersonResults::sqlOfEveryone();
        $habits = YearRecapPersonResults::sqlHabits(1);

        /** @var list<array<string, mixed>> $rows */
        $rows = $this->database->executeQuery(
            "WITH person_results AS ({$personResults}) {$habits} ORDER BY 1",
            $parameters,
        )->fetchAllAssociative();

        $people = [];

        foreach ($rows as $row) {
            $habitValues = [];

            foreach (YearRecapPersonResults::habitColumns() as $column) {
                $value = $row[$column] ?? null;
                $habitValues[$column] = is_numeric($value) ? (float) $value : 0.0;
            }

            $personId = $row['person_id'] ?? null;
            $solves = $row['solves'] ?? null;

            $people[] = [
                'personId' => is_string($personId) ? $personId : '',
                'solves' => is_numeric($solves) ? (int) $solves : 0,
                'habits' => $habitValues,
            ];
        }

        return $people;
    }

    /**
     * @param array{yearStart: string, yearEnd: string, now: string} $parameters
     * @return list<array{puzzleId: string, players: int}>
     */
    private function podium(array $parameters): array
    {
        $personResults = YearRecapPersonResults::sqlOfEveryone();
        $notRelay = IsRelayResult::notRelay('r');
        $minimum = self::PODIUM_MINIMUM_PLAYERS;

        /** @var list<array{puzzle_id: string, players: int}> $rows */
        $rows = $this->database->executeQuery(
            "WITH person_results AS ({$personResults})
            SELECT r.puzzle_id, COUNT(DISTINCT r.person_id) AS players
            FROM person_results r
            WHERE r.is_solve AND {$notRelay}
            GROUP BY r.puzzle_id
            HAVING COUNT(DISTINCT r.person_id) >= {$minimum}
            ORDER BY players DESC, r.puzzle_id
            LIMIT 3",
            $parameters,
        )->fetchAllAssociative();

        return array_map(static fn (array $row): array => ['puzzleId' => $row['puzzle_id'], 'players' => (int) $row['players']], $rows);
    }

    /**
     * @return array{yearStart: string, yearEnd: string, now: string}
     */
    private function parameters(int $year): array
    {
        return [
            'yearStart' => sprintf('%04d-01-01 00:00:00', $year),
            'yearEnd' => sprintf('%04d-01-01 00:00:00', $year + 1),
            'now' => $this->clock->now()->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
        ];
    }
}
