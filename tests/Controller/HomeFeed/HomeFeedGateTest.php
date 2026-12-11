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
 * Home is the feed for everybody (docs/features/home-feed/phase-2-feed.md; the HOME_FEED flag was removed on
 * 2026-12-09): every `hub_feed_*` route is reachable by a signed-in player, and a guest gets what the feed gives
 * guests - the reads and the seen mark (a no-op without a viewer) are open, the settings page asks to sign in, every
 * personal action answers 404 (never a redirect a POST cannot follow). Every route is read from the router, so a new
 * one fails here until it is listed with its guest rule.
 */
final class HomeFeedGateTest extends WebTestCase
{
    use OverridesFeatureFlagEnv;

    protected function tearDown(): void
    {
        $this->restoreFeatureFlagEnv();

        parent::tearDown();
    }

    private const string OPEN = 'open';
    private const string SIGN_IN = 'sign-in';
    private const string NOT_FOUND = 'not-found';

    /** route => [method, path, what a guest gets] */
    private const array ROUTES = [
        'hub_feed_page' => ['GET', '/en/hub/feed', self::OPEN],
        'hub_feed_new_count' => ['GET', '/en/hub/feed/new-count', self::OPEN],
        'hub_feed_new_items' => ['GET', '/en/hub/feed/new', self::OPEN],
        'hub_feed_group' => ['GET', '/en/hub/feed/group?type=more&frame=feed-more-018d0000-0000-7000-8000-000000000001-rows&rows=', self::OPEN],
        'hub_feed_settings' => ['GET', '/en/hub/feed/settings', self::SIGN_IN],
        'hub_feed_settings_change' => ['POST', '/en/hub/feed/settings/change', self::NOT_FOUND],
        'hub_feed_settings_done' => ['POST', '/en/hub/feed/settings/done', self::NOT_FOUND],
        'hub_feed_settings_reset' => ['POST', '/en/hub/feed/settings/reset', self::NOT_FOUND],
        'hub_feed_show_fewer' => ['POST', '/en/hub/feed/fewer', self::NOT_FOUND],
        'hub_feed_hide_player' => ['POST', '/en/hub/feed/hide', self::NOT_FOUND],
        'hub_feed_show_player' => ['POST', '/en/hub/feed/show', self::NOT_FOUND],
        'hub_feed_dismiss_beaten' => ['POST', '/en/hub/feed/beaten/dismiss', self::NOT_FOUND],
        'hub_feed_stop_beaten' => ['POST', '/en/hub/feed/beaten/stop', self::NOT_FOUND],
        // Puzzle Q&A's question card (docs/features/home-feed/phase-5-puzzle-qa.md): personal - a guest gets 404
        'hub_feed_dismiss_question' => ['POST', '/en/hub/feed/question/dismiss', self::NOT_FOUND],
        'hub_feed_stop_questions' => ['POST', '/en/hub/feed/question/stop', self::NOT_FOUND],
        'hub_feed_question_state' => ['GET', '/en/hub/feed/question/state?ids=018d0000-0000-7000-8000-000000000001', self::NOT_FOUND],
        'hub_feed_seen' => ['POST', '/en/hub/feed/seen', self::OPEN],
    ];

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
     * @return iterable<string, array{string, string, string}>
     */
    public static function provideRoutes(): iterable
    {
        foreach (self::ROUTES as $route => [$method, $path, $guest]) {
            yield $route => [$method, $path, $guest];
        }
    }

    #[DataProvider('provideRoutes')]
    public function testGuestsGetWhatTheFeedGivesGuests(string $method, string $path, string $guest): void
    {
        $browser = self::createClient();
        $browser->request($method, $path);
        $status = $browser->getResponse()->getStatusCode();

        match ($guest) {
            self::OPEN => self::assertTrue($status < 300, sprintf('guest: %d', $status)),
            self::SIGN_IN => self::assertResponseRedirects('/login'),
            default => self::assertSame(404, $status, 'guest'),
        };
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function providePlayerRoutes(): iterable
    {
        foreach (self::ROUTES as $route => [$method, $path]) {
            yield $route => [$method, $path];
        }
    }

    #[DataProvider('providePlayerRoutes')]
    public function testReachableForPlayers(string $method, string $path): void
    {
        // The question card's routes are puzzle Q&A's (FEED_QA) - dark they 404 for everybody but admins (PuzzleQaGateTest)
        $this->overrideFeatureFlagEnv('FEED_QA', true);
        $browser = self::createClient();

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $browser->request($method, $path);
        self::assertNotSame(404, $browser->getResponse()->getStatusCode());
        self::assertLessThan(500, $browser->getResponse()->getStatusCode());
    }

    public function testHomeIsTheFeedForGuestsAndPlayers(): void
    {
        $browser = self::createClient();

        $crawler = $browser->request('GET', '/en/hub');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('#home-feed'));
        self::assertCount(0, $crawler->filter('#recent-activity'));

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $crawler = $browser->request('GET', '/en/hub');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('#home-feed'));
        self::assertCount(0, $crawler->filter('#recent-activity'));
    }
}
