<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

final class AffiliateDashboardControllerTest extends WebTestCase
{
    public function testAnonymousUserIsRedirectedToLogin(): void
    {
        $browser = self::createClient();
        $browser->request('GET', '/en/referral-program');

        $this->assertResponseRedirects();
    }

    public function testActiveAffiliateSeesFullDashboard(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', '/en/referral-program');

        $this->assertResponseIsSuccessful();
        // Should show referral link with clipboard controller
        $this->assertSelectorExists('[data-controller~="clipboard"]');

        // One card: both payouts of the fixtures, only one of them still to be paid
        self::assertCount(1, $crawler->filter('main .numbers'));
        self::assertSame(
            ['1', '1.20 EUR', '0.60 EUR'],
            $crawler->filter('main .numbers .numbers__value')->each(static fn(Crawler $value): string => $value->text()),
        );

        // Never a comma between the thousands, the decimal sign is the reader's
        $browser->getContainer()->get(Connection::class)->executeStatement('UPDATE affiliate_payout SET payout_amount_cents = payout_amount_cents + 123400');
        self::assertStringStartsWith('2469.20 EUR', $browser->request('GET', '/en/referral-program')->filter('[data-testid="referral-earned"]')->text());
        self::assertStringContainsString('2469,20 EUR', $browser->request('GET', '/de/referral-program')->filter('[data-testid="referral-earned"]')->text());

        // The clicks by day are printed in the player's zone, also in one ICU may not know yet
        $browser->getContainer()->get(Connection::class)->executeStatement("UPDATE player SET timezone = 'America/Coyhaique' WHERE id = :id", ['id' => PlayerFixture::PLAYER_REGULAR]);
        $browser->request('GET', '/en/referral-program');
        $this->assertResponseIsSuccessful();
    }

    public function testASuspendedAffiliateReadsItInsteadOfTheirLink(): void
    {
        $browser = self::createClient();
        $browser->getContainer()->get(Connection::class)->executeStatement(
            'UPDATE player SET referral_program_suspended = TRUE WHERE id = :id',
            ['id' => PlayerFixture::PLAYER_REGULAR],
        );
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', '/en/referral-program');

        self::assertSame(['referral-suspended'], $crawler->filter('main .notice')->extract(['data-testid']));
        self::assertCount(0, $crawler->filter('main [data-controller~="clipboard"]'));
    }

    public function testPendingAffiliateSeesWaitingMessage(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_FAVORITES);

        $browser->request('GET', '/en/referral-program');

        $this->assertResponseIsSuccessful();
    }

    public function testNonAffiliateSeesNotEnrolledPage(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        $browser->request('GET', '/en/referral-program');

        $this->assertResponseIsSuccessful();
    }

    public function testAffiliateSeesClicksPerDayAndOneDayByTheHour(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $browser->request('GET', '/en/referral-program');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('#clicks [data-controller="referral-clicks-chart"] canvas');
        $this->assertSelectorTextContains('#clicks', 'Last 30 days');

        $browser->request('GET', '/en/referral-program?day=2026-01-15');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('#clicks', 'All days');

        // Nonsense or a day in the future falls back to the days chart
        $browser->request('GET', '/en/referral-program?day=2026-02-31');
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('#clicks', 'Last 30 days');
        $browser->request('GET', '/en/referral-program?day=2999-01-01');
        $this->assertSelectorTextContains('#clicks', 'Last 30 days');
    }

    public function testOpeningTheLinkCountsAClickButTheAffiliatesOwnVisitDoesNot(): void
    {
        $browser = self::createClient();
        $browser->setServerParameter('HTTP_USER_AGENT', 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.1 Safari/605.1.15');
        $database = self::getContainer()->get(Connection::class);
        $count = static function () use ($database): int {
            /** @var int|string $clicks */
            $clicks = $database->fetchOne('SELECT COUNT(*) FROM referral_click WHERE affiliate_player_id = ?', [PlayerFixture::PLAYER_REGULAR]);

            return (int) $clicks;
        };

        $browser->request('GET', '/en/?ref=player1');
        $this->assertResponseRedirects();
        self::assertSame(1, $count());

        // Same device again (the cookie holds the code now) - not counted
        $browser->request('GET', '/en/?ref=player1');
        self::assertSame(1, $count());

        // The affiliate opening their own link on another device - not counted
        $browser->getCookieJar()->clear();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $browser->request('GET', '/en/?ref=player1');
        self::assertSame(1, $count());
    }
}
