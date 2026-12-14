<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\RecordPlayerActivity;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Value\ClientDevice;
use SpeedPuzzling\Web\Value\Platform;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

final class RecordPlayerActivityHandlerTest extends KernelTestCase
{
    private MessageBusInterface $messageBus;
    private Connection $connection;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->messageBus = self::getContainer()->get(MessageBusInterface::class);
        $this->connection = self::getContainer()->get(Connection::class);
    }

    public function testRecordsOneRowPerPlayerAndDayIdempotently(): void
    {
        $this->messageBus->dispatch(new RecordPlayerActivity(PlayerFixture::PLAYER_REGULAR_USER_ID));
        $this->messageBus->dispatch(new RecordPlayerActivity(PlayerFixture::PLAYER_REGULAR_USER_ID));

        self::assertSame(1, $this->countRowsFor(PlayerFixture::PLAYER_REGULAR));
    }

    public function testRecordsWebByDefaultAndTurnsOnEachFurtherPlatform(): void
    {
        $this->messageBus->dispatch(new RecordPlayerActivity(PlayerFixture::PLAYER_REGULAR_USER_ID));

        self::assertSame(['seen_web' => true, 'seen_ios' => false, 'seen_android' => false], $this->flagsFor(PlayerFixture::PLAYER_REGULAR));

        $this->messageBus->dispatch(new RecordPlayerActivity(PlayerFixture::PLAYER_REGULAR_USER_ID, Platform::Android));
        $this->messageBus->dispatch(new RecordPlayerActivity(PlayerFixture::PLAYER_REGULAR_USER_ID, Platform::Android));

        self::assertSame(1, $this->countRowsFor(PlayerFixture::PLAYER_REGULAR));
        self::assertSame(['seen_web' => true, 'seen_ios' => false, 'seen_android' => true], $this->flagsFor(PlayerFixture::PLAYER_REGULAR));
    }

    public function testAppOnlyDayIsNotCountedAsWeb(): void
    {
        $this->messageBus->dispatch(new RecordPlayerActivity(PlayerFixture::PLAYER_REGULAR_USER_ID, Platform::Ios));

        self::assertSame(['seen_web' => false, 'seen_ios' => true, 'seen_android' => false], $this->flagsFor(PlayerFixture::PLAYER_REGULAR));
    }

    public function testAWebDayKnowsWhatTheWebsiteWasOpenOn(): void
    {
        $this->messageBus->dispatch(new RecordPlayerActivity(PlayerFixture::PLAYER_REGULAR_USER_ID, Platform::Web, ClientDevice::WebIos));
        self::assertSame(['seen_web' => true, 'seen_web_ios' => true, 'seen_web_android' => false, 'seen_web_computer' => false], $this->webDevicesFor(PlayerFixture::PLAYER_REGULAR));

        $this->messageBus->dispatch(new RecordPlayerActivity(PlayerFixture::PLAYER_REGULAR_USER_ID, Platform::Web, ClientDevice::WebComputer));
        self::assertSame(['seen_web' => true, 'seen_web_ios' => true, 'seen_web_android' => false, 'seen_web_computer' => true], $this->webDevicesFor(PlayerFixture::PLAYER_REGULAR));

        // The app alone never says anything about the web
        $this->messageBus->dispatch(new RecordPlayerActivity(PlayerFixture::PLAYER_WITH_STRIPE_USER_ID, Platform::Ios, ClientDevice::IosApp));
        self::assertSame(['seen_web' => false, 'seen_web_ios' => false, 'seen_web_android' => false, 'seen_web_computer' => false], $this->webDevicesFor(PlayerFixture::PLAYER_WITH_STRIPE));
    }

    public function testTheFirstDayInAnAppIsKeptWithWhoThePlayerWasAndLaterOnesMoveTheVersion(): void
    {
        // Fixture players sign up at load time, "today" - this one is an old account
        $this->connection->update('player', ['registered_at' => '2026-01-01 00:00:00'], ['id' => PlayerFixture::PLAYER_WITH_STRIPE]);

        $this->messageBus->dispatch(new RecordPlayerActivity(PlayerFixture::PLAYER_WITH_STRIPE_USER_ID, Platform::Ios, ClientDevice::IosApp, '1.0.0 (1421)'));
        $first = $this->appRow(PlayerFixture::PLAYER_WITH_STRIPE);

        self::assertSame('ios', $first['platform']);
        self::assertSame('paid', $first['started_as']);
        self::assertSame('1.0.0 (1421)', $first['first_version']);

        $this->messageBus->dispatch(new RecordPlayerActivity(PlayerFixture::PLAYER_WITH_STRIPE_USER_ID, Platform::Ios, ClientDevice::IosApp, '1.1.0 (1500)'));
        $later = $this->appRow(PlayerFixture::PLAYER_WITH_STRIPE);

        self::assertSame('1.1.0 (1500)', $later['last_version']);
        self::assertSame('1.0.0 (1421)', $later['first_version']);
        self::assertSame($first['first_seen_at'], $later['first_seen_at']);

        // The web is no app
        $this->messageBus->dispatch(new RecordPlayerActivity(PlayerFixture::PLAYER_REGULAR_USER_ID));
        self::assertSame(1, $this->numberFrom('SELECT COUNT(*) FROM player_app'));
    }

    public function testAnAppDayFromBeforeTheTableExistedIsTheFirstDay(): void
    {
        $this->connection->insert('player_activity_day', [
            'id' => Uuid::uuid7()->toString(),
            'player_id' => PlayerFixture::PLAYER_REGULAR,
            'day' => '2026-01-02',
            'first_seen_at' => '2026-01-02 09:30:00+00',
            'seen_web' => 'false',
            'seen_android' => 'true',
        ]);

        $this->messageBus->dispatch(new RecordPlayerActivity(PlayerFixture::PLAYER_REGULAR_USER_ID, Platform::Android, ClientDevice::AndroidApp, '1.0.0 (1421)'));
        $row = $this->appRow(PlayerFixture::PLAYER_REGULAR);

        self::assertStringStartsWith('2026-01-02 09:30:00', (string) $row['first_seen_at']);
        self::assertNull($row['started_as']);
    }

    /**
     * @return array<string, mixed>
     */
    private function webDevicesFor(string $playerId): array
    {
        $row = $this->connection->fetchAssociative(
            'SELECT seen_web, seen_web_ios, seen_web_android, seen_web_computer FROM player_activity_day WHERE player_id = :id',
            ['id' => $playerId],
        );
        self::assertIsArray($row);

        return $row;
    }

    /**
     * @return array{platform: string, started_as: null|string, first_version: null|string, last_version: null|string, first_seen_at: string}
     */
    private function appRow(string $playerId): array
    {
        /** @var list<array{platform: string, started_as: null|string, first_version: null|string, last_version: null|string, first_seen_at: string}> $rows */
        $rows = $this->connection->fetchAllAssociative(
            'SELECT platform, started_as, first_version, last_version, first_seen_at FROM player_app WHERE player_id = :id',
            ['id' => $playerId],
        );
        self::assertCount(1, $rows);

        return $rows[0];
    }

    private function numberFrom(string $sql): int
    {
        /** @var int|string $count */
        $count = $this->connection->fetchOne($sql);

        return (int) $count;
    }

    public function testUnknownUserIdRecordsNothing(): void
    {
        $this->messageBus->dispatch(new RecordPlayerActivity('msp|does-not-exist'));

        /** @var int|string $count */
        $count = $this->connection->fetchOne('SELECT COUNT(*) FROM player_activity_day');

        self::assertSame(0, (int) $count);
    }

    private function countRowsFor(string $playerId): int
    {
        /** @var int|string $count */
        $count = $this->connection->fetchOne(
            'SELECT COUNT(*) FROM player_activity_day WHERE player_id = :id',
            ['id' => $playerId],
        );

        return (int) $count;
    }

    /**
     * @return array{seen_web: bool, seen_ios: bool, seen_android: bool}
     */
    private function flagsFor(string $playerId): array
    {
        /** @var false|array{seen_web: bool, seen_ios: bool, seen_android: bool} $row */
        $row = $this->connection->fetchAssociative(
            'SELECT seen_web, seen_ios, seen_android FROM player_activity_day WHERE player_id = :id',
            ['id' => $playerId],
        );

        self::assertNotFalse($row);

        return [
            'seen_web' => (bool) $row['seen_web'],
            'seen_ios' => (bool) $row['seen_ios'],
            'seen_android' => (bool) $row['seen_android'],
        ];
    }
}
