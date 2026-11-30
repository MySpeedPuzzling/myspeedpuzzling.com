<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Entity;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use LogicException;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Entity\Puzzle;
use SpeedPuzzling\Web\Entity\PuzzleSolvingTime;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Value\RemovedResultSnapshot;
use SpeedPuzzling\Web\Value\UnfinishedResult;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The entity invariant of an unfinished result (docs/features/competitions-management/unfinished-results-plan.md):
 * pieces placed and a time to solve never go together, and only an unfinished result has a later total or a time
 * spent. Nothing here is flushed - the fixture player and puzzle are only read.
 */
final class PuzzleSolvingTimeUnfinishedTest extends KernelTestCase
{
    private Player $player;
    private Puzzle $puzzle;

    protected function setUp(): void
    {
        self::bootKernel();
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);

        $player = $entityManager->find(Player::class, PlayerFixture::PLAYER_REGULAR);
        $puzzle = $entityManager->find(Puzzle::class, PuzzleFixture::PUZZLE_500_01);
        self::assertNotNull($player);
        self::assertNotNull($puzzle);

        $this->player = $player;
        $this->puzzle = $puzzle;
    }

    public function testAnUnfinishedResultKeepsItsPiecesLaterTotalAndTimeSpent(): void
    {
        $time = $this->time(secondsToSolve: null, piecesPlaced: 479, finishedLaterSeconds: 6492, secondsSpent: 6492);

        self::assertNull($time->secondsToSolve);
        self::assertSame(479, $time->piecesPlaced);
        self::assertSame(6492, $time->finishedLaterSeconds);
        self::assertSame(6492, $time->secondsSpent);
    }

    public function testAnUnfinishedResultWithoutLaterTotalOrTimeSpentIsFine(): void
    {
        $time = $this->time(secondsToSolve: null, piecesPlaced: 479);

        self::assertSame(479, $time->piecesPlaced);
        self::assertNull($time->secondsSpent);
    }

    public function testAFinishedAndARelaxResultAreUntouched(): void
    {
        self::assertSame(3600, $this->time(secondsToSolve: 3600)->secondsToSolve);
        self::assertNull($this->time(secondsToSolve: null)->secondsToSolve);
    }

    public function testPiecesPlacedWithATimeToSolveIsRefused(): void
    {
        $this->expectException(LogicException::class);
        $this->time(secondsToSolve: 3600, piecesPlaced: 479);
    }

    public function testALaterTotalWithoutPiecesPlacedIsRefused(): void
    {
        $this->expectException(LogicException::class);
        $this->time(secondsToSolve: null, finishedLaterSeconds: 6492);
    }

    public function testATimeSpentWithoutPiecesPlacedIsRefused(): void
    {
        $this->expectException(LogicException::class);
        $this->time(secondsToSolve: null, secondsSpent: 5400);
    }

    public function testATimeSpentNextToATimeToSolveIsRefused(): void
    {
        $this->expectException(LogicException::class);
        $this->time(secondsToSolve: 3600, secondsSpent: 3600);
    }

    public function testModifyRefusesATimeToSolveOnAnUnfinishedResultAndChangesNothing(): void
    {
        $time = $this->time(secondsToSolve: null, piecesPlaced: 479, secondsSpent: 5400);
        $time->popEvents();

        try {
            $this->modify($time, seconds: 3600, comment: 'changed');
            self::fail('An unfinished result must not get a time to solve.');
        } catch (LogicException) {
        }

        self::assertNull($time->secondsToSolve);
        self::assertNull($time->comment);
        self::assertSame(479, $time->piecesPlaced);
        self::assertSame([], $time->popEvents());
    }

    public function testModifyWithoutATimeKeepsAnUnfinishedResult(): void
    {
        $time = $this->time(secondsToSolve: null, piecesPlaced: 479, secondsSpent: 5400);

        $this->modify($time, seconds: null, comment: 'ran out of time');

        self::assertSame('ran out of time', $time->comment);
        self::assertSame(479, $time->piecesPlaced);
        self::assertSame(5400, $time->secondsSpent);
    }

    public function testModifyOfAFinishedResultIsUntouched(): void
    {
        $time = $this->time(secondsToSolve: 3600);

        $this->modify($time, seconds: 3000, comment: null);

        self::assertSame(3000, $time->secondsToSolve);
    }

    public function testTheRemovedResultSnapshotCarriesTheTimeSpent(): void
    {
        $time = $this->time(secondsToSolve: null, piecesPlaced: 479, finishedLaterSeconds: 6492, secondsSpent: 6492);

        $snapshot = RemovedResultSnapshot::fromArray(RemovedResultSnapshot::of($time)->toArray());
        self::assertSame(6492, $snapshot->secondsSpent);

        $restored = PuzzleSolvingTime::restore($snapshot, $this->player, $this->puzzle, null, null);
        self::assertSame(479, $restored->piecesPlaced);
        self::assertSame(6492, $restored->finishedLaterSeconds);
        self::assertSame(6492, $restored->secondsSpent);
        self::assertNull($restored->secondsToSolve);
    }

    public function testASnapshotOlderThanTheTimeSpentReadsItAsNull(): void
    {
        $stored = RemovedResultSnapshot::of($this->time(secondsToSolve: 3600))->toArray();
        unset($stored['seconds_spent']);

        self::assertNull(RemovedResultSnapshot::fromArray($stored)->secondsSpent);
    }

    public function testAnUnfinishedResultKeepsItsTimeLimit(): void
    {
        $time = $this->time(secondsToSolve: null, piecesPlaced: 479, secondsSpent: 5400, timeLimitSeconds: 5400);

        self::assertSame(5400, $time->timeLimitSeconds);
    }

    public function testATimeLimitWithoutPiecesPlacedIsRefused(): void
    {
        $this->expectException(LogicException::class);
        $this->time(secondsToSolve: 3600, timeLimitSeconds: 5400);
    }

    public function testATimeLimitOfLessThanAMinuteIsRefused(): void
    {
        $this->expectException(LogicException::class);
        $this->time(secondsToSolve: null, piecesPlaced: 479, secondsSpent: 5400, timeLimitSeconds: 59);
    }

    public function testAnUnfinishedResultWithoutATimeLimitStaysValid(): void
    {
        // Recorded before the column, its round has no limit any more - no PPM, nothing refused
        self::assertNull($this->time(secondsToSolve: null, piecesPlaced: 479, secondsSpent: 5400)->timeLimitSeconds);
    }

    public function testUnfinishedWithSetsTheTimeLimit(): void
    {
        $time = $this->time(secondsToSolve: null, piecesPlaced: 479, secondsSpent: 5400, timeLimitSeconds: 5400);

        $time->unfinishedWith(UnfinishedResult::fromInput(450, null, 500, 60));

        self::assertSame(450, $time->piecesPlaced);
        self::assertSame(3600, $time->timeLimitSeconds);
        self::assertSame(3600, $time->secondsSpent);
    }

    public function testEndingAnUnfinishedResultDropsItsTimeLimit(): void
    {
        $time = $this->time(secondsToSolve: null, piecesPlaced: 479, finishedLaterSeconds: 6492, secondsSpent: 6492, timeLimitSeconds: 5400);

        $time->endUnfinishedResult();
        $this->modify($time, seconds: 3000, comment: null);

        self::assertSame(3000, $time->secondsToSolve);
        self::assertNull($time->piecesPlaced);
        self::assertNull($time->timeLimitSeconds);
    }

    public function testFollowingTheRoundsNewLimitChangesTheLimitAndTheTimeSpent(): void
    {
        $time = $this->time(secondsToSolve: null, piecesPlaced: 479, secondsSpent: 5400, timeLimitSeconds: 5400);
        $time->popEvents();

        self::assertTrue($time->followRoundTimeLimit(UnfinishedResult::fromInput(479, null, 500, 75)));

        self::assertSame(4500, $time->timeLimitSeconds);
        self::assertSame(4500, $time->secondsSpent);
        self::assertSame(479, $time->piecesPlaced);
        // Time spent is summed in statistics - they are recalculated
        self::assertCount(1, $time->popEvents());
    }

    public function testFollowingTheRoundsLimitWithALaterTotalKeepsTheTimeSpent(): void
    {
        $time = $this->time(secondsToSolve: null, piecesPlaced: 479, finishedLaterSeconds: 6492, secondsSpent: 6492, timeLimitSeconds: 5400);
        $time->popEvents();

        self::assertTrue($time->followRoundTimeLimit(UnfinishedResult::fromInput(479, 6492, 500, 75)));

        self::assertSame(4500, $time->timeLimitSeconds);
        self::assertSame(6492, $time->secondsSpent);
        self::assertSame(6492, $time->finishedLaterSeconds);
        // Only its PPM changed - nothing summed
        self::assertSame([], $time->popEvents());
    }

    public function testFollowingTheSameLimitChangesNothing(): void
    {
        $time = $this->time(secondsToSolve: null, piecesPlaced: 479, secondsSpent: 5400, timeLimitSeconds: 5400);
        $time->popEvents();

        self::assertFalse($time->followRoundTimeLimit(UnfinishedResult::fromInput(479, null, 500, 90)));
        self::assertSame([], $time->popEvents());
    }

    public function testARoundsLimitNeverChangesThePiecesPlaced(): void
    {
        $time = $this->time(secondsToSolve: null, piecesPlaced: 479, secondsSpent: 5400, timeLimitSeconds: 5400);

        $this->expectException(LogicException::class);
        $time->followRoundTimeLimit(UnfinishedResult::fromInput(400, null, 500, 75));
    }

    public function testAFinishedResultFollowsNoLimit(): void
    {
        $time = $this->time(secondsToSolve: 3600);

        $this->expectException(LogicException::class);
        $time->followRoundTimeLimit(UnfinishedResult::fromInput(479, null, 500, 75));
    }

    public function testTheRemovedResultSnapshotCarriesTheTimeLimit(): void
    {
        $time = $this->time(secondsToSolve: null, piecesPlaced: 479, finishedLaterSeconds: 6492, secondsSpent: 6492, timeLimitSeconds: 5400);

        $restored = PuzzleSolvingTime::restore(RemovedResultSnapshot::fromArray(RemovedResultSnapshot::of($time)->toArray()), $this->player, $this->puzzle, null, null);

        self::assertSame(5400, $restored->timeLimitSeconds);
    }

    public function testASnapshotOlderThanTheTimeLimitReadsItAsNull(): void
    {
        $stored = RemovedResultSnapshot::of($this->time(secondsToSolve: 3600))->toArray();

        // A finished result's snapshot does not even get the key - every other snapshot stays as it was
        self::assertArrayNotHasKey('time_limit_seconds', $stored);
        self::assertNull(RemovedResultSnapshot::fromArray($stored)->timeLimitSeconds);
    }

    private function time(
        null|int $secondsToSolve,
        null|int $piecesPlaced = null,
        null|int $finishedLaterSeconds = null,
        null|int $secondsSpent = null,
        null|int $timeLimitSeconds = null,
    ): PuzzleSolvingTime {
        return new PuzzleSolvingTime(
            id: Uuid::uuid7(),
            secondsToSolve: $secondsToSolve,
            player: $this->player,
            puzzle: $this->puzzle,
            trackedAt: new DateTimeImmutable('2026-11-14 18:00:00'),
            verified: false,
            team: null,
            finishedAt: new DateTimeImmutable('2026-11-14 18:00:00'),
            comment: null,
            finishedPuzzlePhoto: null,
            firstAttempt: false,
            unboxed: false,
            piecesPlaced: $piecesPlaced,
            finishedLaterSeconds: $finishedLaterSeconds,
            secondsSpent: $secondsSpent,
            timeLimitSeconds: $timeLimitSeconds,
        );
    }

    private function modify(PuzzleSolvingTime $time, null|int $seconds, null|string $comment): void
    {
        $time->modify(
            seconds: $seconds,
            comment: $comment,
            puzzlersGroup: null,
            finishedAt: $time->finishedAt,
            finishedPuzzlePhoto: null,
            firstAttempt: false,
            unboxed: false,
            competition: null,
            puzzlingTeam: null,
        );
    }
}
