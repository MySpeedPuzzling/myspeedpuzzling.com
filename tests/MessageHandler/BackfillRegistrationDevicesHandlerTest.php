<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Message\BackfillRegistrationDevices;
use SpeedPuzzling\Web\Message\RegisterUser;
use SpeedPuzzling\Web\Value\ClientDevice;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

final class BackfillRegistrationDevicesHandlerTest extends KernelTestCase
{
    public function testFillsOnlyPlayersWithoutADeviceFromTheirSignUp(): void
    {
        $bus = self::getContainer()->get(MessageBusInterface::class);
        $connection = self::getContainer()->get(Connection::class);

        $before = $this->register($bus, 'backfill.before@example.com', null);
        $known = $this->register($bus, 'backfill.known@example.com', ClientDevice::IosApp);
        $connection->executeStatement(
            "UPDATE auth_audit_log SET user_agent = 'Mozilla/5.0 (Linux; Android 10; K) Chrome/131.0.0.0 Mobile Safari/537.36' WHERE event_type = 'registration'",
        );

        self::assertSame(1, $this->backfill($bus));
        self::assertSame('web_android', $connection->fetchOne('SELECT registered_from FROM player WHERE user_id = :id', ['id' => $before]));
        self::assertSame('ios_app', $connection->fetchOne('SELECT registered_from FROM player WHERE user_id = :id', ['id' => $known]));
        self::assertSame(0, $this->backfill($bus));
    }

    private function register(MessageBusInterface $bus, string $email, null|ClientDevice $device): string
    {
        $userId = $bus->dispatch(new RegisterUser($email, 'a-properly-long-passphrase', 'en', device: $device))->last(HandledStamp::class)?->getResult();
        self::assertIsString($userId);

        return $userId;
    }

    private function backfill(MessageBusInterface $bus): mixed
    {
        return $bus->dispatch(new BackfillRegistrationDevices())->last(HandledStamp::class)?->getResult();
    }
}
