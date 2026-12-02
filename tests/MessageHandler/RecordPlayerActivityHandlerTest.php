<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Message\RecordPlayerActivity;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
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
