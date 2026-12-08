<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\Puzzled;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Query\GetYearRecapCommunityFacts;
use SpeedPuzzling\Web\Query\GetYearRecapFacts;
use SpeedPuzzling\Web\Query\YearRecapPersonResults;
use SpeedPuzzling\Web\Services\Puzzled\PersonalityCalculator;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\Puzzled\YearRecapSeeding;
use SpeedPuzzling\Web\Value\Puzzled\RankDistribution;
use SpeedPuzzling\Web\Value\PuzzledPersonality;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The PHP personality pick (PersonalityCalculator over the stored community snapshot and a player's stored habits)
 * must pick exactly what Postgres' percent_rank() ranking picks (lab q6, with team membership and the fixed tie order):
 * ~30 made-up players with ties, zero habits, a player without exact days, a team-only member, 4 and 5 solves.
 */
final class PersonalityParityTest extends KernelTestCase
{
    private const int YEAR = 2023;

    private Connection $database;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->database = self::getContainer()->get(Connection::class);
    }

    public function testThePhpPickIsTheSqlPick(): void
    {
        $playerIds = $this->seed();

        // Stored and read back like the real thing: through JSON
        $community = self::jsonRoundTrip(self::getContainer()->get(GetYearRecapCommunityFacts::class)->forYear(self::YEAR));
        $distributions = [];

        $storedHabits = $community['habits'];
        self::assertIsArray($storedHabits);

        foreach ($storedHabits as $habit => $stored) {
            self::assertIsArray($stored);
            $distributions[(string) $habit] = RankDistribution::fromArray($stored);
        }

        $sql = $this->sqlRanking();
        self::assertGreaterThanOrEqual(25, count($sql), 'players with 5+ solves');

        $calculator = self::getContainer()->get(PersonalityCalculator::class);
        $facts = self::getContainer()->get(GetYearRecapFacts::class);
        $picked = [];

        foreach ($playerIds as $playerId) {
            $payload = self::jsonRoundTrip($facts->forPlayer($playerId, self::YEAR));
            $solves = YearRecapSeeding::at($payload, 'counts', 'solves');
            $habits = $payload['habits'] ?? [];
            self::assertIsInt($solves);
            self::assertIsArray($habits);

            $personality = $habits === [] ? null : $calculator->pick($solves, $habits, $distributions);

            if (array_key_exists($playerId, $sql) === false) {
                self::assertNull($personality, 'a player with fewer than 5 solves has no personality');

                continue;
            }

            self::assertSame($sql[$playerId]['pick'], $personality?->value, 'player ' . $playerId);

            // Every habit's percentile, exactly
            foreach (PuzzledPersonality::cases() as $habit) {
                self::assertSame(
                    $sql[$playerId]['percentiles'][$habit->value],
                    $calculator->percentile($habit, self::number($habits[$habit->value] ?? null), $distributions[$habit->value]),
                    $habit->value . ' of ' . $playerId,
                );
            }

            $picked[$personality->value] = ($picked[$personality->value] ?? 0) + 1;
        }

        // The community counts come from the same calculation (fixture players of the year included, if any)
        foreach ($picked as $personality => $count) {
            self::assertGreaterThanOrEqual($count, YearRecapSeeding::at($community, 'personalities', $personality));
        }

        self::assertGreaterThanOrEqual(4, count($picked), 'the seed spreads over several personalities');
    }

    /**
     * @return list<string>
     */
    private function seed(): array
    {
        mt_srand(2026);

        $brands = [];

        foreach (['Alpha', 'Beta', 'Gamma', 'Delta'] as $brand) {
            $brands[] = $id = Uuid::uuid7()->toString();
            $this->database->executeStatement('INSERT INTO manufacturer (id, name, approved) VALUES (:id, :name, true)', ['id' => $id, 'name' => 'Recap ' . $brand]);
        }

        $puzzles = [PuzzleFixture::PUZZLE_500_01, PuzzleFixture::PUZZLE_500_02, PuzzleFixture::PUZZLE_1000_01, PuzzleFixture::PUZZLE_1500_02, PuzzleFixture::PUZZLE_2000];

        foreach ($brands as $index => $brandId) {
            $puzzles[] = YearRecapSeeding::puzzle($this->database, [500, 1000, 300, 3000][$index], $brandId);
        }

        $players = [];

        for ($i = 0; $i < 30; $i++) {
            $players[] = YearRecapSeeding::player($this->database, 'recapparity' . $i);
        }

        foreach ($players as $index => $playerId) {
            // Players 0 and 1: 4 and 5 solves; 2: no exact day at all; 3: identical to 4 (ties); the rest random
            $solves = match ($index) {
                0 => 4,
                1 => 5,
                default => mt_rand(5, 16),
            };

            for ($n = 0; $n < $solves; $n++) {
                $style = $index === 4 ? 3 : $index;
                $day = sprintf('2023-%02d-%02d 12:00:00', $index === 2 ? mt_rand(1, 12) : mt_rand(1, 12), $index === 2 ? 1 : mt_rand(1, 28));

                YearRecapSeeding::result(
                    $this->database,
                    $playerId,
                    $style === 3 ? PuzzleFixture::PUZZLE_500_01 : $puzzles[mt_rand(0, count($puzzles) - 1)],
                    $style === 3 ? '2023-03-0' . ($n % 9 + 1) . ' 12:00:00' : $day,
                    seconds: $style !== 3 && mt_rand(0, 5) === 0 ? null : 3000,
                    team: $style !== 3 && mt_rand(0, 6) === 0 ? [$players[($index + 7) % 30]] : null,
                    firstAttempt: $style === 3 || mt_rand(0, 2) > 0,
                    unboxed: $style !== 3 && mt_rand(0, 9) === 0,
                    competitionId: $style !== 3 && mt_rand(0, 7) === 0 ? CompetitionFixture::COMPETITION_WJPC_2024 : null,
                    precision: $index === 2 ? 'month' : null,
                );
            }
        }

        // A member who only ever puzzled in someone else's team
        $teamOnly = YearRecapSeeding::player($this->database, 'recapparityteam');

        for ($n = 0; $n < 6; $n++) {
            YearRecapSeeding::result($this->database, $players[5], PuzzleFixture::PUZZLE_1000_01, sprintf('2023-08-%02d 12:00:00', $n + 1), team: [$teamOnly]);
        }

        $players[] = $teamOnly;

        return $players;
    }

    /**
     * Postgres' ranking (lab q6 + team membership + the fixed tie order), straight in SQL.
     *
     * @return array<string, array{pick: string, percentiles: array<string, float>}>
     */
    private function sqlRanking(): array
    {
        $personResults = YearRecapPersonResults::sqlOfEveryone();
        $habits = YearRecapPersonResults::sqlHabits(5);
        $percentiles = [];
        $choices = [];

        foreach (PuzzledPersonality::cases() as $order => $personality) {
            $column = $personality->value;
            $rank = "percent_rank() OVER (ORDER BY h.{$column})";
            $percentiles[] = $personality->zeroRanksNobody()
                ? "CASE WHEN h.{$column} > 0 THEN {$rank} ELSE 0 END AS p_{$column}"
                : "{$rank} AS p_{$column}";
            $choices[] = "('{$column}', pr.p_{$column}, {$order})";
        }

        $percentileList = implode(",\n    ", $percentiles);
        $choiceList = implode(', ', $choices);
        $columns = implode(', ', array_map(static fn (PuzzledPersonality $personality): string => 'pr.p_' . $personality->value, PuzzledPersonality::cases()));

        /** @var list<array<string, mixed>> $rows */
        $rows = $this->database->executeQuery(
            "WITH person_results AS ({$personResults}),
            h AS ({$habits}),
            pr AS (SELECT h.person_id, {$percentileList} FROM h)
            SELECT pr.person_id, {$columns},
                (SELECT v.k FROM (VALUES {$choiceList}) AS v(k, s, o) ORDER BY v.s DESC, v.o LIMIT 1) AS pick
            FROM pr",
            [
                'yearStart' => '2023-01-01 00:00:00',
                'yearEnd' => '2024-01-01 00:00:00',
                'now' => '2026-10-14 12:00:00',
            ],
        )->fetchAllAssociative();

        $ranking = [];

        foreach ($rows as $row) {
            $personalityPercentiles = [];

            foreach (PuzzledPersonality::cases() as $personality) {
                $personalityPercentiles[$personality->value] = self::number($row['p_' . $personality->value]);
            }

            assert(is_string($row['person_id']) && is_string($row['pick']));
            $ranking[$row['person_id']] = ['pick' => $row['pick'], 'percentiles' => $personalityPercentiles];
        }

        return $ranking;
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private static function jsonRoundTrip(array $data): array
    {
        /** @var array<string, mixed> $decoded */
        $decoded = json_decode(json_encode($data, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);

        return $decoded;
    }

    private static function number(mixed $value): float
    {
        assert(is_numeric($value));

        return (float) $value;
    }
}
