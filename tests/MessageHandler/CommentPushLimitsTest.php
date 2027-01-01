<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use SpeedPuzzling\Web\Services\StopwatchTogether;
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
use SpeedPuzzling\Web\Value\PushPlatform;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;

/**
 * The comment pushes at their limits (docs/features/home-feed/phase-4-comments.md "Push"): at most one per receiver and
 * result in 10 minutes (the bell row carries the rest) and 20 a day per receiver - both comment types share them. The
 * test environment sets the limiters out of reach (their cache outlives the test and the run), so the handler is built
 * here with in-memory factories of production's shape.
 */
final class CommentPushLimitsTest extends KernelTestCase
{
    private const string OWNER = PlayerFixture::PLAYER_WITH_FAVORITES;
    private const string COMMENTER = PlayerFixture::PLAYER_REGULAR;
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
            installationId: 'install-comment-push',
            platform: PushPlatform::Ios,
            token: 'a1b2c3d4e5f60718293a4b5c6d7e8f90a1b2c3d4e5f60718293a4b5c6d7e8f90',
            environment: PushEnvironment::Sandbox,
            appVersion: '1.1.0',
        ));
    }

    public function testOnePushPerResultInTenMinutesAnotherResultStillPushes(): void
    {
        // Production's per-result limiter: fixed window, 1 in 10 minutes
        $handler = $this->handler(perResult: new RateLimiterFactory(['id' => 'push_comments_per_result', 'policy' => 'fixed_window', 'limit' => 1, 'interval' => '10 minutes'], new InMemoryStorage()));

        // A reply under the owner's own comment: the reply row pushes first ...
        $ownComment = $this->seedComment(self::TIME, 'Thanks for looking', self::OWNER);
        $this->seedComment(self::TIME, 'You are welcome', parentId: $ownComment);
        self::assertSame(1, $this->pushesFor($handler, $this->notify(self::TIME, NotificationType::ResultCommentReplies)), 'the first push of the result goes');

        // ... and a comment row on the same result shares its window: the bell row only
        $this->seedComment(self::TIME, 'Second');
        $row = $this->notify(self::TIME, NotificationType::ResultComments);
        self::assertSame(0, $this->pushesFor($handler, $row));

        // The row reopened by the next comment on the same result: still the bell row only
        $this->seedComment(self::TIME, 'Third');
        self::assertSame(0, $this->pushesFor($handler, $row));

        $this->seedComment(self::OTHER_TIME, 'Elsewhere');
        self::assertSame(1, $this->pushesFor($handler, $this->notify(self::OTHER_TIME, NotificationType::ResultComments)), 'another result has its own window');
    }

    public function testTheDailyLimitPerReceiverCutsTheRest(): void
    {
        $handler = $this->handler(perPlayer: new RateLimiterFactory(['id' => 'push_comments_per_player', 'policy' => 'sliding_window', 'limit' => 2, 'interval' => '24 hours'], new InMemoryStorage()));

        $this->seedComment(self::TIME, 'One');
        $this->seedComment(self::OTHER_TIME, 'Two');
        $this->seedComment(self::THIRD_TIME, 'Three');

        self::assertSame(1, $this->pushesFor($handler, $this->notify(self::TIME, NotificationType::ResultComments)));
        self::assertSame(1, $this->pushesFor($handler, $this->notify(self::OTHER_TIME, NotificationType::ResultComments)));
        self::assertSame(0, $this->pushesFor($handler, $this->notify(self::THIRD_TIME, NotificationType::ResultComments)), 'past the day\'s limit the bell row only');
    }

    private function handler(null|RateLimiterFactory $perResult = null, null|RateLimiterFactory $perPlayer = null): PushOnNotificationCreated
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
            self::limiter('push_reactions_per_player', self::OUT_OF_REACH),
            $perResult ?? self::limiter('push_comments_per_result', self::OUT_OF_REACH),
            $perPlayer ?? self::limiter('push_comments_per_player', self::OUT_OF_REACH),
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

    private function pushesFor(PushOnNotificationCreated $handler, Notification $notification): int
    {
        $this->async->reset();
        $handler(new NotificationCreated($notification->id, $notification->player->id, $notification->type));

        return count(array_filter(
            $this->async->getSent(),
            static fn (object $envelope): bool => $envelope->getMessage() instanceof DeliverPush,
        ));
    }

    private function notify(string $timeId, NotificationType $type): Notification
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $notification = new Notification(
            id: Uuid::uuid7(),
            player: $entityManager->find(Player::class, self::OWNER) ?? throw new \LogicException('No owner'),
            type: $type,
            notifiedAt: self::getContainer()->get(ClockInterface::class)->now(),
            targetSolvingTime: $entityManager->find(PuzzleSolvingTime::class, $timeId),
        );
        $entityManager->persist($notification);
        $entityManager->flush();

        return $notification;
    }

    private function seedComment(string $timeId, string $text, string $authorId = self::COMMENTER, null|string $parentId = null): string
    {
        $id = Uuid::uuid7()->toString();
        self::getContainer()->get(Connection::class)->executeStatement(
            'INSERT INTO result_comment (id, solving_time_id, player_id, parent_id, content, created_at) VALUES (:id, :time, :player, :parent, :content, ' . TestClock::SQL_NOW . ')',
            ['id' => $id, 'time' => $timeId, 'player' => $authorId, 'parent' => $parentId, 'content' => $text],
        );

        return $id;
    }
}
