<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\UserAccount;
use SpeedPuzzling\Web\Message\RevokeRememberMeCookies;
use SpeedPuzzling\Web\Repository\UserAccountRepository;
use SpeedPuzzling\Web\Tests\TestClock;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

final class RevokeRememberMeCookiesHandlerTest extends KernelTestCase
{
    /**
     * Two sign-outs that overlap (two devices, a double tap) must both count, whatever copy of the account a request
     * loaded at its start: the increment happens in SQL, never as "loaded value + 1" written back.
     */
    public function testEverySignOutCountsEvenWithAStaleCopyOfTheAccountLoaded(): void
    {
        $container = self::getContainer();
        $userId = 'msp|revoke' . bin2hex(random_bytes(4));
        $entityManager = $container->get(EntityManagerInterface::class);
        $entityManager->persist(new UserAccount(Uuid::uuid7(), $userId, $userId . '@example.com', TestClock::now()));
        $entityManager->flush();

        // The copy a request loaded before either sign-out
        $loaded = $container->get(UserAccountRepository::class)->findByUserId($userId);
        self::assertNotNull($loaded);
        self::assertSame(0, $loaded->rememberMeGeneration);

        $bus = $container->get(MessageBusInterface::class);
        $bus->dispatch(new RevokeRememberMeCookies($userId));
        $bus->dispatch(new RevokeRememberMeCookies($userId));

        $generation = $container->get(Connection::class)->fetchOne(
            'SELECT remember_me_generation FROM user_account WHERE user_id = ?',
            [$userId],
        );
        self::assertIsNumeric($generation);
        self::assertSame(2, (int) $generation);
    }

    public function testAnAccountThatIsGoneIsNoError(): void
    {
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new RevokeRememberMeCookies('msp|nobody-' . bin2hex(random_bytes(4))));

        $this->expectNotToPerformAssertions();
    }
}
