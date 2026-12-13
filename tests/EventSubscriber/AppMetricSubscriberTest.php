<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\EventSubscriber;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Entity\UserAccount;
use SpeedPuzzling\Web\Tests\TestClock;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The account is random per run: the once-a-day marker lives in Redis and is not rolled back (PlayerActivitySubscriberTest).
 */
final class AppMetricSubscriberTest extends WebTestCase
{
    private const string IOS_APP = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Mobile/15E148 MySpeedPuzzling iOS/1.0; Hotwire Native iOS; Turbo Native iOS; bridge-components: []';
    private const string IPHONE = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.0 Mobile/15E148 Safari/604.1';

    public function testEveryGuestHomeOpenedInAnAppCounts(): void
    {
        $browser = self::createClient();

        $browser->request('GET', '/native/en/welcome', server: ['HTTP_USER_AGENT' => self::IOS_APP]);
        self::assertResponseIsSuccessful();
        $browser->request('GET', '/native/en/welcome', server: ['HTTP_USER_AGENT' => self::IOS_APP]);
        // Where a sign-out lands, and a browser that found the address
        $browser->request('GET', '/native/en/signed-out', server: ['HTTP_USER_AGENT' => self::IOS_APP]);
        $browser->request('GET', '/native/en/welcome', server: ['HTTP_USER_AGENT' => self::IPHONE]);

        self::assertSame(['guest_open ios_app ' => 2], self::counts($browser));
    }

    public function testAPlayerOnTheMembershipPageCountsOnceADayPerDevice(): void
    {
        $browser = self::createClient();
        $browser->loginUser(self::seedAccount($browser), 'main');

        $browser->request('GET', '/en/membership', server: ['HTTP_USER_AGENT' => self::IPHONE]);
        self::assertResponseIsSuccessful();
        $browser->request('GET', '/en/membership', server: ['HTTP_USER_AGENT' => self::IPHONE]);
        $browser->request('GET', '/en/membership', server: ['HTTP_USER_AGENT' => self::IOS_APP]);
        self::assertResponseIsSuccessful();

        self::assertSame(['membership_page ios_app not_member' => 1, 'membership_page web_ios not_member' => 1], self::counts($browser));
    }

    private static function seedAccount(KernelBrowser $browser): UserAccount
    {
        $userId = 'msp|' . bin2hex(random_bytes(8));
        $userAccount = new UserAccount(Uuid::uuid7(), $userId, sprintf('app-metric+%s@example.com', bin2hex(random_bytes(4))), TestClock::now());

        $entityManager = $browser->getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist($userAccount);
        $entityManager->persist(new Player(Uuid::uuid7(), 'PAMS' . bin2hex(random_bytes(2)), $userId, null, TestClock::now()));
        $entityManager->flush();

        return $userAccount;
    }

    /**
     * @return array<string, int>
     */
    private static function counts(KernelBrowser $browser): array
    {
        /** @var array<string, int|string> $rows */
        $rows = $browser->getContainer()->get(Connection::class)->fetchAllKeyValue(
            "SELECT metric || ' ' || device || ' ' || segment, value FROM app_metric_day ORDER BY 1",
        );

        return array_map(intval(...), $rows);
    }
}
