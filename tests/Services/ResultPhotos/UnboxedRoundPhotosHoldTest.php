<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\ResultPhotos;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use SpeedPuzzling\Web\Services\ResultPhotos\UnboxedRoundPhotosHold;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleSolvingTimeFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\RoundClock;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * UnboxedRoundPhotosHold::sqlHeld() reads the round's clock in SQL - the same answer as RoundClock for every state of it,
 * to the second (docs/features/result-photos.md §4).
 */
final class UnboxedRoundPhotosHoldTest extends KernelTestCase
{
    private const string ROUND = OnlineRoundsFixture::ROUND_ONLINE_SOLO;
    private const string TIME = PuzzleSolvingTimeFixture::TIME_08;

    /**
     * @return iterable<string, array{null|string, null|int, null|int, null|int, null|int, bool}>
     *     status, seconds since the start, seconds since the stop, minutes limit, extra minutes => held
     */
    public static function clocks(): iterable
    {
        yield 'no start yet' => [null, null, null, 60, null, false];
        yield 'a status without a start' => ['stopped', null, null, 60, null, false];
        yield 'a start without a status' => [null, 60, null, 60, null, false];
        yield 'counting down' => ['scheduled', -600, null, 60, null, true];
        yield 'counting down, stored as running' => ['running', -10, null, 60, null, true];
        yield 'the first second' => ['scheduled', 0, null, 60, null, true];
        yield 'running' => ['running', 1800, null, 60, null, true];
        yield 'the last second' => ['running', 3599, null, 60, null, true];
        yield 'the end' => ['running', 3600, null, 60, null, false];
        yield 'long over, nobody stopped it' => ['running', 90_000, null, 60, null, false];
        yield 'extra time running' => ['running', 3600, null, 60, 15, true];
        yield 'the last second of the extra time' => ['running', 4499, null, 60, 15, true];
        yield 'the end of the extra time' => ['running', 4500, null, 60, 15, false];
        yield 'extra time of zero minutes' => ['running', 3600, null, 60, 0, false];
        yield 'ended before the limit' => ['stopped', 1800, 5, 60, 15, false];
        yield 'ended inside the extra time' => ['stopped', 3900, 5, 60, 15, false];
        yield 'no limit' => ['running', 60, null, null, null, false];
        yield 'no limit, extra minutes' => ['running', 60, null, null, 15, false];
        yield 'no limit, counting down' => ['scheduled', -60, null, null, null, true];
    }

    #[DataProvider('clocks')]
    public function testTheHoldFollowsTheRoundsClock(null|string $status, null|int $startedAgo, null|int $stoppedAgo, null|int $limit, null|int $extra, bool $held): void
    {
        self::bootKernel();
        $this->round($status, $startedAgo, $stoppedAgo, $limit, $extra);
        $clock = RoundClock::fromStopwatch($status, self::ago($startedAgo), self::ago($stoppedAgo), $limit ?? 0, TestClock::now(), $extra);

        self::assertSame($held, $clock->isWaiting() === false && $clock->isOverForEverybody() === false, 'What the clock itself says');
        self::assertSame($held, $this->held(), 'What the photos follow');
    }

    public function testOnlyAnOnlineRoundWithoutTheBoxPictureHoldsThem(): void
    {
        self::bootKernel();
        $database = $this->connection();
        $this->round('running', 1800, null, 60, null);
        self::assertTrue($this->held());

        $database->executeStatement('UPDATE competition_round SET unboxed = false WHERE id = :id', ['id' => self::ROUND]);
        self::assertFalse($this->held(), 'With the box picture');

        $database->executeStatement('UPDATE competition_round_puzzle SET unboxed = true WHERE round_id = :id', ['id' => self::ROUND]);
        self::assertTrue($this->held(), 'One puzzle of the round without it');

        $database->executeStatement('UPDATE puzzle_solving_time SET competition_round_id = NULL WHERE id = :id', ['id' => self::TIME]);
        self::assertFalse($this->held(), 'A result of no round');

        $database->executeStatement('UPDATE puzzle_solving_time SET competition_round_id = :round WHERE id = :id', ['round' => self::ROUND, 'id' => self::TIME]);
        $database->executeStatement('DELETE FROM online_entry_media');
        $database->executeStatement('DELETE FROM online_event');
        $database->executeStatement('DELETE FROM online_entry');
        $database->executeStatement('DELETE FROM online_round WHERE round_id = :id', ['id' => self::ROUND]);
        self::assertFalse($this->held(), 'A round at a venue');
    }

    private function round(null|string $status, null|int $startedAgo, null|int $stoppedAgo, null|int $limit, null|int $extra): void
    {
        $database = $this->connection();
        $database->executeStatement(
            'UPDATE competition_round SET unboxed = true, stopwatch_status = :status, stopwatch_started_at = :started, stopwatch_stopped_at = :stopped, minutes_limit = :limit WHERE id = :id',
            ['status' => $status, 'started' => self::ago($startedAgo)?->format('Y-m-d H:i:s'), 'stopped' => self::ago($stoppedAgo)?->format('Y-m-d H:i:s'), 'limit' => $limit, 'id' => self::ROUND],
        );
        $database->executeStatement('UPDATE online_round SET extra_minutes = :extra WHERE round_id = :id', ['extra' => $extra, 'id' => self::ROUND]);
        $database->executeStatement('UPDATE puzzle_solving_time SET competition_round_id = :round WHERE id = :id', ['round' => self::ROUND, 'id' => self::TIME]);
    }

    private function held(): bool
    {
        $held = $this->connection()->fetchOne(
            'SELECT (' . UnboxedRoundPhotosHold::sqlHeld('pst') . ')::int FROM puzzle_solving_time pst WHERE pst.id = :id',
            ['id' => self::TIME, 'now' => TestClock::sqlParameter()],
        );
        self::assertContains($held, [0, 1], 'Always an answer, never NULL');

        return $held === 1;
    }

    private static function ago(null|int $seconds): null|DateTimeImmutable
    {
        return $seconds === null ? null : TestClock::now()->setTimestamp(TestClock::timestamp() - $seconds);
    }

    private function connection(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
