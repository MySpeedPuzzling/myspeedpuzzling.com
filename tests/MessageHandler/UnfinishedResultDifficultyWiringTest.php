<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Entity\Puzzle;
use SpeedPuzzling\Web\Entity\PuzzleSolvingTime;
use SpeedPuzzling\Web\Message\AddUnfinishedPuzzleSolvingTime;
use SpeedPuzzling\Web\Message\DeletePuzzleSolvingTime;
use SpeedPuzzling\Web\Message\EditUnfinishedPuzzleSolvingTime;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\PlayerPaceHistoryWriter;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleIntelligenceFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * An unfinished result reaches the puzzle difficulty through its real write path (docs/features/puzzle-intelligence/
 * README.md "Unfinished results"): adding, editing and deleting it through its handlers records the domain event the
 * incremental handler (RecalculateIncrementalPuzzleIntelligenceOnSolvingTimeChange) recomputes the puzzle's difficulty
 * on - the censored first try appears, goes and comes back, never only in seeded rows.
 */
final class UnfinishedResultDifficultyWiringTest extends KernelTestCase
{
    private MessageBusInterface $messageBus;
    private Connection $database;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->messageBus = self::getContainer()->get(MessageBusInterface::class);
        $this->database = self::getContainer()->get(Connection::class);

        // The incremental difficulty needs a built pace history (PaceHistoryReadiness) - the batch's
        /** @var PlayerPaceHistoryWriter $writer */
        $writer = self::getContainer()->get(PlayerPaceHistoryWriter::class);
        $writer->sync();
    }

    public function testAddingEditingAndDeletingAnUnfinishedResultRecomputesThePuzzleDifficulty(): void
    {
        $userId = $this->playerWithout500PiecePuzzle02Solve();
        self::assertSame(0, $this->censoredCountOfPuzzle02());

        // The WJPC 2024 qualification round (60 min) has PUZZLE_500_02
        $timeId = Uuid::uuid7();
        $this->messageBus->dispatch(new AddUnfinishedPuzzleSolvingTime(
            timeId: $timeId,
            userId: $userId,
            puzzleId: PuzzleFixture::PUZZLE_500_02,
            competitionId: CompetitionFixture::COMPETITION_WJPC_2024,
            piecesPlaced: 450,
            totalTime: null,
            comment: null,
            finishedPuzzlesPhoto: null,
            groupPlayers: [],
            finishedAt: $this->yesterday(),
            firstAttempt: true,
            unboxed: false,
        ));

        self::assertSame(1, $this->censoredCountOfPuzzle02(), 'added: a censored first try');

        // Unboxed: no longer a censored first try (like a timed unboxed solve is no index)
        $this->edit($userId, $timeId->toString(), unboxed: true);
        self::assertSame(0, $this->censoredCountOfPuzzle02(), 'edited to unboxed: gone');

        $this->edit($userId, $timeId->toString(), unboxed: false);
        self::assertSame(1, $this->censoredCountOfPuzzle02(), 'edited back: there again');

        $this->messageBus->dispatch(new DeletePuzzleSolvingTime($userId, $timeId->toString()));
        self::assertSame(0, $this->censoredCountOfPuzzle02(), 'deleted: gone');
    }

    private function edit(string $userId, string $timeId, bool $unboxed): void
    {
        $this->messageBus->dispatch(new EditUnfinishedPuzzleSolvingTime(
            currentUserId: $userId,
            puzzleSolvingTimeId: $timeId,
            competitionId: CompetitionFixture::COMPETITION_WJPC_2024,
            piecesPlaced: 450,
            totalTime: null,
            comment: null,
            groupPlayers: [],
            finishedAt: $this->yesterday(),
            finishedPuzzlesPhoto: null,
            firstAttempt: true,
            unboxed: $unboxed,
        ));
    }

    private function censoredCountOfPuzzle02(): int
    {
        $count = $this->database->fetchOne('SELECT censored_count FROM puzzle_difficulty WHERE puzzle_id = :id', ['id' => PuzzleFixture::PUZZLE_500_02]);

        self::assertTrue($count === false || is_int($count));

        return $count === false ? 0 : $count;
    }

    /**
     * A new player (with a user id - the handlers act for a user) with five 500-piece first attempts 100 days ago and no
     * solve of PUZZLE_500_02 - whose unfinished result there is a censored first try
     */
    private function playerWithout500PiecePuzzle02Solve(): string
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $userId = 'test|censored' . bin2hex(random_bytes(3));
        $player = new Player(Uuid::uuid7(), 'cw' . bin2hex(random_bytes(3)), $userId, null, TestClock::now());
        $entityManager->persist($player);

        foreach ([PuzzleFixture::PUZZLE_500_01, PuzzleFixture::PUZZLE_500_03, PuzzleFixture::PUZZLE_500_04, PuzzleIntelligenceFixture::INTEL_PUZZLE_A, PuzzleIntelligenceFixture::INTEL_PUZZLE_B] as $index => $puzzleId) {
            $puzzle = $entityManager->find(Puzzle::class, $puzzleId);
            self::assertNotNull($puzzle);
            $solvedAt = TestClock::now()->modify('-' . (100 - $index) . ' days');

            $entityManager->persist(new PuzzleSolvingTime(
                id: Uuid::uuid7(),
                secondsToSolve: 2400,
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
        }

        $entityManager->flush();

        /** @var PlayerPaceHistoryWriter $writer */
        $writer = self::getContainer()->get(PlayerPaceHistoryWriter::class);
        $writer->sync([$player->id->toString()]);

        return $userId;
    }

    private function yesterday(): DateTimeImmutable
    {
        return TestClock::now()->modify('-1 day');
    }
}
