<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Admin;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class AppStatisticsControllerTest extends WebTestCase
{
    public function testThePageShowsWhoCameToTheApps(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        $database = $browser->getContainer()->get(Connection::class);
        $now = TestClock::SQL_NOW;
        $database->executeStatement(
            "INSERT INTO player_app (id, player_id, platform, first_seen_at, last_seen_at, started_as) VALUES
                ('018d0000-0000-0000-0000-0000000000c1', :regular, 'ios', {$now}, {$now}, 'paid'),
                ('018d0000-0000-0000-0000-0000000000c2', :private, 'android', {$now}, {$now}, 'new')",
            ['regular' => PlayerFixture::PLAYER_REGULAR, 'private' => PlayerFixture::PLAYER_PRIVATE],
        );
        $database->executeStatement(
            "INSERT INTO app_metric_day (id, day, metric, device, segment, value) VALUES
                ('018d0000-0000-0000-0000-0000000000c3', ({$now})::date, 'membership_page', 'ios_app', 'not_member', 7),
                ('018d0000-0000-0000-0000-0000000000c4', ({$now})::date, 'get_app_click', 'web_ios', 'footer', 3),
                ('018d0000-0000-0000-0000-0000000000c5', ({$now})::date, 'guest_open', 'ios_app', '', 5),
                ('018d0000-0000-0000-0000-0000000000c6', ({$now})::date, 'store_installs', 'android_app', '', 1234),
                ('018d0000-0000-0000-0000-0000000000c7', ({$now})::date, 'store_rating', 'android_app', '', 456),
                ('018d0000-0000-0000-0000-0000000000c8', ({$now})::date, 'store_campaign_installs', 'ios_app', 'newsletter', 11)",
        );

        $crawler = $browser->request('GET', '/admin/apps?days=90');

        self::assertResponseIsSuccessful();
        self::assertSame(['2', '1', '1'], array_slice($crawler->filter('[data-app-totals] .h3')->each(static fn ($node): string => trim($node->text())), 0, 3));
        self::assertCount(2, $crawler->filter('[data-app-players] tbody tr'));
        self::assertStringContainsString('7', $crawler->filter('[data-membership-page]')->text());
        self::assertStringContainsString('footer', $crawler->filter('[data-other]')->text());
        self::assertStringContainsString('4.6', $crawler->filter('[data-store]')->text());
        self::assertStringContainsString('newsletter', $crawler->filter('[data-campaigns]')->text());
        self::assertSelectorExists('canvas');
        // Numbers only: no player is named or linked
        self::assertCount(0, $crawler->filter('main table a'));
        // Every text has its translation
        self::assertStringNotContainsString('admin.apps.', $crawler->filter('main')->text());
    }

    public function testPlayersHaveNoBusinessHere(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $browser->request('GET', '/admin/apps');

        self::assertResponseStatusCodeSame(403);
    }
}
