<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use SpeedPuzzling\Web\Services\StopwatchTogether;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\NullLogger;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Services\LiveCard\LiveCardPushSwitch;
use SpeedPuzzling\Web\Repository\NotificationRepository;
use SpeedPuzzling\Web\Query\GetRoundCardPhones;
use SpeedPuzzling\Web\Query\GetRoundCard;
use SpeedPuzzling\Web\Entity\Notification;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Entity\PuzzleSolvingTime;
use SpeedPuzzling\Web\Events\NotificationCreated;
use SpeedPuzzling\Web\Message\DeliverPush;
use SpeedPuzzling\Web\Message\RegisterPushDevice;
use SpeedPuzzling\Web\MessageHandler\PushOnNotificationCreated;
use SpeedPuzzling\Web\Query\GetNotifications;
use SpeedPuzzling\Web\Query\GetPushTargets;
use SpeedPuzzling\Web\Query\GetUserBlocks;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\SentPushRepository;
use SpeedPuzzling\Web\Services\Push\PushComposer;
use SpeedPuzzling\Web\Services\Push\PushFanOut;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleSolvingTimeFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\NotificationType;
use SpeedPuzzling\Web\Value\PushEnvironment;
use SpeedPuzzling\Web\Value\PushMessage;
use SpeedPuzzling\Web\Value\PushPlatform;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;

/**
 * The phone's note about applause (docs/features/home-feed/phase-3-reactions-share.md "Push"): one for everything the player has
 * not seen, at most one in three hours. Built with an in-memory limiter of production's shape, as CommentPushLimitsTest.
 */
final class ApplausePushTest extends KernelTestCase
{
    private const string OWNER = PlayerFixture::PLAYER_WITH_FAVORITES;
    // Three solo results of the owner
    private const string TIME = PuzzleSolvingTimeFixture::TIME_18;
    private const string OTHER_TIME = PuzzleSolvingTimeFixture::TIME_33;
    private const string THIRD_TIME = PuzzleSolvingTimeFixture::TIME_35;
    private const int OUT_OF_REACH = 100000;

    private InMemoryTransport $async;

    protected function setUp(): void
    {
        self::bootKernel();

        $transport = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $transport);
        $this->async = $transport;
        $this->async->reset();

        self::getContainer()->get(MessageBusInterface::class)->dispatch(new RegisterPushDevice(
            playerId: self::OWNER,
            installationId: 'install-applause-push',
            platform: PushPlatform::Ios,
            token: 'a1b2c3d4e5f60718293a4b5c6d7e8f90a1b2c3d4e5f60718293a4b5c6d7e8f90',
            environment: PushEnvironment::Sandbox,
            appVersion: '1.1.0',
        ));
    }

    public function testOneNoteTellsOfEverythingUnreadAndTheNextComesAfterThreeHours(): void
    {
        $one = new RateLimiterFactory(['id' => 'push_reactions_per_player', 'policy' => 'fixed_window', 'limit' => 1, 'interval' => '3 hours'], new InMemoryStorage());

        $first = $this->pushesFor($this->handler($one), $this->applauded(self::TIME, [PlayerFixture::PLAYER_REGULAR]));
        self::assertCount(1, $first);
        self::assertStringContainsString('John Doe applauded your finish of', $first[0]->body);
        self::assertStringContainsString('/result/' . self::TIME, $first[0]->path);

        // Within the three hours the bell has it
        self::assertSame([], $this->pushesFor($this->handler($one), $this->applauded(self::OTHER_TIME, [PlayerFixture::PLAYER_REGULAR, PlayerFixture::PLAYER_ADMIN])));

        // After them the note tells of all three finishes, everybody counted once and nobody private named
        $second = $this->pushesFor($this->handler(self::limiter('push_reactions_per_player', 1)), $this->applauded(self::THIRD_TIME, [PlayerFixture::PLAYER_PRIVATE]));
        self::assertCount(1, $second);
        self::assertMatchesRegularExpression('/^(John Doe, Admin User|Admin User, John Doe) and 1 other applauded 3 of your finishes$/u', $second[0]->body);
        $private = self::getContainer()->get(PlayerRepository::class)->get(PlayerFixture::PLAYER_PRIVATE)->name;
        self::assertNotNull($private);
        self::assertStringNotContainsString($private, $second[0]->title . $second[0]->body);
        self::assertStringStartsWith('/en/notifications?', $second[0]->path);
        self::assertSame($first[0]->threadId, $second[0]->threadId, 'It takes the place of the first');
    }

    /**
     * As the bell's newest row: only the month of the newest applause, by the player's own calendar
     */
    public function testAtTheEdgeOfAMonthTheNoteTellsOfTheNewerMonthOnly(): void
    {
        $owner = self::getContainer()->get(PlayerRepository::class)->get(self::OWNER);
        $owner->changeTimezone('America/New_York');
        // 30 September, 23:00 in New York; in UTC and in Prague it is October already
        $this->applauded(self::TIME, [PlayerFixture::PLAYER_ADMIN], '2026-10-01 03:00:00');

        $first = $this->pushesFor($this->handler(), $this->applauded(self::OTHER_TIME, [PlayerFixture::PLAYER_REGULAR], '2026-10-01 05:00:00'));
        self::assertCount(1, $first);
        self::assertStringContainsString('John Doe applauded your finish of', $first[0]->body);

        $second = $this->pushesFor($this->handler(), $this->applauded(self::THIRD_TIME, [PlayerFixture::PLAYER_REGULAR], '2026-10-01 06:00:00'));
        self::assertCount(1, $second);
        self::assertSame('John Doe applauded 2 of your finishes', $second[0]->body);
    }

    public function testSeenApplauseIsNotToldAgainAndABlockedPlayerNever(): void
    {
        $this->applauded(self::TIME, [PlayerFixture::PLAYER_ADMIN]);
        self::getContainer()->get(Connection::class)->executeStatement('UPDATE notification SET read_at = notified_at WHERE player_id = :player', ['player' => self::OWNER]);
        $this->applauded(self::OTHER_TIME, [PlayerFixture::PLAYER_REGULAR]);
        self::getContainer()->get(Connection::class)->executeStatement(
            'INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at) VALUES (:id, :owner, :blocked, ' . TestClock::SQL_NOW . ')',
            ['id' => Uuid::uuid7()->toString(), 'owner' => self::OWNER, 'blocked' => PlayerFixture::PLAYER_REGULAR],
        );

        $pushes = $this->pushesFor($this->handler(), $this->applauded(self::THIRD_TIME, [PlayerFixture::PLAYER_WITH_STRIPE]));
        self::assertCount(1, $pushes);
        self::assertStringStartsWith('Sarah Williams applauded your finish of', $pushes[0]->body);
    }

    private function handler(null|RateLimiterFactory $perPlayer = null): PushOnNotificationCreated
    {
        $container = self::getContainer();
        $clock = $container->get(ClockInterface::class);

        return new PushOnNotificationCreated(
            $container->get(GetPushTargets::class),
            $container->get(GetNotifications::class),
            $container->get(GetUserBlocks::class),
            $container->get(PlayerRepository::class),
            $container->get(CompetitionParticipantRepository::class),
            $container->get(PushComposer::class),
            new PushFanOut($container->get(MessageBusInterface::class), self::limiter('push_per_player', self::OUT_OF_REACH), $container->get(SentPushRepository::class), $container->get(PlayerRepository::class), $clock, new NullLogger()),
            $container->get(SentPushRepository::class),
            $perPlayer ?? self::limiter('push_reactions_per_player', self::OUT_OF_REACH),
            self::limiter('push_comments_per_result', self::OUT_OF_REACH),
            self::limiter('push_comments_per_player', self::OUT_OF_REACH),
            self::limiter('push_qa_per_question', self::OUT_OF_REACH),
            self::limiter('push_qa_per_player', self::OUT_OF_REACH),
            $clock,
            self::getContainer()->get(MessageBusInterface::class),
            $container->get(NotificationRepository::class),
            $container->get(GetRoundCard::class),
            $container->get(GetRoundCardPhones::class),
            $container->get(LiveCardPushSwitch::class),
            self::getContainer()->get(StopwatchTogether::class),
        );
    }

    private static function limiter(string $id, int $limit): RateLimiterFactory
    {
        return new RateLimiterFactory(['id' => $id, 'policy' => 'sliding_window', 'limit' => $limit, 'interval' => '24 hours'], new InMemoryStorage());
    }

    /**
     * @return list<PushMessage>
     */
    private function pushesFor(PushOnNotificationCreated $handler, Notification $notification): array
    {
        $this->async->reset();
        $handler(new NotificationCreated($notification->id, $notification->player->id, $notification->type));
        $pushes = [];

        foreach ($this->async->getSent() as $envelope) {
            if ($envelope->getMessage() instanceof DeliverPush) {
                $pushes[] = $envelope->getMessage()->message;
            }
        }

        return $pushes;
    }

    /**
     * @param list<string> $by
     */
    private function applauded(string $timeId, array $by, null|string $utc = null): Notification
    {
        foreach ($by as $player) {
            self::getContainer()->get(Connection::class)->executeStatement(
                "INSERT INTO result_reaction (id, solving_time_id, player_id, kind, created_at) VALUES (:id, :time, :player, 'applause', " . TestClock::SQL_NOW . ')',
                ['id' => Uuid::uuid7()->toString(), 'time' => $timeId, 'player' => $player],
            );
        }

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $notification = new Notification(
            id: Uuid::uuid7(),
            player: $entityManager->find(Player::class, self::OWNER) ?? throw new \LogicException('No owner'),
            type: NotificationType::ResultReactions,
            notifiedAt: $utc === null ? self::getContainer()->get(ClockInterface::class)->now() : new DateTimeImmutable($utc . ' UTC'),
            targetSolvingTime: $entityManager->find(PuzzleSolvingTime::class, $timeId),
        );
        $entityManager->persist($notification);
        $entityManager->flush();

        return $notification;
    }
}
