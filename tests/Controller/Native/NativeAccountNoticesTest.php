<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Native;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Results\PlayerProfile;
use SpeedPuzzling\Web\Services\Native\NativeSnapshotPolicy;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Fresh when shown again (docs/features/mobile-apps/native-chrome.md, Jan's F17): in the apps the account notices (the
 * e-mail banners) sit in a region of their own that native_page_refresh.js brings up to date from
 * `native_account_notices` when a page that is not refreshed as a whole is shown again; the "You" page is refreshed as a
 * whole (NativeSnapshotPolicy::REVISIT_ROUTES) while staying out of the Back copies. The web is unchanged.
 */
final class NativeAccountNoticesTest extends WebTestCase
{
    private const string IOS_CURRENT = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Mobile/15E148 MySpeedPuzzling iOS/1.0.0; build/1191; Hotwire Native iOS; Turbo Native iOS; bridge-components: [auth-state button top-bar nav-badges share haptic system-browser]';

    public function testTheNoticesAloneForThePageTheyAreShownOn(): void
    {
        $browser = self::createClient();
        $this->unverified($browser);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', '/native/en/account-notices?return=' . rawurlencode('/en/puzzle?brand=x'), server: ['HTTP_USER_AGENT' => self::IOS_CURRENT]);

        self::assertResponseIsSuccessful();
        self::assertTrue($browser->getResponse()->headers->hasCacheControlDirective('no-store'));
        $region = $crawler->filter('#msp-account-notices');
        self::assertCount(1, $region);
        self::assertCount(1, $region->filter('[data-email-unverified]'));
        // "Send the link again" comes back to the page the banner is on, never to this fragment
        self::assertCount(1, $region->filter('input[name="return"][value="/en/puzzle?brand=x"]'));
        self::assertStringNotContainsString('<html', (string) $browser->getResponse()->getContent(), 'the region only, no layout');
    }

    public function testAForeignReturnAddressIsNotPassedOn(): void
    {
        $browser = self::createClient();
        $this->unverified($browser);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', '/native/en/account-notices?return=' . rawurlencode('//evil.example.com/'), server: ['HTTP_USER_AGENT' => self::IOS_CURRENT]);

        self::assertCount(1, $crawler->filter('input[name="return"][value="/native/tab/home"]'));
    }

    public function testAVerifiedAddressOrAGuestGetsTheEmptyRegion(): void
    {
        $browser = self::createClient();

        $guest = $browser->request('GET', '/native/en/account-notices', server: ['HTTP_USER_AGENT' => self::IOS_CURRENT]);
        self::assertResponseIsSuccessful();
        self::assertSame('', trim($guest->filter('#msp-account-notices')->html()));

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $verified = $browser->request('GET', '/native/en/account-notices', server: ['HTTP_USER_AGENT' => self::IOS_CURRENT]);
        self::assertSame('', trim($verified->filter('#msp-account-notices')->html()));
    }

    public function testTheWebHasNeitherTheEndpointNorTheRegion(): void
    {
        $browser = self::createClient();
        $this->unverified($browser);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $browser->request('GET', '/native/en/account-notices', server: ['HTTP_USER_AGENT' => NativeChromeTest::WEB]);
        self::assertResponseStatusCodeSame(404);

        $web = $browser->request('GET', '/en/hub', server: ['HTTP_USER_AGENT' => NativeChromeTest::WEB]);
        self::assertCount(1, $web->filter('[data-email-unverified]'), 'the banner as before');
        self::assertCount(0, $web->filter('#msp-account-notices'));

        $app = $browser->request('GET', '/en/hub', server: ['HTTP_USER_AGENT' => self::IOS_CURRENT]);
        self::assertCount(1, $app->filter('#msp-account-notices [data-email-unverified]'), 'in the apps inside its region');
    }

    public function testTheYouPageIsRefreshedWhenShownAgainButNeverKeptForBack(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $page = $browser->request('GET', '/native/en/you', server: ['HTTP_USER_AGENT' => self::IOS_CURRENT]);

        self::assertResponseIsSuccessful();
        self::assertSame(NativeSnapshotPolicy::FRESH, $page->filter('meta[name="turbo-cache-control"]')->attr('content'));
        self::assertStringContainsString(NativeSnapshotPolicy::REFRESH_META, (string) $browser->getResponse()->getContent());
        self::assertCount(1, $page->filter('main #msp-account-notices'));
    }

    private function unverified(KernelBrowser $browser): void
    {
        $database = $browser->getContainer()->get(Connection::class);
        $database->executeStatement(
            'UPDATE user_account SET email_verified_at = NULL WHERE user_id = (SELECT user_id FROM player WHERE id = :id)',
            ['id' => PlayerFixture::PLAYER_REGULAR],
        );
        $database->executeStatement(
            'UPDATE player SET registered_at = :registeredAt WHERE id = :id',
            [
                'id' => PlayerFixture::PLAYER_REGULAR,
                'registeredAt' => TestClock::now()->modify('-' . (PlayerProfile::EMAIL_VERIFICATION_REMINDER_AFTER_DAYS + 1) . ' days')->format('Y-m-d H:i:s'),
            ],
        );
    }
}
