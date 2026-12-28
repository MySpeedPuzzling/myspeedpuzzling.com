<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Query;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Query\GetPlayerBaselineProgress;
use SpeedPuzzling\Web\Query\GetSkillTierProgress;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\PlayerSkillCalculator;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class GetSkillTierProgressTest extends KernelTestCase
{
    /**
     * The profile's "6 of 10 puzzles" is the number of the card on Statistics, which counts every piece count at once
     */
    public function testItCountsWhatStatisticsCounts(): void
    {
        $this->makeFirstTriesFor(3);
        $progress = self::getContainer()->get(GetPlayerBaselineProgress::class);
        $query = self::getContainer()->get(GetSkillTierProgress::class);
        $counts = [];

        /** @var list<string> $players */
        $players = $this->database()->fetchFirstColumn('SELECT id FROM player');

        foreach ($players as $playerId) {
            $expected = $progress->solveProgress($playerId, PlayerSkillCalculator::MIN_SOLVERS_PER_PUZZLE)[500]['qualifying_puzzles'] ?? 0;
            $counts[$playerId] = $query->countingPuzzles($playerId);
            self::assertSame(min(PlayerSkillCalculator::MINIMUM_QUALIFYING_PUZZLES, $expected), $counts[$playerId], $playerId);
        }

        self::assertGreaterThan(0, $counts[PlayerFixture::PLAYER_REGULAR], 'No puzzle counts - the comparison says nothing');
        self::assertContains(0, $counts);
    }

    public function testTheShareAWeekAgoIsTheLastStoredOneNotMuchBefore(): void
    {
        $player = PlayerFixture::PLAYER_REGULAR;

        self::assertSame('', $this->aWeekAgo($player));

        $this->snapshot($player, '2026-05-01', 40.0);
        self::assertSame('', $this->aWeekAgo($player), 'Long ago is not a week ago');

        $this->snapshot($player, '2026-06-20', 93.0);
        self::assertSame('', $this->aWeekAgo($player), 'Yesterday is not a week ago');

        $this->snapshot($player, '2026-06-13', 91.5);
        $this->snapshot($player, '2026-06-14', null);
        self::assertSame('2026-06-13: 91.5', $this->aWeekAgo($player));
    }

    private function aWeekAgo(string $playerId): string
    {
        $before = self::getContainer()->get(GetSkillTierProgress::class)->shareAWeekAgo($playerId, new DateTimeImmutable('2026-06-21 12:00', new DateTimeZone('UTC')));

        return $before === null ? '' : $before->day->format('Y-m-d') . ': ' . $before->percentile;
    }

    /**
     * Fixtures have a handful of people per puzzle: as many first tries as a puzzle needs, for some of them
     */
    private function makeFirstTriesFor(int $puzzles): void
    {
        $database = $this->database();
        /** @var list<string> $puzzleIds */
        $puzzleIds = $database->fetchFirstColumn(
            "SELECT DISTINCT solved.puzzle_id FROM puzzle_solving_time solved
             INNER JOIN puzzle ON puzzle.id = solved.puzzle_id AND puzzle.pieces_count = 500
             WHERE solved.player_id = :player AND solved.puzzling_type = 'solo' AND solved.suspicious = false AND solved.seconds_to_solve IS NOT NULL
             ORDER BY solved.puzzle_id LIMIT :puzzles",
            ['player' => PlayerFixture::PLAYER_REGULAR, 'puzzles' => $puzzles],
        );
        self::assertNotEmpty($puzzleIds);

        foreach ($puzzleIds as $puzzleId) {
            $database->executeStatement(
                "INSERT INTO puzzle_difficulty (puzzle_id, difficulty_score, confidence, sample_size, computed_at)
                 VALUES (:puzzle, 1.0, 'high', 20, " . TestClock::SQL_NOW . ")
                 ON CONFLICT (puzzle_id) DO UPDATE SET difficulty_score = 1.0, confidence = 'high'",
                ['puzzle' => $puzzleId],
            );
            $database->executeStatement(
                "INSERT INTO puzzle_solving_time (id, player_id, puzzle_id, seconds_to_solve, tracked_at, verified, finished_at, first_attempt, unboxed, puzzlers_count, puzzling_type, suspicious)
                 SELECT gen_random_uuid(), :other, :puzzle, 3600 + n, " . TestClock::SQL_NOW . ", true, " . TestClock::SQL_NOW . ", true, false, 1, 'solo', false
                 FROM generate_series(1, 20) n",
                ['other' => PlayerFixture::PLAYER_ADMIN, 'puzzle' => $puzzleId],
            );
        }
    }

    private function snapshot(string $playerId, string $day, null|float $percentile): void
    {
        $this->database()->executeStatement(
            'INSERT INTO player_rating_snapshot (id, player_id, pieces_count, snapshot_date, skill_percentile, computed_at) VALUES (gen_random_uuid(), :player, 500, :day, :percentile, ' . TestClock::SQL_NOW . ')',
            ['player' => $playerId, 'day' => $day, 'percentile' => $percentile],
        );
    }

    private function database(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
