<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Admin;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\OverridesFeatureFlagEnv;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * The frozen clock says 2026-10-14 (TestClock): the iOS app is public since 2026-10-01, the Android one since today.
 */
final class AppStatisticsControllerTest extends WebTestCase
{
    use OverridesFeatureFlagEnv;

    protected function tearDown(): void
    {
        $this->restoreFeatureFlagEnv();
        parent::tearDown();
    }

    public function testTheHeadlineNumbersCountEachAppFromItsOwnLaunchDay(): void
    {
        $this->overrideFeatureFlagEnvValue('APP_PUBLIC_SINCE_IOS', '2026-10-01');
        $this->overrideFeatureFlagEnvValue('APP_PUBLIC_SINCE_ANDROID', '2026-10-14');
        $browser = $this->browserWithAppRows();

        $crawler = $browser->request('GET', '/admin/apps?days=90');

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('1 Oct 2026 – 14 Oct 2026', $crawler->filter('[data-period]')->text());
        self::assertStringContainsString('Android app public since 14 Oct 2026', $crawler->filter('[data-launch]')->text());

        // App users: the Android tester of 10-12 is not an Android user, the iOS player of two days is one
        self::assertSame(['1', '1'], self::tile($crawler, 'users'));
        // The last whole day: the Android app was not public yet
        self::assertSame(['1'], self::tile($crawler, 'last_day'));
        self::assertStringContainsString('public only since 14 Oct', $crawler->filter('[data-tile="last_day"] [data-app="android"]')->text());
        // New in the apps: the Android tester first seen before the launch is not new
        self::assertSame(['1', '1'], self::tile($crawler, 'new'));
        self::assertStringContainsString('1 of them new accounts', $crawler->filter('[data-tile="new"] [data-app="android"]')->text());
        // Store installs: Google's day before the Android launch was the testers'
        self::assertSame(['40', 'no report yet'], self::tile($crawler, 'installs'));
        self::assertStringContainsString('reported up to 12 Oct', $crawler->filter('[data-tile="installs"] [data-app="ios"]')->text());

        self::assertCount(2, $crawler->filter('[data-app-players] tbody tr'));
        self::assertStringContainsString('4.6', $crawler->filter('[data-store]')->text());
        self::assertStringContainsString('Installs from our links 11', $crawler->filter('[data-store]')->text());
        self::assertSame('footer 3 0 0 3', trim($crawler->filter('[data-link-clicks] tbody tr')->eq(1)->text()));
        self::assertSame('newsletter 10 2 0 12', trim($crawler->filter('[data-link-clicks] tbody tr')->eq(0)->text()));
        self::assertStringContainsString('iOS app 7 0', $crawler->filter('[data-membership-page]')->text());
        self::assertStringContainsString('5', $crawler->filter('[data-other]')->text());
        self::assertSelectorExists('canvas');
        // Numbers only: no player is named or linked
        self::assertCount(0, $crawler->filter('main table a'));
    }

    public function testBeforeTheLaunchTheTestersAreShownAndTheTilesWait(): void
    {
        $browser = $this->browserWithAppRows();

        $crawler = $browser->request('GET', '/admin/apps');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('main', 'The apps are not public yet');
        self::assertStringContainsString('not public yet', $crawler->filter('[data-tile="users"]')->text());
        // The testers, the one from before the 30 days left out
        self::assertCount(3, $crawler->filter('[data-app-players] tbody tr'));
    }

    public function testPlayersHaveNoBusinessHere(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $browser->request('GET', '/admin/apps');

        self::assertResponseStatusCodeSame(403);
    }

    private function browserWithAppRows(): KernelBrowser
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $database = $browser->getContainer()->get(Connection::class);

        $apps = [
            [PlayerFixture::PLAYER_REGULAR, 'ios', '2026-10-13 09:00', 'paid'],
            [PlayerFixture::PLAYER_PRIVATE, 'android', '2026-10-14 09:00', 'new'],
            // An Android tester
            [PlayerFixture::PLAYER_WITH_FAVORITES, 'android', '2026-10-12 09:00', 'free'],
            // A tester long before the iOS launch
            [PlayerFixture::PLAYER_WITH_STRIPE, 'ios', '2026-08-01 09:00', 'trial'],
        ];

        foreach ($apps as [$player, $platform, $firstSeen, $startedAs]) {
            $database->insert('player_app', ['id' => Uuid::uuid7()->toString(), 'player_id' => $player, 'platform' => $platform, 'first_seen_at' => $firstSeen . '+00', 'last_seen_at' => '2026-10-14 10:00+00', 'started_as' => $startedAs]);
        }

        $activity = [
            [PlayerFixture::PLAYER_REGULAR, '2026-10-13', 'seen_ios'],
            [PlayerFixture::PLAYER_REGULAR, '2026-10-14', 'seen_ios'],
            [PlayerFixture::PLAYER_PRIVATE, '2026-10-14', 'seen_android'],
            [PlayerFixture::PLAYER_WITH_FAVORITES, '2026-10-12', 'seen_android'],
        ];

        foreach ($activity as [$player, $day, $seen]) {
            $database->insert('player_activity_day', ['id' => Uuid::uuid7()->toString(), 'player_id' => $player, 'day' => $day, 'first_seen_at' => $day . ' 10:00+00', $seen => 'true']);
        }

        $metrics = [
            ['2026-10-14', 'membership_page', 'ios_app', 'not_member', 7],
            ['2026-10-14', 'get_app_click', 'web_ios', 'footer', 3],
            ['2026-10-13', 'get_app_click', 'web_ios', 'newsletter', 4],
            ['2026-10-14', 'get_app_click', 'web_ios', 'newsletter', 6],
            ['2026-10-14', 'get_app_click', 'web_android', 'newsletter', 2],
            ['2026-10-14', 'guest_open', 'ios_app', '', 5],
            ['2026-10-11', 'store_installs', 'ios_app', '', 30],
            ['2026-10-12', 'store_installs', 'ios_app', '', 10],
            ['2026-10-12', 'store_installs', 'android_app', '', 1234],
            ['2026-10-12', 'store_rating', 'android_app', '', 456],
            ['2026-10-12', 'store_campaign_installs', 'ios_app', 'newsletter', 11],
        ];

        foreach ($metrics as [$day, $metric, $device, $segment, $value]) {
            $database->insert('app_metric_day', ['id' => Uuid::uuid7()->toString(), 'day' => $day, 'metric' => $metric, 'device' => $device, 'segment' => $segment, 'value' => $value]);
        }

        return $browser;
    }

    /**
     * @return list<string> the values of one headline tile, app by app
     */
    private static function tile(Crawler $crawler, string $tile): array
    {
        return $crawler->filter(sprintf('[data-tile="%s"] [data-value]', $tile))->each(static fn (Crawler $node): string => trim($node->text()));
    }
}
