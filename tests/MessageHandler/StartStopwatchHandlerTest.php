<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Entity\Stopwatch;
use SpeedPuzzling\Web\Exceptions\StopwatchAlreadyStarted;
use SpeedPuzzling\Web\Message\StartStopwatch;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\PuzzleRepository;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\StopwatchStatus;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Start with the id of a stopwatch that is there already
 */
final class StartStopwatchHandlerTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
    }

    public function testOneThatNeverRanStartsAtTheTapWithThePuzzleItHas(): void
    {
        $stopwatch = $this->stopwatch(StopwatchStatus::NotStarted);

        $this->start($stopwatch, 90_250);

        $started = $this->stored($stopwatch);
        self::assertSame('running', $started['status']);
        self::assertSame(PuzzleFixture::PUZZLE_500_01, $started['puzzle_id']);
        self::assertSame([['start' => TestClock::now()->modify('-90250 milliseconds')->format('Y-m-d H:i:s.v'), 'end' => null]], json_decode($started['laps'], true));

        // Its answer was lost, the page sends it again
        $this->start($stopwatch, 95_000);
        self::assertSame($started, $this->stored($stopwatch));
    }

    public function testOneThatRanStaysAsItIs(): void
    {
        foreach ([StopwatchStatus::Running, StopwatchStatus::Paused, StopwatchStatus::Finished] as $status) {
            $stopwatch = $this->stopwatch($status);
            $before = $this->stored($stopwatch);
            self::assertSame($status->value, $before['status']);

            $this->start($stopwatch);

            self::assertSame($before, $this->stored($stopwatch));
        }
    }

    public function testSomebodyElsesStaysAsItIs(): void
    {
        $stopwatch = $this->stopwatch(StopwatchStatus::NotStarted);
        $before = $this->stored($stopwatch);

        try {
            $this->start($stopwatch, userId: PlayerFixture::PLAYER_PRIVATE_USER_ID);
            self::fail('Somebody else started it');
        } catch (HandlerFailedException $failed) {
            self::assertInstanceOf(StopwatchAlreadyStarted::class, $failed->getPrevious());
        }

        self::assertSame($before, $this->stored($stopwatch));
    }

    private function start(UuidInterface $stopwatchId, int $tappedMillisecondsAgo = 0, string $userId = PlayerFixture::PLAYER_REGULAR_USER_ID): void
    {
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new StartStopwatch($stopwatchId, $userId, null, $tappedMillisecondsAgo));
    }

    private function stopwatch(StopwatchStatus $status): UuidInterface
    {
        $puzzle = self::getContainer()->get(PuzzleRepository::class)->get(PuzzleFixture::PUZZLE_500_01);
        $stopwatch = new Stopwatch(Uuid::uuid7(), self::getContainer()->get(PlayerRepository::class)->get(PlayerFixture::PLAYER_REGULAR), $puzzle);

        if ($status !== StopwatchStatus::NotStarted) {
            $stopwatch->start(TestClock::now()->modify('-1 hour'));
        }

        if ($status === StopwatchStatus::Paused || $status === StopwatchStatus::Finished) {
            $stopwatch->pause(TestClock::now()->modify('-10 minutes'));
        }

        if ($status === StopwatchStatus::Finished) {
            $stopwatch->finish($puzzle);
        }

        $this->entityManager->persist($stopwatch);
        $this->entityManager->flush();
        $this->entityManager->clear();

        return $stopwatch->id;
    }

    /**
     * @return array{status: string, puzzle_id: null|string, laps: string}
     */
    private function stored(UuidInterface $stopwatchId): array
    {
        /** @var array{status: string, puzzle_id: null|string, laps: string} $row */
        $row = self::getContainer()->get(Connection::class)->fetchAssociative('SELECT status, puzzle_id, laps::text AS laps FROM stopwatch WHERE id = ?', [$stopwatchId->toString()]);

        return $row;
    }
}
