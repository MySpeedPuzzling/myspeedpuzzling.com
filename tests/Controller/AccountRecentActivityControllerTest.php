<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use SpeedPuzzling\Web\Tests\TestClock;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Entity\UserAccount;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class AccountRecentActivityControllerTest extends WebTestCase
{
    public function testShowsOwnEventsFilteredToVisibleTypes(): void
    {
        $browser = self::createClient();
        $userAccount = $this->seedNativeAccount($browser);

        $connection = $browser->getContainer()->get(Connection::class);
        $this->insertEvent($connection, $userAccount, 'login_success', ipAddress: '203.0.113.77');
        $this->insertEvent($connection, $userAccount, 'password_changed', ipAddress: '203.0.113.78');
        // Not in the visible subset - must not render
        $this->insertEvent($connection, $userAccount, 'sign_in_link_requested', ipAddress: '203.0.113.79');

        // Another account's events must never leak into the page
        $otherAccount = $this->seedNativeAccount($browser);
        $this->insertEvent($connection, $otherAccount, 'login_success', ipAddress: '198.51.100.99');

        $browser->loginUser($userAccount, 'main');
        $crawler = $browser->request('GET', '/en/account/recent-activity');

        self::assertResponseIsSuccessful();

        $pageText = $crawler->text();
        self::assertStringContainsString('203.0.113.77', $pageText);
        self::assertStringContainsString('203.0.113.78', $pageText);
        self::assertStringNotContainsString('203.0.113.79', $pageText, 'Invisible event types must be filtered out');
        self::assertStringNotContainsString('198.51.100.99', $pageText, 'Other accounts events must not leak');
        self::assertStringContainsString('Chrome on Windows', $pageText);

        // What happened: rows on a phone, a table on a computer - the same events in both
        $rows = $crawler->filter('[data-testid="activity-rows"] > li');
        self::assertCount(2, $rows);
        self::assertCount(2, $crawler->filter('.small-table > tbody > tr'));
        self::assertStringContainsString('Chrome on Windows', $rows->first()->filter('.happened-more')->first()->text());
        self::assertCount(2, $crawler->filter('.small-table code.text-nowrap'), 'An IPv4 address never breaks before its last digit');
    }

    public function testAChangedAddressAndItsReturnAreThere(): void
    {
        $browser = self::createClient();
        $userAccount = $this->seedNativeAccount($browser);
        $connection = $browser->getContainer()->get(Connection::class);
        $this->insertEvent($connection, $userAccount, 'email_change_requested', ipAddress: '203.0.113.80');
        $this->insertEvent($connection, $userAccount, 'email_change_undone', ipAddress: '203.0.113.81');

        $browser->loginUser($userAccount, 'main');
        $rows = $browser->request('GET', '/en/account/recent-activity')->filter('[data-testid="activity-rows"]')->text();

        self::assertStringContainsString('E-mail address changed', $rows);
        self::assertStringContainsString('Previous e-mail address put back', $rows);
    }

    public function testEmptyStateRenders(): void
    {
        $browser = self::createClient();
        $userAccount = $this->seedNativeAccount($browser);

        $browser->loginUser($userAccount, 'main');
        $crawler = $browser->request('GET', '/en/account/recent-activity');

        self::assertResponseIsSuccessful();
        self::assertSame('Sign-ins to your account will be here', $crawler->filter('.nothing-here-words')->text());
    }

    public function testAnonymousVisitorCannotAccessThePage(): void
    {
        $browser = self::createClient();

        $browser->request('GET', '/en/account/recent-activity');

        self::assertResponseStatusCodeSame(302);
    }

    private function seedNativeAccount(KernelBrowser $browser): UserAccount
    {
        $email = sprintf('activity+%s@example.com', bin2hex(random_bytes(4)));
        $userId = 'msp|' . bin2hex(random_bytes(4));

        $userAccount = new UserAccount(Uuid::uuid7(), $userId, $email, TestClock::now());

        $entityManager = $browser->getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist($userAccount);
        $entityManager->persist(
            new Player(Uuid::uuid7(), 'ACRA' . bin2hex(random_bytes(2)), $userId, null, TestClock::now()),
        );
        $entityManager->flush();

        return $userAccount;
    }

    private function insertEvent(
        Connection $connection,
        UserAccount $userAccount,
        string $eventType,
        string $ipAddress,
    ): void {
        $connection->insert('auth_audit_log', [
            'id' => Uuid::uuid7()->toString(),
            'user_account_id' => $userAccount->id->toString(),
            'email' => $userAccount->email,
            'event_type' => $eventType,
            'ip_address' => $ipAddress,
            'user_agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0.0.0 Safari/537.36',
            'occurred_at' => TestClock::now()->format('Y-m-d H:i:sP'),
        ]);
    }
}
