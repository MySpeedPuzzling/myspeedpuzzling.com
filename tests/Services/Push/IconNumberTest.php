<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\Push;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\ChatMessage;
use SpeedPuzzling\Web\Entity\Conversation;
use SpeedPuzzling\Web\Entity\Notification;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Entity\PushDevice;
use SpeedPuzzling\Web\Entity\PuzzleSolvingTime;
use SpeedPuzzling\Web\Message\DeliverPush;
use SpeedPuzzling\Web\MessageHandler\DeliverPushHandler;
use SpeedPuzzling\Web\Services\Push\IconNumber;
use SpeedPuzzling\Web\Tests\DataFixtures\ConversationFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleSolvingTimeFixture;
use SpeedPuzzling\Web\Tests\TestDouble\PushHttpMock;
use SpeedPuzzling\Web\Value\NotificationType;
use SpeedPuzzling\Web\Value\PushCategory;
use SpeedPuzzling\Web\Value\PushEnvironment;
use SpeedPuzzling\Web\Value\PushMessage;
use SpeedPuzzling\Web\Value\PushPlatform;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The number on the iPhone's icon (docs/features/mobile-apps/push-notifications.md "The number on the icon"). What a push
 * without one looks like is pinned byte by byte in PushNotificationsHandlersTest (a phone with 1.1.0).
 */
final class IconNumberTest extends KernelTestCase
{
    private const string IOS_TOKEN = '00aa11bb22cc33dd44ee55ff66778899aabbccddeeff00112233445566778899';

    private Connection $database;
    private EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->database = self::getContainer()->get(Connection::class);
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        PushHttpMock::reset();
    }

    #[DataProvider('provideVersions')]
    public function testOnlyAnAppThatCanTakeTheNumberAwayGetsOne(string $appVersion, bool $gets): void
    {
        self::assertSame($gets, IconNumber::isTakenAwayBy($appVersion));
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function provideVersions(): iterable
    {
        foreach (['1.4.0', '1.4.1', '1.10.0', '1.10', '2.0', '10.0.0'] as $version) {
            yield $version => [$version, true];
        }

        // The last ones are no version we know (our apps always send three parts): better no number than one that stays
        foreach (['1.0.0', '1.1.0', '1.3.1', '1.3.10', '0.9', '1.4', '', '0', '2', 'dev', 'v1.5.0', '1.4.0-beta', '1.5.0+7', "1.5.0\n", '1.5.0.'] as $version) {
            yield 'not ' . json_encode($version) => [$version, false];
        }
    }

    public function testTheNumberIsTheBarsTwoCountsAtTheMomentOfSending(): void
    {
        $deviceId = $this->device('1.4.0');
        $this->readEverything();

        self::assertSame(0, $this->numberSentTo($deviceId), 'all read: the number goes away');

        $this->message(PlayerFixture::PLAYER_REGULAR);
        self::assertSame(1, $this->numberSentTo($deviceId), 'the message the push is about');

        $this->notification(NotificationType::ModeratorInvitationReceived);
        self::assertSame(2, $this->numberSentTo($deviceId), 'and news about the player');

        // Conversations with something unread, as in the bar - not single messages
        $this->message(PlayerFixture::PLAYER_REGULAR);
        self::assertSame(2, $this->numberSentTo($deviceId));

        // A time of somebody one follows is the bell's dot, never a number
        $this->notification(NotificationType::SubscribedPlayerAddedTime, PuzzleSolvingTimeFixture::TIME_01);
        self::assertSame(2, $this->numberSentTo($deviceId));

        $this->database->insert('user_block', [
            'id' => Uuid::uuid7()->toString(),
            'blocker_id' => PlayerFixture::PLAYER_ADMIN,
            'blocked_id' => PlayerFixture::PLAYER_REGULAR,
            'blocked_at' => '2026-10-01 10:00:00',
            'source' => 'self',
        ]);
        self::assertSame(1, $this->numberSentTo($deviceId), 'a blocked player\'s message is not counted');
    }

    public function testOlderAppsAndAndroidGetNoNumber(): void
    {
        $older = $this->device('1.3.1');
        $android = $this->device('1.4.0', PushPlatform::Android);
        $this->message(PlayerFixture::PLAYER_REGULAR);

        self::assertNull($this->numberSentTo($older));

        PushHttpMock::reset();
        $this->deliver($android);
        self::assertStringNotContainsString('badge', PushHttpMock::requests()[0]['body']);
        self::assertStringNotContainsString('notification_count', PushHttpMock::requests()[0]['body']);
    }

    private function device(string $appVersion, PushPlatform $platform = PushPlatform::Ios): string
    {
        $now = self::getContainer()->get(ClockInterface::class)->now();
        $device = new PushDevice(
            id: Uuid::uuid7(),
            player: $this->player(PlayerFixture::PLAYER_ADMIN),
            installationId: 'install-' . $platform->value . '-' . $appVersion,
            platform: $platform,
            token: $platform === PushPlatform::Ios ? self::IOS_TOKEN : 'fcm-token-of-this-test-only-0123456789',
            environment: PushEnvironment::Production,
            appVersion: $appVersion,
            createdAt: $now,
            lastSeenAt: $now,
        );
        $this->entityManager->persist($device);
        $this->entityManager->flush();

        return $device->id->toString();
    }

    private function deliver(string $deviceId): void
    {
        self::getContainer()->get(DeliverPushHandler::class)(new DeliverPush(
            $deviceId,
            new PushMessage(PushCategory::Messages, 'Messages', 'Hi there', '/en/notifications', 'notification-1'),
            self::getContainer()->get(ClockInterface::class)->now(),
        ));
    }

    private function numberSentTo(string $deviceId): null|int
    {
        PushHttpMock::reset();
        $this->deliver($deviceId);

        self::assertCount(1, PushHttpMock::requests());
        /** @var array{aps: array{badge?: int}} $payload */
        $payload = json_decode(PushHttpMock::requests()[0]['body'], true, flags: JSON_THROW_ON_ERROR);

        return $payload['aps']['badge'] ?? null;
    }

    private function readEverything(): void
    {
        $this->database->executeStatement('UPDATE chat_message SET read_at = :now WHERE read_at IS NULL', ['now' => '2026-10-01 10:00:00']);
        $this->database->executeStatement('UPDATE notification SET read_at = :now WHERE read_at IS NULL', ['now' => '2026-10-01 10:00:00']);
        $this->database->executeStatement('DELETE FROM conversation WHERE status = :pending AND recipient_id = :player', ['pending' => 'pending', 'player' => PlayerFixture::PLAYER_ADMIN]);
    }

    private function message(string $senderId): void
    {
        $conversation = $this->entityManager->find(Conversation::class, ConversationFixture::CONVERSATION_ACCEPTED);
        self::assertNotNull($conversation);
        $this->entityManager->persist(new ChatMessage(
            id: Uuid::uuid7(),
            conversation: $conversation,
            sender: $this->player($senderId),
            content: 'Is it still available?',
            sentAt: self::getContainer()->get(ClockInterface::class)->now(),
        ));
        $this->entityManager->flush();
    }

    private function notification(NotificationType $type, null|string $solvingTimeId = null): void
    {
        $this->entityManager->persist(new Notification(
            id: Uuid::uuid7(),
            player: $this->player(PlayerFixture::PLAYER_ADMIN),
            type: $type,
            notifiedAt: self::getContainer()->get(ClockInterface::class)->now(),
            targetSolvingTime: $solvingTimeId !== null ? $this->entityManager->find(PuzzleSolvingTime::class, $solvingTimeId) : null,
        ));
        $this->entityManager->flush();
    }

    private function player(string $playerId): Player
    {
        $player = $this->entityManager->find(Player::class, $playerId);
        self::assertNotNull($player);

        return $player;
    }
}
