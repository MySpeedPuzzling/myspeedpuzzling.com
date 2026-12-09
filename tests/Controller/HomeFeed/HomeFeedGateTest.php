<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\HomeFeed;

use PHPUnit\Framework\Attributes\DataProvider;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\OverridesFeatureFlagEnv;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Routing\RouterInterface;

/**
 * Home's feed ships dark (HOME_FEED, docs/features/feature_flags.md): with the flag off every `hub_feed_*` route answers
 * 404 to a guest and a player - never a sign-in redirect - and Home is today's Home; an admin gets the feed. Every
 * route is read from the router, so a new one fails here until it is listed.
 */
final class HomeFeedGateTest extends WebTestCase
{
    use OverridesFeatureFlagEnv;

    /** route => [method, path] */
    private const array ROUTES = [
        'hub_feed_page' => ['GET', '/en/hub/feed'],
        'hub_feed_new_count' => ['GET', '/en/hub/feed/new-count'],
        'hub_feed_new_items' => ['GET', '/en/hub/feed/new'],
        'hub_feed_group' => ['GET', '/en/hub/feed/group?type=more&frame=feed-more-018d0000-0000-7000-8000-000000000001-rows&rows='],
        'hub_feed_settings' => ['GET', '/en/hub/feed/settings'],
        'hub_feed_settings_change' => ['POST', '/en/hub/feed/settings/change'],
        'hub_feed_settings_done' => ['POST', '/en/hub/feed/settings/done'],
        'hub_feed_settings_reset' => ['POST', '/en/hub/feed/settings/reset'],
        'hub_feed_show_fewer' => ['POST', '/en/hub/feed/fewer'],
        'hub_feed_hide_player' => ['POST', '/en/hub/feed/hide'],
        'hub_feed_show_player' => ['POST', '/en/hub/feed/show'],
        'hub_feed_dismiss_beaten' => ['POST', '/en/hub/feed/beaten/dismiss'],
        'hub_feed_stop_beaten' => ['POST', '/en/hub/feed/beaten/stop'],
        'hub_feed_seen' => ['POST', '/en/hub/feed/seen'],
    ];

    protected function tearDown(): void
    {
        $this->restoreFeatureFlagEnv();

        parent::tearDown();
    }

    public function testEveryFeedRouteIsListed(): void
    {
        $routes = [];

        foreach (self::getContainer()->get(RouterInterface::class)->getRouteCollection()->all() as $name => $route) {
            $canonical = $route->getDefault('_canonical_route');
            $canonical = is_string($canonical) ? $canonical : $name;

            if (str_starts_with($canonical, 'hub_feed_')) {
                $routes[$canonical] = true;
            }
        }

        $routes = array_keys($routes);
        sort($routes);
        $listed = array_keys(self::ROUTES);
        sort($listed);

        self::assertSame($listed, $routes);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideRoutes(): iterable
    {
        foreach (self::ROUTES as $route => [$method, $path]) {
            yield $route => [$method, $path];
        }
    }

    #[DataProvider('provideRoutes')]
    public function testDarkForEverybodyButAnAdmin(string $method, string $path): void
    {
        $this->overrideFeatureFlagEnv('HOME_FEED', false);
        $browser = self::createClient();

        $browser->request($method, $path);
        self::assertResponseStatusCodeSame(404, 'guest, flag off');

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $browser->request($method, $path);
        self::assertResponseStatusCodeSame(404, 'player, flag off');

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $browser->request($method, $path);
        self::assertNotSame(404, $browser->getResponse()->getStatusCode(), 'admin, flag off');
    }

    #[DataProvider('provideRoutes')]
    public function testOpenForPlayersWhenOn(string $method, string $path): void
    {
        $this->overrideFeatureFlagEnv('HOME_FEED', true);
        $browser = self::createClient();

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $browser->request($method, $path);
        self::assertNotSame(404, $browser->getResponse()->getStatusCode());
        self::assertLessThan(500, $browser->getResponse()->getStatusCode());
    }

    public function testHomeIsTodaysHomeWhileDark(): void
    {
        $this->overrideFeatureFlagEnv('HOME_FEED', false);
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', '/en/hub');

        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('#home-feed'));
        self::assertCount(1, $crawler->filter('#recent-activity'));
    }

    public function testAdminsSeeTheFeedFirst(): void
    {
        $this->overrideFeatureFlagEnv('HOME_FEED', false);
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        $crawler = $browser->request('GET', '/en/hub');

        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('#home-feed'));
        self::assertCount(0, $crawler->filter('#recent-activity'));
    }
}
