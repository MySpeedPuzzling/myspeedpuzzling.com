<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\RemindOfRunningStopwatches;
use SpeedPuzzling\Web\Message\RenameStopwatch;
use SpeedPuzzling\Web\Message\StartStopwatch;
use SpeedPuzzling\Web\Message\StopStopwatch;
use SpeedPuzzling\Web\Query\GetForgottenStopwatches;
use SpeedPuzzling\Web\Query\GetNotifications;
use SpeedPuzzling\Web\Results\PlayerNotification;
use SpeedPuzzling\Web\Services\Push\PushComposer;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\NotificationType;
use SpeedPuzzling\Web\Value\PushCategory;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * docs/features/stopwatch.md "Still running". The stopwatch starts at the suite's now: 14:00 in Prague.
 */
final class RemindOfRunningStopwatchesTest extends KernelTestCase
{
    private MessageBusInterface $messageBus;
    private Connection $database;
    private string $stopwatchId;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->messageBus = self::getContainer()->get(MessageBusInterface::class);
        $this->database = self::getContainer()->get(Connection::class);

        // The fixtures' own ones run too
        $this->database->executeStatement("UPDATE stopwatch SET status = 'paused' WHERE status = 'running'");
        $id = Uuid::uuid7();
        $this->stopwatchId = $id->toString();
        $this->messageBus->dispatch(new StartStopwatch($id, PlayerFixture::PLAYER_REGULAR_USER_ID, null));
        $this->zone('Europe/Prague');
    }

    public function testToldInTheMorningAndOnce(): void
    {
        // 02:05 in Prague, then 07:55
        $this->hoursLater(12, 5);
        $this->hoursLater(5, 50);
        self::assertSame([], $this->said());

        $this->hoursLater(0, 5);
        $this->hoursLater(0, 5);
        self::assertSame(['Your stopwatch passed 12 hours. Still puzzling?'], $this->said());

        $this->messageBus->dispatch(new RenameStopwatch(Uuid::fromString($this->stopwatchId), PlayerFixture::PLAYER_REGULAR_USER_ID, 'Kitchen <b>table</b>'));
        self::assertSame(['Your stopwatch “Kitchen <b>table</b>” passed 12 hours. Still puzzling?'], $this->said());

        $push = self::getContainer()->get(PushComposer::class)->forNotification($this->lines()[0], '018d0000-0000-7000-8000-0000000000aa', 'en');
        self::assertNotNull($push);
        self::assertSame('Your stopwatch is still running', $push->title);
        self::assertSame(PushCategory::StopwatchRunning, $push->category);
        self::assertSame('/en/stopwatch/' . $this->stopwatchId, $push->path);
    }

    public function testInTheDaytimeRightAfterTwelveHours(): void
    {
        // Started at 05:00 in Los Angeles
        $this->zone('America/Los_Angeles');

        $this->hoursLater(11, 55);
        self::assertSame([], $this->said());

        $this->hoursLater(0, 5);
        self::assertCount(1, $this->said());
    }

    public function testWithoutAZoneAtTheTimeOfDayTheyStartedIt(): void
    {
        $this->zone(null);

        $this->hoursLater(23, 55);
        self::assertSame([], $this->said());

        $this->hoursLater(0, 5);
        self::assertCount(1, $this->said());
    }

    public function testNothingAboutAPausedOne(): void
    {
        $this->messageBus->dispatch(new StopStopwatch(Uuid::fromString($this->stopwatchId), PlayerFixture::PLAYER_REGULAR_USER_ID, 5_000));

        $this->hoursLater(20);

        self::assertSame([], $this->said());
    }

    /**
     * Forgotten long before the reminder was built, or while the job stood still
     */
    public function testNothingAboutOneForgottenForDays(): void
    {
        $this->hoursLater(31);

        self::assertSame([], $this->said());
    }

    /**
     * A zone nobody knows is no zone, a start nobody can read is no start - and the others are told all the same
     */
    public function testOneOddRowDoesNotStopTheOthers(): void
    {
        foreach (['2026-10-14 99:99:99', 'epoch', ''] as $start) {
            $this->database->insert('stopwatch', [
                'id' => Uuid::uuid7()->toString(),
                'player_id' => PlayerFixture::PLAYER_ADMIN,
                'laps' => json_encode([['start' => $start, 'end' => null]], JSON_THROW_ON_ERROR),
                'status' => 'running',
            ]);
        }

        $this->database->insert('stopwatch', ['id' => Uuid::uuid7()->toString(), 'player_id' => PlayerFixture::PLAYER_ADMIN, 'laps' => '{}', 'status' => 'running']);
        $this->zone('Mars/Olympus');

        $forgotten = self::getContainer()->get(GetForgottenStopwatches::class);
        self::assertSame([], $forgotten->toRemindOf(TestClock::now()->modify('+23 hours')));
        self::assertSame([$this->stopwatchId], $forgotten->toRemindOf(TestClock::now()->modify('+24 hours')));
    }

    public function testNoNewsOnceItIsStopped(): void
    {
        $this->hoursLater(19);
        self::assertNull($this->lines()[0]->readAt);

        $this->messageBus->dispatch(new StopStopwatch(Uuid::fromString($this->stopwatchId), PlayerFixture::PLAYER_REGULAR_USER_ID, null));
        $this->hoursLater(0, 5);

        self::assertNotNull($this->lines()[0]->readAt);
    }

    /**
     * Other news about a stopwatch, of a type this release does not know: it is neither "told already" nor read by itself
     */
    public function testOtherNewsAboutItCountsForNothing(): void
    {
        $other = Uuid::uuid7()->toString();
        $this->database->insert('notification', [
            'id' => $other,
            'player_id' => PlayerFixture::PLAYER_ADMIN,
            'type' => 'StopwatchTogether',
            'notified_at' => TestClock::now()->format('Y-m-d H:i:s'),
            'target_stopwatch_id' => $this->stopwatchId,
        ]);

        $this->hoursLater(19);
        self::assertCount(1, $this->said());

        $this->messageBus->dispatch(new StopStopwatch(Uuid::fromString($this->stopwatchId), PlayerFixture::PLAYER_REGULAR_USER_ID, null));
        $this->hoursLater(0, 5);

        self::assertNotNull($this->lines()[0]->readAt);
        self::assertNull($this->database->fetchOne('SELECT read_at FROM notification WHERE id = ?', [$other]));
    }

    private function hoursLater(int $hours, int $minutes = 0): void
    {
        self::getContainer()->get(ClockInterface::class)->sleep($hours * 3600 + $minutes * 60);
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $this->messageBus->dispatch(new RemindOfRunningStopwatches());
    }

    private function zone(null|string $timezone): void
    {
        $this->database->executeStatement('UPDATE player SET timezone = ? WHERE id = ?', [$timezone, PlayerFixture::PLAYER_REGULAR]);
    }

    /**
     * @return list<PlayerNotification>
     */
    private function lines(): array
    {
        return array_values(array_filter(
            self::getContainer()->get(GetNotifications::class)->forPlayer(PlayerFixture::PLAYER_REGULAR, 50),
            static fn (PlayerNotification $line): bool => $line->notificationType === NotificationType::StopwatchStillRunning,
        ));
    }

    /**
     * @return list<string> the sentences of the bell
     */
    private function said(): array
    {
        self::getContainer()->get(RequestStack::class)->push(Request::create('/en/notifications'));

        return array_map(function (PlayerNotification $line): string {
            $row = new Crawler(self::getContainer()->get('twig')->render('notifications/_event.html.twig', ['notification' => $line, 'position' => 1, 'is_new' => false, 'social' => null]));
            self::assertSame('/en/stopwatch/' . $this->stopwatchId, $row->filter('[data-testid="stopwatch-running-notification"] .ntf-sentence, .ntf-sentence')->attr('href'));

            return $row->filter('.ntf-sentence')->text();
        }, $this->lines());
    }
}
