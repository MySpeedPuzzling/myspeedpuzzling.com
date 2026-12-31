<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\ChatMessage;
use SpeedPuzzling\Web\Entity\Conversation;
use SpeedPuzzling\Web\Entity\Notification;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Entity\PuzzleChangeRequest;
use SpeedPuzzling\Web\Entity\PuzzleSolvingTime;
use SpeedPuzzling\Web\Events\ChatMessageSent;
use SpeedPuzzling\Web\Events\NotificationCreated;
use SpeedPuzzling\Web\Message\DeliverPush;
use SpeedPuzzling\Web\Message\EditPushSettings;
use SpeedPuzzling\Web\Message\PushCatalogueDecisions;
use SpeedPuzzling\Web\Message\PushFollowedPlayerTime;
use SpeedPuzzling\Web\Message\RegisterPushDevice;
use SpeedPuzzling\Web\MessageHandler\DeliverPushHandler;
use SpeedPuzzling\Web\MessageHandler\PushCatalogueDecisionsHandler;
use SpeedPuzzling\Web\MessageHandler\PushOnChatMessageSent;
use SpeedPuzzling\Web\MessageHandler\PushFollowedPlayerTimeHandler;
use SpeedPuzzling\Web\MessageHandler\PushOnNotificationCreated;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\SentPushRepository;
use SpeedPuzzling\Web\Services\Push\ApnsClient;
use SpeedPuzzling\Web\Services\Push\PushFanOut;
use SpeedPuzzling\Web\Tests\DataFixtures\ConversationFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleReportFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleSolvingTimeFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestDouble\PushHttpMock;
use SpeedPuzzling\Web\Value\NotificationType;
use SpeedPuzzling\Web\Value\PushCategory;
use SpeedPuzzling\Web\Value\PushEnvironment;
use SpeedPuzzling\Web\Value\PushMessage;
use SpeedPuzzling\Web\Value\PushPlatform;
use SpeedPuzzling\Web\Value\QuietNotice;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Exception\RecoverableMessageHandlingException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;
use Psr\Log\NullLogger;

/**
 * Push notifications from a notification or a chat message to the phone (docs/features/mobile-apps/push-notifications.md):
 * who gets one, what it says, and what APNs / FCM answers do to the device.
 */
final class PushNotificationsHandlersTest extends KernelTestCase
{
    private const string IOS_TOKEN = 'a1b2c3d4e5f60718293a4b5c6d7e8f90a1b2c3d4e5f60718293a4b5c6d7e8f90';
    private const string FCM_TOKEN = 'dXyZ123:APA91bTestTokenForTheAndroidEmulatorAbcdefghijklmnopqrstuvwxyz0123456789';

    private MessageBusInterface $messageBus;
    private EntityManagerInterface $entityManager;
    private Connection $database;
    private InMemoryTransport $async;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->messageBus = self::getContainer()->get(MessageBusInterface::class);
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->database = self::getContainer()->get(Connection::class);

        $transport = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $transport);
        $this->async = $transport;
        $this->async->reset();
        PushHttpMock::reset();
    }

    private function registerDevice(string $playerId, PushPlatform $platform = PushPlatform::Ios, string $installation = 'install-0001'): string
    {
        $this->messageBus->dispatch(new RegisterPushDevice(
            playerId: $playerId,
            installationId: $installation,
            platform: $platform,
            token: $platform === PushPlatform::Ios ? self::IOS_TOKEN : self::FCM_TOKEN,
            environment: $platform === PushPlatform::Ios ? PushEnvironment::Sandbox : PushEnvironment::Production,
            appVersion: '1.1.0',
        ));

        $id = $this->database->fetchOne('SELECT id FROM push_device WHERE installation_id = :id', ['id' => $installation]);
        self::assertIsString($id);

        return $id;
    }

    private function notify(string $playerId, NotificationType $type, null|Player $actor = null, null|PuzzleChangeRequest $changeRequest = null): Notification
    {
        $notification = new Notification(
            id: Uuid::uuid7(),
            player: $this->player($playerId),
            type: $type,
            notifiedAt: self::getContainer()->get(ClockInterface::class)->now(),
            targetChangeRequest: $changeRequest,
            actorPlayer: $actor,
        );
        $this->entityManager->persist($notification);
        $this->entityManager->flush();

        return $notification;
    }

    private function notifyAbout(string $playerId, NotificationType $type, null|Conversation $targetConversation = null, null|PuzzleSolvingTime $targetSolvingTime = null): Notification
    {
        $notification = new Notification(
            id: Uuid::uuid7(),
            player: $this->player($playerId),
            type: $type,
            notifiedAt: self::getContainer()->get(ClockInterface::class)->now(),
            targetSolvingTime: $targetSolvingTime,
            targetConversation: $targetConversation,
        );
        $this->entityManager->persist($notification);
        $this->entityManager->flush();

        return $notification;
    }

    private function block(string $blockerId, string $blockedId): void
    {
        $this->database->insert('user_block', [
            'id' => Uuid::uuid7()->toString(),
            'blocker_id' => $blockerId,
            'blocked_id' => $blockedId,
            'blocked_at' => '2026-10-01 10:00:00',
            'source' => 'self',
        ]);
    }

    private function pushFor(Notification $notification): void
    {
        $this->async->reset();
        self::getContainer()->get(PushOnNotificationCreated::class)(
            new NotificationCreated($notification->id, $notification->player->id, $notification->type),
        );
    }

    /**
     * @phpstan-impure
     * @return list<DeliverPush>
     */
    private function queuedPushes(): array
    {
        $pushes = [];

        foreach ($this->async->getSent() as $envelope) {
            if ($envelope->getMessage() instanceof DeliverPush) {
                $pushes[] = $envelope->getMessage();
            }
        }

        return $pushes;
    }

    public function testANotificationRecordsTheEventItsPushComesFrom(): void
    {
        $this->notify(PlayerFixture::PLAYER_REGULAR, NotificationType::ModeratorRoleGranted);

        $events = array_filter(
            array_map(static fn ($envelope): object => $envelope->getMessage(), $this->async->getSent()),
            static fn (object $message): bool => $message instanceof NotificationCreated,
        );
        self::assertCount(1, $events);
    }

    public function testAPlayerWithoutTheAppGetsNothing(): void
    {
        $this->pushFor($this->notify(PlayerFixture::PLAYER_REGULAR, NotificationType::ModeratorRoleGranted));

        self::assertSame([], $this->queuedPushes());
    }

    public function testThePushSaysWhatTheBellRowSaysInThePlayersLanguage(): void
    {
        $deviceId = $this->registerDevice(PlayerFixture::PLAYER_REGULAR);
        $this->pushFor($this->notify(PlayerFixture::PLAYER_REGULAR, NotificationType::ModeratorInvitationReceived));

        $pushes = $this->queuedPushes();
        self::assertCount(1, $pushes);
        self::assertSame($deviceId, $pushes[0]->deviceId);
        self::assertSame(PushCategory::Catalogue, $pushes[0]->message->category);
        self::assertSame('Puzzle database', $pushes[0]->message->title);
        self::assertStringStartsWith('You are invited to become a community moderator!', $pushes[0]->message->body);
        self::assertMatchesRegularExpression('~^/en/moderator-guide\?pushed=[0-9a-f-]{36}$~', $pushes[0]->message->path);
        self::assertSame('puzzles', $pushes[0]->message->tab());

        $this->database->executeStatement("UPDATE player SET locale = 'cs' WHERE id = :id", ['id' => PlayerFixture::PLAYER_REGULAR]);
        $this->entityManager->clear();
        $this->pushFor($this->notify(PlayerFixture::PLAYER_REGULAR, NotificationType::ModeratorRoleRevoked));

        $pushes = $this->queuedPushes();
        self::assertCount(1, $pushes);
        self::assertSame('Databáze puzzlí', $pushes[0]->message->title);
        self::assertStringStartsWith('/notifikace', $pushes[0]->message->path);
    }

    public function testDecisionsAboutSuggestionsWaitAndComeAsOnePush(): void
    {
        $player = PlayerFixture::PLAYER_REGULAR;
        $this->registerDevice($player);
        $decide = self::getContainer()->get(PushCatalogueDecisionsHandler::class);
        $request = $this->entityManager->find(PuzzleChangeRequest::class, PuzzleReportFixture::CHANGE_REQUEST_PENDING);
        self::assertNotNull($request);

        $first = $this->notify($player, NotificationType::PuzzleChangeRequestApproved, changeRequest: $request);
        $this->pushFor($first);
        self::assertSame([], $this->queuedPushes(), 'not at once');
        $waiting = array_values(array_filter($this->async->getSent(), static fn ($envelope): bool => $envelope->getMessage() instanceof PushCatalogueDecisions));
        self::assertCount(1, $waiting);
        self::assertEquals(new PushCatalogueDecisions($player, $first->id->toString()), $waiting[0]->getMessage());
        self::assertSame(600_000, $waiting[0]->last(DelayStamp::class)?->getDelay());

        // Another one was decided meanwhile: the job of the first leaves both to the job of the last
        $last = $this->notify($player, NotificationType::PuzzleMergeRequestApproved);
        $this->async->reset();
        $decide(new PushCatalogueDecisions($player, $first->id->toString()));
        self::assertSame([], $this->queuedPushes());

        $decide(new PushCatalogueDecisions($player, $last->id->toString()));
        $this->entityManager->flush();
        $pushes = $this->queuedPushes();
        self::assertCount(1, $pushes);
        self::assertSame('2 of your suggestions were approved', $pushes[0]->message->body);
        self::assertStringStartsWith('/en/notifications?pushed=', $pushes[0]->message->path);

        // The next one is told alone, in the words of its bell row; what was pushed or read is not told again
        $this->database->executeStatement("UPDATE sent_push SET sent_at = sent_at - INTERVAL '1 hour'");
        $this->database->executeStatement("UPDATE notification SET notified_at = notified_at - INTERVAL '2 hours' WHERE id IN (:one, :other)", ['one' => $first->id->toString(), 'other' => $last->id->toString()]);
        $single = $this->notify($player, NotificationType::PuzzleChangeRequestApproved, changeRequest: $request);
        $this->async->reset();
        $decide(new PushCatalogueDecisions($player, $single->id->toString()));
        $this->entityManager->flush();
        $pushes = $this->queuedPushes();
        self::assertCount(1, $pushes);
        self::assertStringStartsWith('Your suggested changes were approved - ', $pushes[0]->message->body);

        // The same job once more (a worker died after the commit): the clock went on, nothing is left to tell
        $this->database->executeStatement("UPDATE notification SET notified_at = notified_at - INTERVAL '10 minutes' WHERE id = :id", ['id' => $single->id->toString()]);
        $this->async->reset();
        $decide(new PushCatalogueDecisions($player, $single->id->toString()));
        self::assertSame([], $this->queuedPushes());
    }

    public function testADeclinedSuggestionAmongThemIsNotCalledApproved(): void
    {
        $player = PlayerFixture::PLAYER_REGULAR;
        $this->registerDevice($player);
        $this->database->executeStatement("UPDATE player SET locale = 'cs' WHERE id = :id", ['id' => $player]);
        $this->entityManager->clear();

        $this->notify($player, NotificationType::PuzzleChangeRequestApproved);
        $read = $this->notify($player, NotificationType::PuzzleChangeRequestApproved);
        $this->database->executeStatement('UPDATE notification SET read_at = ' . TestClock::SQL_NOW . ' WHERE id = :id', ['id' => $read->id->toString()]);
        $last = $this->notify($player, NotificationType::PuzzleChangeRequestRejected);

        $this->async->reset();
        self::getContainer()->get(PushCatalogueDecisionsHandler::class)(new PushCatalogueDecisions($player, $last->id->toString()));

        $pushes = $this->queuedPushes();
        self::assertCount(1, $pushes);
        self::assertSame('2 tvoje návrhy byly posouzeny', $pushes[0]->message->body);
    }

    public function testACategoryTurnedOffStaysQuiet(): void
    {
        $this->registerDevice(PlayerFixture::PLAYER_REGULAR);
        $this->messageBus->dispatch(new EditPushSettings(PlayerFixture::PLAYER_REGULAR, ['catalogue' => false]));

        $this->pushFor($this->notify(PlayerFixture::PLAYER_REGULAR, NotificationType::ModeratorRoleGranted));

        self::assertSame([], $this->queuedPushes());
    }

    public function testAnAlreadyReadNotificationIsNotPushed(): void
    {
        $this->registerDevice(PlayerFixture::PLAYER_REGULAR);
        $notification = $this->notify(PlayerFixture::PLAYER_REGULAR, NotificationType::ModeratorRoleGranted);
        $this->database->executeStatement('UPDATE notification SET read_at = ' . TestClock::SQL_NOW . ' WHERE id = :id', ['id' => $notification->id->toString()]);

        $this->pushFor($notification);

        self::assertSame([], $this->queuedPushes());
    }

    public function testANotificationNamingABlockedPlayerIsNotPushed(): void
    {
        // CONVERSATION_PENDING: PLAYER_WITH_STRIPE asks PLAYER_REGULAR
        $this->registerDevice(PlayerFixture::PLAYER_REGULAR);
        $conversation = $this->entityManager->find(Conversation::class, ConversationFixture::CONVERSATION_PENDING);
        self::assertNotNull($conversation);

        $notification = $this->notifyAbout(PlayerFixture::PLAYER_REGULAR, NotificationType::NewConversationRequest, targetConversation: $conversation);
        $this->pushFor($notification);
        $pushes = $this->queuedPushes();
        self::assertCount(1, $pushes, 'without a block it is pushed');
        self::assertStringContainsString('sent you a', $pushes[0]->message->body);

        $this->block(PlayerFixture::PLAYER_REGULAR, PlayerFixture::PLAYER_WITH_STRIPE);
        $this->pushFor($notification);
        self::assertSame([], $this->queuedPushes());
    }

    public function testAPrivatePlayerIsNotNamedInThePush(): void
    {
        // A followed private player's time (TIME_44 is PLAYER_PRIVATE's): the bell masks the name without a viewer, so
        // does the push
        $this->registerDevice(PlayerFixture::PLAYER_ADMIN);
        $this->messageBus->dispatch(new EditPushSettings(PlayerFixture::PLAYER_ADMIN, ['followed' => true]));
        $time = $this->entityManager->find(PuzzleSolvingTime::class, PuzzleSolvingTimeFixture::TIME_44);
        self::assertNotNull($time);

        $this->pushFor($this->notifyAbout(PlayerFixture::PLAYER_ADMIN, NotificationType::SubscribedPlayerAddedTime, targetSolvingTime: $time));

        $pushes = $this->queuedPushes();
        self::assertCount(1, $pushes);
        self::assertStringStartsWith('A puzzler added a time', $pushes[0]->message->body);
    }

    public function testAFollowedPlayersTimeIsPushedOnlyToWhoTurnedItOn(): void
    {
        $this->registerDevice(PlayerFixture::PLAYER_ADMIN);
        // Another phone (a token moving to another installation would leave its old row)
        $this->registerDevice(PlayerFixture::PLAYER_WITH_STRIPE, PushPlatform::Android, 'install-0002');
        $handler = self::getContainer()->get(PushFollowedPlayerTimeHandler::class);
        $followers = [PlayerFixture::PLAYER_ADMIN, PlayerFixture::PLAYER_WITH_STRIPE];

        // Off by default
        $handler(new PushFollowedPlayerTime(Uuid::fromString(PuzzleSolvingTimeFixture::TIME_01), $followers));
        self::assertSame([], $this->queuedPushes());

        $this->messageBus->dispatch(new EditPushSettings(PlayerFixture::PLAYER_ADMIN, ['followed' => true]));
        $this->async->reset();
        $handler(new PushFollowedPlayerTime(Uuid::fromString(PuzzleSolvingTimeFixture::TIME_01), $followers));

        $pushes = $this->queuedPushes();
        self::assertCount(1, $pushes, 'only the follower who turned it on');
        self::assertSame(PushCategory::Followed, $pushes[0]->message->category);
        self::assertStringStartsWith(PlayerFixture::PLAYER_REGULAR_NAME . ' added a time', $pushes[0]->message->body);
        self::assertSame('followed-times', $pushes[0]->message->threadId);
        self::assertStringStartsWith('/en/notifications/times?pushed=', $pushes[0]->message->path);

        // A time of a pair they are part of: the same words, but its row is in the bell itself
        $this->database->executeStatement(
            "UPDATE puzzle_solving_time SET team = json_build_object('team_id', NULL, 'puzzlers', json_build_array(json_build_object('player_id', CAST(:one AS TEXT), 'player_name', NULL), json_build_object('player_id', CAST(:other AS TEXT), 'player_name', NULL))) WHERE id = :time",
            ['one' => PlayerFixture::PLAYER_REGULAR, 'other' => PlayerFixture::PLAYER_ADMIN, 'time' => PuzzleSolvingTimeFixture::TIME_01],
        );
        $this->entityManager->clear();
        $this->async->reset();
        $handler(new PushFollowedPlayerTime(Uuid::fromString(PuzzleSolvingTimeFixture::TIME_01), $followers));
        $pushes = $this->queuedPushes();
        self::assertCount(1, $pushes);
        self::assertStringStartsWith(PlayerFixture::PLAYER_REGULAR_NAME . ' added a time', $pushes[0]->message->body);
        self::assertStringStartsWith('/en/notifications?pushed=', $pushes[0]->message->path);

        // A private tracker is not named
        $this->async->reset();
        $handler(new PushFollowedPlayerTime(Uuid::fromString(PuzzleSolvingTimeFixture::TIME_44), [PlayerFixture::PLAYER_ADMIN]));
        $pushes = $this->queuedPushes();
        self::assertCount(1, $pushes);
        self::assertStringStartsWith('A puzzler added a time', $pushes[0]->message->body);
    }

    public function testANewPasswordRemovesAllThePlayersPhones(): void
    {
        $this->registerDevice(PlayerFixture::PLAYER_REGULAR);
        $this->registerDevice(PlayerFixture::PLAYER_REGULAR, PushPlatform::Android, 'install-0002');
        $this->messageBus->dispatch(new RegisterPushDevice(PlayerFixture::PLAYER_ADMIN, 'install-0003', PushPlatform::Ios, str_repeat('e', 64), PushEnvironment::Sandbox, '1.1.0'));

        self::getContainer()->get(\SpeedPuzzling\Web\Services\Push\PushDeviceRevocation::class)->forgetAllPhonesOf(PlayerFixture::PLAYER_REGULAR_USER_ID);
        $this->entityManager->flush();

        self::assertSame(
            [PlayerFixture::PLAYER_ADMIN],
            $this->database->fetchFirstColumn('SELECT player_id FROM push_device'),
        );
    }

    public function testAChatMessageIsPushedToTheOtherSideOnly(): void
    {
        // CONVERSATION_ACCEPTED: REGULAR (initiator) -> ADMIN (recipient)
        $this->registerDevice(PlayerFixture::PLAYER_ADMIN, PushPlatform::Android);
        $this->registerDevice(PlayerFixture::PLAYER_REGULAR, installation: 'install-0002');

        $this->sendChatMessage(PlayerFixture::PLAYER_REGULAR, 'Hello, do you still have the 1000 pieces Ravensburger?');

        $pushes = $this->queuedPushes();
        self::assertCount(1, $pushes);
        self::assertSame(PushCategory::Messages, $pushes[0]->message->category);
        self::assertSame(PlayerFixture::PLAYER_REGULAR_NAME, $pushes[0]->message->title);
        self::assertSame('Hello, do you still have the 1000 pieces Ravensburger?', $pushes[0]->message->body);
        self::assertSame('conversation-' . ConversationFixture::CONVERSATION_ACCEPTED, $pushes[0]->message->threadId);
        self::assertMatchesRegularExpression('~/messages/' . ConversationFixture::CONVERSATION_ACCEPTED . '\?pushed=[0-9a-f-]{36}$~', $pushes[0]->message->path);
        self::assertSame('community', $pushes[0]->message->tab());
    }

    public function testAChatMessageFromABlockedPlayerIsNotPushed(): void
    {
        $this->registerDevice(PlayerFixture::PLAYER_ADMIN);
        $this->database->insert('user_block', [
            'id' => Uuid::uuid7()->toString(),
            'blocker_id' => PlayerFixture::PLAYER_ADMIN,
            'blocked_id' => PlayerFixture::PLAYER_REGULAR,
            'blocked_at' => '2026-10-01 10:00:00',
            'source' => 'self',
        ]);

        $this->sendChatMessage(PlayerFixture::PLAYER_REGULAR, 'Hi');

        self::assertSame([], $this->queuedPushes());
    }

    public function testAChatMessageFromAPlayerWithoutANameIsTitledWithTheirCode(): void
    {
        // The conversation page shows a player without a name by their code - so does the push ("#PLAYER1", not "A puzzler")
        $this->registerDevice(PlayerFixture::PLAYER_ADMIN);
        $this->changePlayer(PlayerFixture::PLAYER_REGULAR, ['name' => null]);

        $this->sendChatMessage(PlayerFixture::PLAYER_REGULAR, 'Hi');

        $pushes = $this->queuedPushes();
        self::assertCount(1, $pushes);
        self::assertSame('#' . strtoupper($this->player(PlayerFixture::PLAYER_REGULAR)->code), $pushes[0]->message->title);
        self::assertSame('Hi', $pushes[0]->message->body);
    }

    public function testAChatMessageFromAPrivatePlayerNamesThemLikeTheConversationDoes(): void
    {
        // The chat never masks a private player (the conversation page shows their name, else their code): the push
        // never says more than that page
        $this->registerDevice(PlayerFixture::PLAYER_ADMIN);
        $this->changePlayer(PlayerFixture::PLAYER_REGULAR, ['is_private' => true]);

        $this->sendChatMessage(PlayerFixture::PLAYER_REGULAR, 'Hi');
        $pushes = $this->queuedPushes();
        self::assertCount(1, $pushes);
        self::assertSame(PlayerFixture::PLAYER_REGULAR_NAME, $pushes[0]->message->title);

        $this->changePlayer(PlayerFixture::PLAYER_REGULAR, ['name' => null]);
        $this->sendChatMessage(PlayerFixture::PLAYER_REGULAR, 'Hi again');
        $pushes = $this->queuedPushes();
        self::assertCount(1, $pushes);
        self::assertSame('#' . strtoupper($this->player(PlayerFixture::PLAYER_REGULAR)->code), $pushes[0]->message->title);
    }

    public function testAFollowedPlayerWithoutANameIsNamedByTheirCode(): void
    {
        // TIME_01 is PLAYER_REGULAR's (public)
        $this->registerDevice(PlayerFixture::PLAYER_ADMIN);
        $this->messageBus->dispatch(new EditPushSettings(PlayerFixture::PLAYER_ADMIN, ['followed' => true]));
        $this->changePlayer(PlayerFixture::PLAYER_REGULAR, ['name' => null]);
        $this->async->reset();

        self::getContainer()->get(PushFollowedPlayerTimeHandler::class)(new PushFollowedPlayerTime(Uuid::fromString(PuzzleSolvingTimeFixture::TIME_01), [PlayerFixture::PLAYER_ADMIN]));

        $pushes = $this->queuedPushes();
        self::assertCount(1, $pushes);
        self::assertStringStartsWith('#' . strtoupper($this->player(PlayerFixture::PLAYER_REGULAR)->code) . ' added a time', $pushes[0]->message->body);
    }

    public function testANotificationAboutAPlayerWithoutANameNamesThemLikeTheBellRow(): void
    {
        // CONVERSATION_PENDING: PLAYER_WITH_STRIPE asks PLAYER_REGULAR. The bell row's read model falls back to the code,
        // so the push never says "A puzzler" about a public player without a name
        $this->registerDevice(PlayerFixture::PLAYER_REGULAR);
        $this->changePlayer(PlayerFixture::PLAYER_WITH_STRIPE, ['name' => null]);
        $conversation = $this->entityManager->find(Conversation::class, ConversationFixture::CONVERSATION_PENDING);
        self::assertNotNull($conversation);

        $this->pushFor($this->notifyAbout(PlayerFixture::PLAYER_REGULAR, NotificationType::NewConversationRequest, targetConversation: $conversation));

        $pushes = $this->queuedPushes();
        self::assertCount(1, $pushes);
        self::assertStringContainsStringIgnoringCase($this->player(PlayerFixture::PLAYER_WITH_STRIPE)->code, $pushes[0]->message->body);
        self::assertStringNotContainsString('A puzzler', $pushes[0]->message->body);
    }

    public function testABurstIsCutAtThePlayersLimit(): void
    {
        $limiter = new RateLimiterFactory(['id' => 'push_test', 'policy' => 'sliding_window', 'limit' => 2, 'interval' => '10 minutes'], new InMemoryStorage());
        $fanOut = new PushFanOut(
            $this->messageBus,
            $limiter,
            self::getContainer()->get(SentPushRepository::class),
            self::getContainer()->get(PlayerRepository::class),
            self::getContainer()->get(ClockInterface::class),
            new NullLogger(),
        );
        $message = new PushMessage(PushCategory::Messages, 'Title', 'Body', '/en/notifications', 'thread');

        for ($i = 0; $i < 5; $i++) {
            $fanOut->send(PlayerFixture::PLAYER_REGULAR, ['device-a', 'device-b'], $message);
        }

        // Two pushes, each to both phones - and only those two are written down
        self::assertCount(4, $this->queuedPushes());
        $this->entityManager->flush();
        self::assertEquals(2, $this->database->fetchOne('SELECT COUNT(*) FROM sent_push WHERE player_id = :id', ['id' => PlayerFixture::PLAYER_REGULAR]));
    }

    public function testAPushThatGoesOutIsWrittenDownAndItsPathCarriesItsId(): void
    {
        $this->registerDevice(PlayerFixture::PLAYER_REGULAR);
        $this->registerDevice(PlayerFixture::PLAYER_REGULAR, PushPlatform::Android, 'install-0002');
        $notification = $this->notify(PlayerFixture::PLAYER_REGULAR, NotificationType::ModeratorInvitationReceived);
        $this->pushFor($notification);
        $this->entityManager->flush();

        $pushes = $this->queuedPushes();
        self::assertCount(2, $pushes);
        self::assertSame($pushes[0]->message->path, $pushes[1]->message->path, 'one row per push, not per phone');

        /** @var list<array{id: string, category: string, notification_type: null|string, notification_id: null|string, devices: int, opened_at: null|string}> $rows */
        $rows = $this->database->fetchAllAssociative('SELECT id, category, notification_type, notification_id, devices, opened_at FROM sent_push WHERE player_id = :id', ['id' => PlayerFixture::PLAYER_REGULAR]);
        self::assertCount(1, $rows);
        self::assertSame('catalogue', $rows[0]['category']);
        self::assertSame(NotificationType::ModeratorInvitationReceived->value, $rows[0]['notification_type']);
        self::assertSame($notification->id->toString(), $rows[0]['notification_id']);
        self::assertSame(2, $rows[0]['devices']);
        self::assertNull($rows[0]['opened_at']);
        self::assertSame('/en/moderator-guide?pushed=' . $rows[0]['id'], $pushes[0]->message->path);
    }

    public function testAChatPushIsWrittenDownWithoutANotification(): void
    {
        $this->registerDevice(PlayerFixture::PLAYER_ADMIN, PushPlatform::Android);
        $this->sendChatMessage(PlayerFixture::PLAYER_REGULAR, 'Is it still available?');
        $this->entityManager->flush();

        $row = $this->database->fetchAssociative('SELECT * FROM sent_push WHERE player_id = :id', ['id' => PlayerFixture::PLAYER_ADMIN]);
        self::assertIsArray($row);
        self::assertSame('messages', $row['category']);
        self::assertNull($row['notification_type']);
        self::assertNull($row['notification_id']);
    }

    public function testTheOpenMarkerGoesBeforeTheFragmentAndAfterAnyQuery(): void
    {
        $id = '018d0009-0000-0000-0000-0000000000a1';
        $marked = static fn (string $path): string => (new PushMessage(PushCategory::Events, 'T', 'B', $path, 't'))->withOpenMarker($id)->path;

        self::assertSame('/en/notifications?pushed=' . $id, $marked('/en/notifications'));
        self::assertSame('/en/sheet/1?tab=people&filter=asks&pushed=' . $id, $marked('/en/sheet/1?tab=people&filter=asks'));
        self::assertSame('/en/profile?pushed=' . $id . '#hidden-results', $marked('/en/profile#hidden-results'));
    }

    public function testApnsGetsASignedAlertForTheSandbox(): void
    {
        $deviceId = $this->registerDevice(PlayerFixture::PLAYER_REGULAR);

        $this->deliver($deviceId);

        $requests = PushHttpMock::requests();
        self::assertCount(1, $requests);
        self::assertSame('https://api.sandbox.push.apple.com/3/device/' . self::IOS_TOKEN, $requests[0]['url']);
        $headers = implode("\n", $requests[0]['headers']);
        self::assertStringContainsStringIgnoringCase('apns-topic: com.myspeedpuzzling.app', $headers);
        self::assertStringContainsStringIgnoringCase('apns-push-type: alert', $headers);
        self::assertStringContainsStringIgnoringCase('apns-collapse-id: notification-1', $headers);

        preg_match('/authorization: bearer (\S+)/i', $headers, $matches);
        $credentials = PushHttpMock::credentials();
        $publicKey = openssl_pkey_get_details(openssl_pkey_get_private($credentials->apnsPrivateKey) ?: throw new \RuntimeException());
        self::assertIsArray($publicKey);
        self::assertIsString($publicKey['key']);
        $claims = JWT::decode($matches[1] ?? '', new Key($publicKey['key'], 'ES256'));
        self::assertSame('TESTTEAM12', $claims->iss);

        self::assertSame([
            'aps' => ['alert' => ['title' => 'Messages', 'body' => 'Hi there'], 'sound' => 'default', 'thread-id' => 'notification-1'],
            'path' => '/en/notifications',
            'tab' => 'community',
            'category' => 'messages',
        ], json_decode($requests[0]['body'], true));
    }

    public function testADeadApnsTokenRemovesTheDevice(): void
    {
        $deviceId = $this->registerDevice(PlayerFixture::PLAYER_REGULAR);
        PushHttpMock::queue(410, (string) json_encode(['reason' => 'Unregistered']));

        $this->deliver($deviceId);

        self::assertFalse($this->database->fetchOne('SELECT 1 FROM push_device WHERE id = :id', ['id' => $deviceId]));
    }

    public function testFcmGetsAMessageForTheCategorysChannelAndAnUnregisteredTokenGoes(): void
    {
        $deviceId = $this->registerDevice(PlayerFixture::PLAYER_REGULAR, PushPlatform::Android);

        $this->deliver($deviceId);

        $requests = PushHttpMock::requests();
        self::assertCount(1, $requests);
        self::assertSame('https://fcm.googleapis.com/v1/projects/msp-test-project/messages:send', $requests[0]['url']);
        self::assertStringContainsStringIgnoringCase('authorization: Bearer test-access-token', implode("\n", $requests[0]['headers']));
        /** @var array{message: array{token: string, android: array{notification: array{channel_id: string}}, data: array<string, string>}} $body */
        $body = json_decode($requests[0]['body'], true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(self::FCM_TOKEN, $body['message']['token']);
        self::assertSame('messages', $body['message']['android']['notification']['channel_id']);
        self::assertSame(['path' => '/en/notifications', 'tab' => 'community', 'category' => 'messages', 'thread' => 'notification-1'], $body['message']['data']);

        PushHttpMock::queue(404, (string) json_encode(['error' => ['status' => 'NOT_FOUND', 'details' => [['errorCode' => 'UNREGISTERED']]]]));
        $this->deliver($deviceId);

        self::assertFalse($this->database->fetchOne('SELECT 1 FROM push_device WHERE id = :id', ['id' => $deviceId]));
    }

    public function testAConfigurationErrorNeverRemovesDevices(): void
    {
        $iosDevice = $this->registerDevice(PlayerFixture::PLAYER_REGULAR);
        $androidDevice = $this->registerDevice(PlayerFixture::PLAYER_ADMIN, PushPlatform::Android, 'install-0002');

        // A wrong APNS_TOPIC: every device would answer this
        PushHttpMock::queue(400, (string) json_encode(['reason' => 'DeviceTokenNotForTopic']));
        $this->deliver($iosDevice);
        // A bad message field is INVALID_ARGUMENT too
        PushHttpMock::queue(400, (string) json_encode(['error' => ['status' => 'INVALID_ARGUMENT', 'message' => 'Invalid value at \'message.android.ttl\'']]));
        $this->deliver($androidDevice);

        self::assertNotFalse($this->database->fetchOne('SELECT 1 FROM push_device WHERE id = :id', ['id' => $iosDevice]));
        self::assertNotFalse($this->database->fetchOne('SELECT 1 FROM push_device WHERE id = :id', ['id' => $androidDevice]));

        // ... but Google naming the token is a dead token
        PushHttpMock::queue(400, (string) json_encode(['error' => ['status' => 'INVALID_ARGUMENT', 'message' => 'The registration token is not a valid FCM registration token']]));
        $this->deliver($androidDevice);
        self::assertFalse($this->database->fetchOne('SELECT 1 FROM push_device WHERE id = :id', ['id' => $androidDevice]));
    }

    public function testABusyProviderIsTriedAgainButNeverAnHourLate(): void
    {
        $deviceId = $this->registerDevice(PlayerFixture::PLAYER_REGULAR);
        PushHttpMock::queue(503, (string) json_encode(['reason' => 'ServiceUnavailable']));

        try {
            $this->deliver($deviceId);
            self::fail('A busy APNs must be tried again');
        } catch (RecoverableMessageHandlingException) {
        }

        PushHttpMock::reset();
        $this->deliver($deviceId, self::getContainer()->get(ClockInterface::class)->now()->modify('-61 minutes'));
        self::assertSame([], PushHttpMock::requests());
        self::assertNotFalse($this->database->fetchOne('SELECT 1 FROM push_device WHERE id = :id', ['id' => $deviceId]));
    }

    /**
     * Told at five to ten in the evening, the phone is switched on in the night (docs/features/quiet-notices.md)
     */
    public function testAQuietNoticeRingsNobodyAtNight(): void
    {
        $clock = self::getContainer()->get(ClockInterface::class);
        // From noon to 20:55 UTC
        $clock->sleep(8 * 3600 + 55 * 60);
        // 21:55 in London, summer time
        $this->database->executeStatement("UPDATE player SET timezone = 'Europe/London' WHERE id = ?", [PlayerFixture::PLAYER_REGULAR]);
        $deviceId = $this->registerDevice(PlayerFixture::PLAYER_REGULAR);
        $expiry = static fn (): string => (string) preg_replace('/^.*apns-expiration: (\d+).*$/is', '$1', implode("\n", PushHttpMock::requests()[0]['headers']));

        foreach (QuietNotice::cases() as $notice) {
            PushHttpMock::reset();
            $this->deliver($deviceId, category: $notice->push());
            self::assertSame((string) new DateTimeImmutable('2026-10-14 21:00:00 UTC')->getTimestamp(), $expiry(), $notice->value);
        }

        // Others wait as long as ever
        PushHttpMock::reset();
        $this->deliver($deviceId);
        self::assertSame((string) new DateTimeImmutable('2026-10-14 21:55:00 UTC')->getTimestamp(), $expiry());

        // A worker that comes to it later than that
        PushHttpMock::reset();
        $toldAt = $clock->now();
        $clock->sleep(600);
        $this->deliver($deviceId, $toldAt, PushCategory::WishlistOffers);
        self::assertSame([], PushHttpMock::requests());
    }

    public function testTheApnsPayloadCarriesTheTapTarget(): void
    {
        $payload = ApnsClient::payload(new PushMessage(PushCategory::Catalogue, 'T', 'B', '/en/puzzle/abc', 'notification-x'));

        self::assertSame('/en/puzzle/abc', $payload['path']);
        self::assertSame('puzzles', $payload['tab']);
    }

    public function testEveryNotificationTypeHasACategory(): void
    {
        foreach (NotificationType::cases() as $type) {
            $category = PushCategory::ofNotificationType($type);
            // Off by default: followed players' times (99.7 % of all), "someone was faster than you" (D-faster-push), and what
            // comes only after a yes (docs/features/quiet-notices.md)
            $offByDefault = in_array($type, [NotificationType::SubscribedPlayerAddedTime, NotificationType::TimeAddedWithYou, NotificationType::FasterThanYou, NotificationType::WishlistOffers, NotificationType::MonthReady, NotificationType::YearAgo], true);
            self::assertSame($offByDefault, $category->enabledByDefault() === false, $type->value);
        }
    }

    private function deliver(string $deviceId, null|DateTimeImmutable $createdAt = null, PushCategory $category = PushCategory::Messages): void
    {
        self::getContainer()->get(DeliverPushHandler::class)(new DeliverPush(
            $deviceId,
            new PushMessage($category, 'Messages', 'Hi there', '/en/notifications', 'notification-1'),
            $createdAt ?? self::getContainer()->get(ClockInterface::class)->now(),
        ));
    }

    /**
     * @param array<string, null|bool|string> $columns
     */
    private function changePlayer(string $playerId, array $columns): void
    {
        $this->database->update('player', $columns, ['id' => $playerId], array_map(static fn (mixed $value): string => is_bool($value) ? 'boolean' : 'string', $columns));
        // The handlers load the player again, as the worker does
        $this->entityManager->clear();
    }

    private function player(string $playerId): Player
    {
        $player = $this->entityManager->find(Player::class, $playerId);
        self::assertNotNull($player);

        return $player;
    }

    private function sendChatMessage(string $senderId, string $content): ChatMessage
    {
        $conversation = $this->entityManager->find(Conversation::class, ConversationFixture::CONVERSATION_ACCEPTED);
        self::assertNotNull($conversation);

        $message = new ChatMessage(
            id: Uuid::uuid7(),
            conversation: $conversation,
            sender: $this->player($senderId),
            content: $content,
            sentAt: self::getContainer()->get(ClockInterface::class)->now(),
        );
        $this->entityManager->persist($message);
        $this->entityManager->flush();

        $this->async->reset();
        self::getContainer()->get(PushOnChatMessageSent::class)(new ChatMessageSent($message->id, $conversation->id, $senderId));

        return $message;
    }
}
