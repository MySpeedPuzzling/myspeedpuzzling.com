<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Exceptions\EventPhotosNotManageable;
use SpeedPuzzling\Web\Exceptions\PuzzleSolvingTimeNotFound;
use SpeedPuzzling\Web\Message\HideResultFromEventPhotos;
use SpeedPuzzling\Web\Message\ShowResultInEventPhotosAgain;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleSolvingTimeFixture;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Hide / Show again of a finish on an event's Community tab (docs/features/galleries.md §4.2): the event's team (or an
 * admin) only, a result of that event only, idempotent both ways. WJPC 2024 has no maintainers: the admin is its team.
 */
final class EventPhotosVisibilityHandlersTest extends KernelTestCase
{
    private const string EVENT = CompetitionFixture::COMPETITION_WJPC_2024;

    public function testTheTeamHidesAndShowsAgainAndTwiceChangesNothing(): void
    {
        self::bootKernel();

        $this->dispatch(new HideResultFromEventPhotos(self::EVENT, PlayerFixture::PLAYER_ADMIN, PuzzleSolvingTimeFixture::TIME_09));
        $this->dispatch(new HideResultFromEventPhotos(self::EVENT, PlayerFixture::PLAYER_ADMIN, PuzzleSolvingTimeFixture::TIME_09));
        self::assertSame(1, $this->hidden());
        self::assertSame(PlayerFixture::PLAYER_ADMIN, $this->connection()->fetchOne('SELECT hidden_by_id FROM event_hidden_result WHERE competition_id = :id', ['id' => self::EVENT]));

        $this->dispatch(new ShowResultInEventPhotosAgain(self::EVENT, PlayerFixture::PLAYER_ADMIN, PuzzleSolvingTimeFixture::TIME_09));
        $this->dispatch(new ShowResultInEventPhotosAgain(self::EVENT, PlayerFixture::PLAYER_ADMIN, PuzzleSolvingTimeFixture::TIME_09));
        self::assertSame(0, $this->hidden());
    }

    public function testNobodyElseAndNoResultOfAnotherEvent(): void
    {
        self::bootKernel();

        $this->assertRefused(new HideResultFromEventPhotos(self::EVENT, PlayerFixture::PLAYER_WITH_FAVORITES, PuzzleSolvingTimeFixture::TIME_09), EventPhotosNotManageable::class);
        $this->assertRefused(new HideResultFromEventPhotos(self::EVENT, PlayerFixture::PLAYER_ADMIN, PuzzleSolvingTimeFixture::TIME_37), PuzzleSolvingTimeNotFound::class);
        self::assertSame(0, $this->hidden());

        $this->dispatch(new HideResultFromEventPhotos(self::EVENT, PlayerFixture::PLAYER_ADMIN, PuzzleSolvingTimeFixture::TIME_09));
        $this->assertRefused(new ShowResultInEventPhotosAgain(self::EVENT, PlayerFixture::PLAYER_WITH_FAVORITES, PuzzleSolvingTimeFixture::TIME_09), EventPhotosNotManageable::class);
        self::assertSame(1, $this->hidden());
    }

    /**
     * @param class-string<\Throwable> $expected
     */
    private function assertRefused(object $message, string $expected): void
    {
        try {
            $this->dispatch($message);
            self::fail('Refused: ' . $expected);
        } catch (HandlerFailedException $exception) {
            self::assertInstanceOf($expected, $exception->getPrevious());
        } catch (\Throwable $exception) {
            // An HTTP exception reaches the caller unwrapped (UnwrapHttpExceptionMiddleware)
            self::assertInstanceOf($expected, $exception);
        }
    }

    private function dispatch(object $message): void
    {
        self::getContainer()->get(MessageBusInterface::class)->dispatch($message);
    }

    private function hidden(): int
    {
        $count = $this->connection()->fetchOne('SELECT COUNT(*) FROM event_hidden_result WHERE competition_id = :id', ['id' => self::EVENT]);
        self::assertIsInt($count);

        return $count;
    }

    private function connection(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
