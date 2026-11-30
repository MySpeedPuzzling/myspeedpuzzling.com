<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\PuzzleIntelligence;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Entity\Puzzle;
use SpeedPuzzling\Web\Entity\PuzzleSolvingTime;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\PlayerPaceHistoryWriter;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\PuzzleDifficultyCalculator;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\PuzzleIntelligenceRecalculator;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionRoundFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleIntelligenceFixture;
use SpeedPuzzling\Web\Tests\UnfinishedResultSeeding;
use SpeedPuzzling\Web\Value\MetricConfidence;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Unfinished results in the puzzle difficulty (docs/features/puzzle-intelligence/README.md "Unfinished results"): a
 * player without a timed first attempt on the puzzle who did not finish it within a round's time limit is a censored
 * first try - "the index is at least limit ÷ their pace". Kaplan–Meier median and quartiles with them; without them
 * the very same plain median as always.
 */
final class PuzzleDifficultyCensoredTest extends KernelTestCase
{
    use UnfinishedResultSeeding;

    private PuzzleDifficultyCalculator $calculator;

    protected function setUp(): void
    {
        self::bootKernel();

        /** @var PuzzleDifficultyCalculator $calculator */
        $calculator = self::getContainer()->get(PuzzleDifficultyCalculator::class);
        $this->calculator = $calculator;
    }

    public function testWithoutCensoredBoundsTheResultIsThePlainMedianAsAlways(): void
    {
        $odd = $this->calculator->calculateFromIndices([1.4, 1.0, 1.2, 1.1, 1.3]);
        self::assertSame(1.2, $odd['difficulty_score']);
        self::assertSame(1.1, $odd['indices_p25']);
        self::assertSame(1.3, $odd['indices_p75']);
        self::assertSame(0, $odd['censored_count']);
        self::assertFalse($odd['is_lower_bound']);

        // An even count: the middle of the two middle indices, interpolated quartiles
        $even = $this->calculator->calculateFromIndices([0.8, 1.0, 1.2, 1.4, 1.6, 2.0]);
        self::assertSame(1.3, $even['difficulty_score']);
        self::assertSame(1.05, $even['indices_p25']);
        self::assertSame(1.55, $even['indices_p75']);

        self::assertSame($even, $this->calculator->calculateFromIndices([0.8, 1.0, 1.2, 1.4, 1.6, 2.0], []));
    }

    public function testACensoredBoundAboveTheMedianRaisesIt(): void
    {
        $timedOnly = $this->calculator->calculateFromIndices([1.0, 1.1, 1.2, 1.3, 1.4]);
        $withCensored = $this->calculator->calculateFromIndices([1.0, 1.1, 1.2, 1.3, 1.4], [3.0, 3.0]);

        self::assertSame(1.2, $timedOnly['difficulty_score']);
        // 7 solvers, two of them at least 3.0: the 4th of 7 is the median
        self::assertSame(1.3, $withCensored['difficulty_score']);
        self::assertFalse($withCensored['is_lower_bound']);
        self::assertSame(2, $withCensored['censored_count']);
        // The prediction model's inputs stay the timed indices'
        self::assertSame(5, $withCensored['sample_size']);
        self::assertSame($timedOnly['sum_log_indices'], $withCensored['sum_log_indices']);
    }

    public function testACensoredBoundBelowEveryIndexChangesNothing(): void
    {
        // Somebody fast stopped early (a very short round): it leaves the solvers at risk before the first index, cannot
        // move the curve - and changes nothing at all, not even the way the quartiles are computed
        $timedOnly = $this->calculator->calculateFromIndices([0.8, 1.0, 1.2, 1.4, 1.6, 2.0]);
        $result = $this->calculator->calculateFromIndices([0.8, 1.0, 1.2, 1.4, 1.6, 2.0], [0.5, 0.7]);

        self::assertSame(2, $result['censored_count']);
        self::assertSame(array_merge($timedOnly, ['censored_count' => 2]), $result);
        // The interpolated quartiles, not Kaplan-Meier steps
        self::assertSame(1.05, $result['indices_p25']);
        self::assertSame(1.55, $result['indices_p75']);
    }

    public function testKaplanMeierMedianMatchesTheEvenCountConvention(): void
    {
        // 8 solvers, the last two at least 10: exactly half are left after 4.0 - the middle of 4.0 and 5.0, as the
        // plain median of the eight values taken as values would be
        $result = $this->calculator->calculateFromIndices([1.0, 2.0, 3.0, 4.0, 5.0, 6.0], [4.9, 4.9]);

        // 4.9 leaves the risk set after 4.0 and before 5.0: after 4.0 four of eight are left, so the median is between
        self::assertSame(4.5, $result['difficulty_score']);
    }

    public function testCensoredBoundsOnlyRefineAScoreTimedIndicesEarn(): void
    {
        // Never a score from "at least …" values alone
        $onlyCensored = $this->calculator->calculateFromIndices([], [2.0, 2.1, 2.2, 2.25, 2.3]);
        self::assertNull($onlyCensored['difficulty_score']);
        self::assertNull($onlyCensored['difficulty_tier']);
        self::assertSame(MetricConfidence::Insufficient, $onlyCensored['confidence']);
        self::assertSame(0, $onlyCensored['sample_size']);
        self::assertSame(5, $onlyCensored['censored_count']);

        // Nor from fewer than 5 timed indices: the minimum and the confidence are the timed indices'
        $threeAndTwo = $this->calculator->calculateFromIndices([1.0, 1.2, 1.4], [2.0, 2.2]);
        self::assertNull($threeAndTwo['difficulty_score']);
        self::assertSame(MetricConfidence::Insufficient, $threeAndTwo['confidence']);
        self::assertSame(3, $threeAndTwo['sample_size']);
        self::assertSame(2, $threeAndTwo['censored_count']);

        // 5 timed indices earn the score; the bounds refine it, the confidence stays the timed one
        $fiveAndTwo = $this->calculator->calculateFromIndices([1.0, 1.1, 1.2, 1.3, 1.4], [2.0, 2.2]);
        self::assertSame(1.3, $fiveAndTwo['difficulty_score']);
        self::assertSame(MetricConfidence::Low, $fiveAndTwo['confidence']);
        self::assertSame($this->calculator->calculateFromIndices([1.0, 1.1, 1.2, 1.3, 1.4])['confidence'], $fiveAndTwo['confidence']);
    }

    public function testWhenMostSolversStoppedAboveEveryIndexTheScoreIsALowerBound(): void
    {
        // After the last index 6 of 11 are left: the curve never reaches a half - the median of the indices and the
        // bounds taken as values (the 6th of 11) stands in, flagged
        $result = $this->calculator->calculateFromIndices([1.0, 1.05, 1.1, 1.15, 1.2], [2.0, 2.1, 2.2, 2.3, 2.4, 2.5]);

        self::assertTrue($result['is_lower_bound']);
        self::assertSame(2.0, $result['difficulty_score']);
        self::assertNotNull($result['indices_p25']);
        self::assertNotNull($result['indices_p75']);
        self::assertLessThanOrEqual($result['indices_p75'], $result['indices_p25']);
    }

    public function testACensoredBoundIsCappedAtTheOutlierCeilingNeverDropped(): void
    {
        // 10 hours on a puzzle the player solves in 10 minutes: "above the ceiling", capped
        self::assertSame(5.0, PuzzleDifficultyCalculator::censoredBound(36000, 600));
        self::assertSame(1.5, PuzzleDifficultyCalculator::censoredBound(5400, 3600));
        self::assertNull(PuzzleDifficultyCalculator::censoredBound(5400, 0));
        self::assertNull(PuzzleDifficultyCalculator::censoredBound(0, 3600));
    }

    public function testHeavyCensoringCannotExplodeTheDifficulty(): void
    {
        $censored = array_fill(0, 20, ['limit_seconds' => 86400, 'baseline_seconds' => 60]);
        $timed = array_fill(0, 5, ['seconds_to_solve' => 1800, 'baseline_seconds' => 1800]);
        $result = $this->calculator->calculateFromSolves($timed, $censored);

        self::assertNotNull($result['difficulty_score']);
        self::assertLessThanOrEqual(5.0, $result['difficulty_score']);
        self::assertLessThanOrEqual(5.0, (float) $result['indices_p75']);
        self::assertTrue($result['is_lower_bound']);
        self::assertSame(20, $result['censored_count']);
        self::assertSame(5, $result['sample_size']);
    }

    public function testEveryFixturePuzzleKeepsItsDifficultyWithoutUnfinishedResults(): void
    {
        $this->writePaceHistory();
        $puzzleIds = $this->puzzlesWithSolves();
        self::assertNotEmpty($puzzleIds);

        $perPuzzle = [];

        foreach ($puzzleIds as $puzzleId) {
            $result = $this->calculator->calculateForPuzzle($puzzleId);
            self::assertSame(0, $result['censored_count'], $puzzleId);
            self::assertFalse($result['is_lower_bound'], $puzzleId);
            $perPuzzle[$puzzleId] = $result;
        }

        // The batch's preloaded path gives the very same
        $this->calculator->preloadAllData();

        foreach ($puzzleIds as $puzzleId) {
            self::assertEquals($perPuzzle[$puzzleId], $this->calculator->calculateForPuzzle($puzzleId), $puzzleId);
        }

        $this->calculator->clearPreloadedData();
    }

    public function testAnUnfinishedResultOfAPlayerWithoutATimedSolveIsACensoredFirstTry(): void
    {
        $this->writePaceHistory();
        $before = $this->calculator->calculateForPuzzle(PuzzleFixture::PUZZLE_500_01);
        self::assertNotNull($before['difficulty_score']);

        // Two newcomers who solve 500 pieces in 40 minutes stopped at 300/500 when the 60-minute round ended
        foreach ($this->playersWith500PiecePace(2400, 2) as $playerId) {
            $this->seedUnfinishedResult($playerId, PuzzleFixture::PUZZLE_500_01, piecesPlaced: 300, round: $this->roundWithALimit());
        }

        $after = $this->calculator->calculateForPuzzle(PuzzleFixture::PUZZLE_500_01);

        self::assertSame(2, $after['censored_count']);
        self::assertSame($before['sample_size'], $after['sample_size']);
        self::assertSame($before['sum_log_indices'], $after['sum_log_indices']);
        self::assertNotNull($after['difficulty_score']);
        // 60 ÷ 40 minutes = 1.5 at least: above every fixture index, so the median moves up
        self::assertGreaterThanOrEqual($before['difficulty_score'], $after['difficulty_score']);

        // The batch (preloaded) and the incremental handler (one puzzle) compute the same
        $this->calculator->preloadAllData();
        self::assertEquals($after, $this->calculator->calculateForPuzzle(PuzzleFixture::PUZZLE_500_01));
        $this->calculator->clearPreloadedData();
    }

    public function testAPlayerWithATimedSolveOfThePuzzleContributesNoCensoredIndex(): void
    {
        $this->writePaceHistory();
        $before = $this->calculator->calculateForPuzzle(PuzzleFixture::PUZZLE_500_01);

        // PLAYER_REGULAR has a timed first attempt of PUZZLE_500_01 - that index is theirs already
        $this->seedUnfinishedResult(PlayerFixture::PLAYER_REGULAR, PuzzleFixture::PUZZLE_500_01, piecesPlaced: 300, round: $this->roundWithALimit());

        self::assertEquals($before, $this->calculator->calculateForPuzzle(PuzzleFixture::PUZZLE_500_01));
    }

    public function testUnfinishedResultsThatAreNoCensoredFirstTryAreLeftOut(): void
    {
        $this->writePaceHistory();
        $before = $this->calculator->calculateForPuzzle(PuzzleFixture::PUZZLE_500_01);
        [$noLimit, $roundLess, $otherLimit, $unboxed, $pair] = $this->playersWith500PiecePace(2400, 5);
        $round = $this->roundWithALimit();

        // No time limit known (an old result whose round lost its limit)
        $this->seedUnfinishedResult($noLimit, PuzzleFixture::PUZZLE_500_01, piecesPlaced: 300);
        // A limit without a round, and a limit its round does not have (typed, kept on that one result): unverified
        $this->seedUnfinishedResult($roundLess, PuzzleFixture::PUZZLE_500_01, piecesPlaced: 300, timeLimitSeconds: 5400);
        $this->seedUnfinishedResult($otherLimit, PuzzleFixture::PUZZLE_500_01, piecesPlaced: 300, round: $round, timeLimitSeconds: 5400);
        // Unboxed, a pair's
        $this->seedUnfinishedResult($unboxed, PuzzleFixture::PUZZLE_500_01, piecesPlaced: 300, unboxed: true, round: $round);
        $this->seedUnfinishedResult($pair, PuzzleFixture::PUZZLE_500_01, piecesPlaced: 300, puzzlers: [$pair, 'A guest'], round: $round);

        self::assertEquals($before, $this->calculator->calculateForPuzzle(PuzzleFixture::PUZZLE_500_01));
    }

    public function testTheBatchWritesTheCensoredCountAndTheLowerBoundFlag(): void
    {
        foreach ($this->playersWith500PiecePace(2400, 2) as $playerId) {
            $this->seedUnfinishedResult($playerId, PuzzleFixture::PUZZLE_500_01, piecesPlaced: 300, round: $this->roundWithALimit());
        }

        /** @var PuzzleIntelligenceRecalculator $recalculator */
        $recalculator = self::getContainer()->get(PuzzleIntelligenceRecalculator::class);
        $recalculator->recalculate();

        /** @var Connection $database */
        $database = self::getContainer()->get(Connection::class);
        /** @var array{censored_count: int, is_lower_bound: bool, sample_size: int} $row */
        $row = $database->fetchAssociative('SELECT censored_count, is_lower_bound, sample_size FROM puzzle_difficulty WHERE puzzle_id = :id', ['id' => PuzzleFixture::PUZZLE_500_01]);

        self::assertSame(2, $row['censored_count']);
        self::assertFalse($row['is_lower_bound']);

        /** @var list<int> $others */
        $others = $database->fetchFirstColumn('SELECT censored_count FROM puzzle_difficulty WHERE puzzle_id <> :id', ['id' => PuzzleFixture::PUZZLE_500_01]);
        self::assertSame([], array_values(array_filter($others, static fn (int $count): bool => $count !== 0)));
    }

    /**
     * The WJPC 2024 qualification: 60 minutes - an unfinished result linked to it is backed by its limit
     */
    private function roundWithALimit(): CompetitionRound
    {
        $round = self::getContainer()->get(EntityManagerInterface::class)->find(CompetitionRound::class, CompetitionRoundFixture::ROUND_WJPC_QUALIFICATION);
        self::assertNotNull($round);
        self::assertSame(60, $round->minutesLimit);

        return $round;
    }

    /**
     * New players with five 500-piece first attempts 100 days ago (all at $paceSeconds), none of PUZZLE_500_01
     *
     * @return list<string>
     */
    private function playersWith500PiecePace(int $paceSeconds, int $count): array
    {
        $players = [];

        for ($i = 0; $i < $count; $i++) {
            $playerId = $this->newPlayer();

            foreach ([PuzzleFixture::PUZZLE_500_02, PuzzleFixture::PUZZLE_500_03, PuzzleFixture::PUZZLE_500_04, PuzzleIntelligenceFixture::INTEL_PUZZLE_A, PuzzleIntelligenceFixture::INTEL_PUZZLE_B] as $index => $puzzleId) {
                $this->persistSoloTime($playerId, $puzzleId, $paceSeconds, $this->now()->modify('-' . (100 - $index) . ' days'));
            }

            $players[] = $playerId;
        }

        $this->writePaceHistory();

        return $players;
    }

    private function newPlayer(): string
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $player = new Player(Uuid::uuid7(), 'cen' . bin2hex(random_bytes(3)), null, null, $this->now());
        $entityManager->persist($player);
        $entityManager->flush();

        return $player->id->toString();
    }

    private function persistSoloTime(string $playerId, string $puzzleId, int $seconds, DateTimeImmutable $solvedAt): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $player = $entityManager->find(Player::class, $playerId);
        self::assertNotNull($player);
        $puzzle = $entityManager->find(Puzzle::class, $puzzleId);
        self::assertNotNull($puzzle);

        $entityManager->persist(new PuzzleSolvingTime(
            id: Uuid::uuid7(),
            secondsToSolve: $seconds,
            player: $player,
            puzzle: $puzzle,
            trackedAt: $solvedAt,
            verified: true,
            team: null,
            finishedAt: $solvedAt,
            comment: null,
            finishedPuzzlePhoto: null,
            firstAttempt: true,
            unboxed: false,
        ));
        $entityManager->flush();
    }

    /**
     * @return list<string>
     */
    private function puzzlesWithSolves(): array
    {
        /** @var Connection $database */
        $database = self::getContainer()->get(Connection::class);

        /** @var list<string> */
        return $database->fetchFirstColumn('SELECT DISTINCT puzzle_id FROM puzzle_solving_time WHERE seconds_to_solve IS NOT NULL ORDER BY puzzle_id');
    }

    private function writePaceHistory(): void
    {
        /** @var PlayerPaceHistoryWriter $writer */
        $writer = self::getContainer()->get(PlayerPaceHistoryWriter::class);
        $writer->sync();
    }

    private function now(): DateTimeImmutable
    {
        /** @var ClockInterface $clock */
        $clock = self::getContainer()->get(ClockInterface::class);

        return $clock->now();
    }
}
