<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Query;

use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\StopwatchNotFound;
use SpeedPuzzling\Web\Query\GetStopwatch;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\StopwatchFixture;
use SpeedPuzzling\Web\Value\StopwatchStatus;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class GetStopwatchTest extends KernelTestCase
{
    private GetStopwatch $query;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->query = self::getContainer()->get(GetStopwatch::class);
    }

    public function testByIdReturnsStopwatchDetail(): void
    {
        $detail = $this->query->byId(StopwatchFixture::STOPWATCH_PAUSED);

        self::assertSame(StopwatchFixture::STOPWATCH_PAUSED, $detail->stopwatchId);
        self::assertSame(StopwatchStatus::Paused, $detail->status);
        self::assertSame(PuzzleFixture::PUZZLE_500_01, $detail->puzzleId);
    }

    public function testByIdCarriesThePuzzleForTheShelf(): void
    {
        $detail = $this->query->byId(StopwatchFixture::STOPWATCH_PAUSED);

        self::assertNotNull($detail->manufacturerName);
        self::assertNotNull($detail->puzzlePiecesCount);
        self::assertNotNull($detail->firstStart);
        self::assertEquals($detail->lastEnd, $detail->lastActivity());

        $running = $this->query->byId(StopwatchFixture::STOPWATCH_RUNNING);
        self::assertNull($running->manufacturerName);
        self::assertNull($running->puzzleImage);
        self::assertEquals($running->lastStart, $running->lastActivity());
    }

    public function testByIdThrowsForNonExistentStopwatch(): void
    {
        $this->expectException(StopwatchNotFound::class);

        $this->query->byId('018d000d-0000-0000-0000-999999999999');
    }

    public function testByIdThrowsForInvalidUuid(): void
    {
        $this->expectException(StopwatchNotFound::class);

        $this->query->byId('not-a-uuid');
    }

    public function testByIdIncludesNameField(): void
    {
        $detail = $this->query->byId(StopwatchFixture::STOPWATCH_PAUSED);

        // Name is null by default in fixture
        self::assertNull($detail->name);
    }

    public function testAllForPlayerReturnsStopwatches(): void
    {
        $stopwatches = $this->query->allForPlayer(PlayerFixture::PLAYER_REGULAR);

        self::assertNotEmpty($stopwatches);
        self::assertCount(2, $stopwatches);
    }

    public function testAllForPlayerOrderedByMostRecent(): void
    {
        $stopwatches = $this->query->allForPlayer(PlayerFixture::PLAYER_REGULAR);

        // Running stopwatch started 10 min ago, paused started 1 hour ago
        // Most recent (running) should come first
        self::assertSame(StopwatchFixture::STOPWATCH_RUNNING, $stopwatches[0]->stopwatchId);
        self::assertSame(StopwatchFixture::STOPWATCH_PAUSED, $stopwatches[1]->stopwatchId);
    }

    public function testAllForPlayerWithNoStopwatchesReturnsEmpty(): void
    {
        $stopwatches = $this->query->allForPlayer(PlayerFixture::PLAYER_PRIVATE);

        self::assertEmpty($stopwatches);
    }

    public function testOneWithoutALapStandsWhereItWasPrepared(): void
    {
        $database = self::getContainer()->get(Connection::class);
        $database->executeStatement("UPDATE stopwatch SET status = 'paused' WHERE id = ?", [StopwatchFixture::STOPWATCH_RUNNING]);
        $preparedAt = self::getContainer()->get(ClockInterface::class)->now()->modify('-20 minutes');
        $neverRan = Uuid::uuid7($preparedAt)->toString();
        $database->insert('stopwatch', ['id' => $neverRan, 'player_id' => PlayerFixture::PLAYER_REGULAR, 'puzzle_id' => PuzzleFixture::PUZZLE_500_02, 'laps' => '[]', 'status' => 'not_started']);

        $detail = $this->query->byId($neverRan, PlayerFixture::PLAYER_REGULAR);
        self::assertSame(StopwatchStatus::NotStarted, $detail->status);
        self::assertSame([0, 0, 0, 0], [$detail->lapCount, $detail->totalSeconds, $detail->totalMilliseconds, $detail->interval]);
        self::assertNull($detail->firstStart);
        self::assertNull($detail->lastEnd);
        self::assertSame($preparedAt->getTimestamp(), $detail->lastActivity()->getTimestamp());
        self::assertSame(PuzzleFixture::PUZZLE_500_02, $detail->puzzleId);

        self::assertSame(
            [StopwatchFixture::STOPWATCH_RUNNING, $neverRan, StopwatchFixture::STOPWATCH_PAUSED],
            array_column($this->query->allForPlayer(PlayerFixture::PLAYER_REGULAR), 'stopwatchId'),
        );

        $this->expectException(StopwatchNotFound::class);
        $this->query->byId($neverRan, PlayerFixture::PLAYER_ADMIN);
    }

    public function testTheMeasuredTimeStaysWhenItsPuzzleIsDeleted(): void
    {
        $database = self::getContainer()->get(Connection::class);
        $puzzleId = Uuid::uuid7()->toString();
        $database->insert('puzzle', ['id' => $puzzleId, 'name' => 'Added by mistake', 'pieces_count' => 500, 'approved' => 'false', 'is_available' => 'false']);
        $database->executeStatement('UPDATE stopwatch SET puzzle_id = ? WHERE id = ?', [$puzzleId, StopwatchFixture::STOPWATCH_PAUSED]);
        $before = $this->query->byId(StopwatchFixture::STOPWATCH_PAUSED);
        self::assertSame('Added by mistake', $before->puzzleName);

        $database->executeStatement('DELETE FROM puzzle WHERE id = ?', [$puzzleId]);

        $after = $this->query->byId(StopwatchFixture::STOPWATCH_PAUSED);
        self::assertNull($after->puzzleId);
        self::assertSame($before->totalMilliseconds, $after->totalMilliseconds);
        self::assertSame(1800, $after->totalSeconds);
    }

    public function testOtherPlayersStopwatchIsNotFound(): void
    {
        self::assertSame(StopwatchFixture::STOPWATCH_PAUSED, $this->query->byId(StopwatchFixture::STOPWATCH_PAUSED, PlayerFixture::PLAYER_REGULAR)->stopwatchId);

        $this->expectException(StopwatchNotFound::class);
        $this->query->byId(StopwatchFixture::STOPWATCH_PAUSED, PlayerFixture::PLAYER_ADMIN);
    }
}
