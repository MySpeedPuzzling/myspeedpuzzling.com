<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\NativeAppPurchaseCanaryTest;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * A link to somebody (or a collection) that is not there leads to a list - and the page says why. That every flash has a
 * type the layout shows is FlashTypeCoverageTest.
 */
final class NotFoundFlashTest extends WebTestCase
{
    private const string NOBODY = '00000000-0000-0000-0000-000000000000';
    private const string PLAYER_NOT_FOUND = 'The player you tried to find is not registered with us!';

    public function testAGuestIsToldWhyTheyLandedOnAnotherPage(): void
    {
        $browser = self::createClient();

        // One address per landing page and text, each a first visit without a session - in a browser and in the apps
        $visits = [
            ['/en/puzzle-library/' . self::NOBODY, '/en/msp-rating', self::PLAYER_NOT_FOUND, null],
            ['/en/collection/' . self::NOBODY, '/en/msp-rating', "The collection you were looking for doesn't exist!", NativeAppPurchaseCanaryTest::APP_USER_AGENTS['iOS']],
            ['/en/player-statistics/' . self::NOBODY, '/en/puzzlers', self::PLAYER_NOT_FOUND, NativeAppPurchaseCanaryTest::APP_USER_AGENTS['Android']],
        ];

        foreach ($visits as [$url, $landing, $text, $userAgent]) {
            $browser->restart();
            $browser->request('GET', $url, server: $userAgent === null ? [] : ['HTTP_USER_AGENT' => $userAgent]);

            self::assertResponseRedirects($landing, message: $url);
            self::assertSame([$text], $this->warningsAfterTheRedirect($browser), $url);
        }
    }

    /** A blocked player's list must read exactly like the list of somebody who does not exist */
    public function testABlockedPlayersListReadsLikeNobodys(): void
    {
        $browser = self::createClient();
        self::getContainer()->get(Connection::class)->executeStatement(
            'INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (:id, :blocker, :blocked, ' . TestClock::SQL_NOW . ", 'admin')",
            ['id' => Uuid::uuid7()->toString(), 'blocker' => PlayerFixture::PLAYER_REGULAR, 'blocked' => PlayerFixture::PLAYER_WITH_STRIPE],
        );
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        foreach ([PlayerFixture::PLAYER_WITH_STRIPE, self::NOBODY] as $playerId) {
            $browser->request('GET', '/en/puzzle-library/' . $playerId);

            self::assertResponseRedirects('/en/msp-rating');
            self::assertSame([self::PLAYER_NOT_FOUND], $this->warningsAfterTheRedirect($browser));
        }
    }

    /**
     * @return list<string>
     */
    private function warningsAfterTheRedirect(KernelBrowser $browser): array
    {
        $crawler = $browser->followRedirect();
        self::assertResponseIsSuccessful();

        return $crawler->filter('main > [data-flash="warning"][role="alert"]')->each(static fn (Crawler $alert): string => trim($alert->text()));
    }
}
