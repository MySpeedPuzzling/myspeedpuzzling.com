<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Routing\Exception\ExceptionInterface as RoutingException;
use Symfony\Component\Routing\RouterInterface;

/**
 * Nothing the old web header linked is lost (phase 1b, docs/features/home-feed/phase-1b-navigation.md "Tests"). One HTML
 * serves every width and CSS hides the utility row and the desktop places below 992 px, so the links are checked per
 * set of containers, each by its own test id - never "anywhere in the DOM":
 * - the phone set: the top bar's tools, the tab bar, the ☰ dialog, the footer (and the You page for a player);
 * - the desktop set: the places, the utility row, the tools, the avatar panel, the footer.
 * And no crawlable link a guest had in the header is left only in the footer.
 */
final class SiteNavigationLinksTest extends WebTestCase
{
    /** What the web header linked before phase 1b (recorded from base.html.twig and the avatar dropdown, 2026-12-09) */
    private const array OLD_HEADER_GUEST = ['homepage', 'hub', 'puzzles', 'marketplace', 'ladder', 'players', 'events',
        'stopwatch', 'faq', 'feature_requests', 'feedback', 'membership', 'register', 'my_profile', 'puzzle_add', 'site_search'];

    private const array OLD_HEADER_PLAYER = ['player_statistics', 'activity_calendar', 'player_favorite_puzzlers',
        'pairs_and_teams', 'puzzle_library', 'my_galleries', 'puzzle_picker', 'my_data', 'data_imports',
        'export_puzzler_data', 'affiliate_dashboard', 'edit_profile', 'getting_started', 'logout', 'notifications',
        'conversations_list'];

    /** Route => why a set does not need it */
    private const array NOT_NEEDED = [
        'hub' => 'a guest\'s Home is the homepage (the hub is a signed-in page, noindex); a player\'s Home links it',
        'my_profile' => 'the old "Sign in" for guests - now the Sign in button (login); a player\'s card opens the own profile',
    ];

    /** Phone-set exceptions: route => why */
    private const array PHONE_NOT_NEEDED = [
        'register' => 'guests sign in from the top bar, the tab bar\'s Add and Me; the sign-in page offers registration',
    ];

    public function testAGuestKeepsEveryLinkOnAPhoneAndOnADesktop(): void
    {
        $crawler = self::createClient()->request('GET', $this->path('faq'));
        self::assertResponseIsSuccessful();

        $phone = $this->routes($crawler, ['[data-testid="header-search"]', '[data-testid="header-feedback"]', '[data-testid="header-sign-in"]', '[data-testid="web-tab-bar"]', '[data-testid="site-menu"]', 'footer.site-footer']);
        $desktop = $this->routes($crawler, ['.site-logo', '[data-testid="site-places"]', '[data-testid="site-utility"]', '.site-tools', 'footer.site-footer']);

        $this->assertReachable(self::OLD_HEADER_GUEST, $phone, 'phone', self::PHONE_NOT_NEEDED + ['my_profile' => 'login', 'site_search' => 'the top bar\'s search button opens the overlay; the route is its no-JS fallback']);
        $this->assertReachable(self::OLD_HEADER_GUEST, $desktop, 'desktop', ['my_profile' => 'login']);

        // No crawlable place a guest had in the header is footer-only, at either width
        $noFooterPhone = $this->routes($crawler, ['[data-testid="header-search"]', '[data-testid="header-feedback"]', '[data-testid="header-sign-in"]', '[data-testid="web-tab-bar"]', '[data-testid="site-menu"]']);
        $noFooterDesktop = $this->routes($crawler, ['.site-logo', '[data-testid="site-places"]', '[data-testid="site-utility"]', '.site-tools']);

        foreach (['puzzles', 'marketplace', 'ladder', 'players', 'events', 'faq', 'feature_requests'] as $route) {
            self::assertContains($route, $noFooterPhone, "{$route} only in the footer on a phone");
            self::assertContains($route, $noFooterDesktop, "{$route} only in the footer on a desktop");
        }
    }

    public function testAPlayerKeepsEveryLinkOnAPhoneAndOnADesktop(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', $this->path('faq'));
        self::assertResponseIsSuccessful();
        $you = $browser->request('GET', $this->path('you'));
        self::assertResponseIsSuccessful();

        $phone = [
            ...$this->routes($crawler, ['[data-testid="header-search"]', '[data-testid="header-feedback"]', '[data-testid="header-messages"]', '[data-controller="notifications-dropdown"]', '[data-testid="web-tab-bar"]', '[data-testid="site-menu"]', 'footer.site-footer']),
            ...$this->routes($you, ['[data-testid="native-you"]']),
        ];
        $desktop = $this->routes($crawler, ['.site-logo', '[data-testid="site-places"]', '[data-testid="site-utility"]', '.site-tools', '[data-testid="account-panel"]', 'footer.site-footer']);

        $reference = [...array_diff(self::OLD_HEADER_GUEST, ['register']), ...self::OLD_HEADER_PLAYER];
        $phoneExceptions = ['my_profile' => 'the You page\'s card opens the own profile (player_profile)', 'site_search' => 'the search button\'s no-JS fallback', 'homepage' => 'a player\'s Home is the hub; the homepage is in the footer'];
        $this->assertReachable($reference, $phone, 'phone', $phoneExceptions);
        $this->assertReachable($reference, $desktop, 'desktop', []);
    }

    /**
     * @param list<string> $reference
     * @param list<string> $reachable
     * @param array<string, string> $exceptions
     */
    private function assertReachable(array $reference, array $reachable, string $set, array $exceptions): void
    {
        $missing = array_values(array_filter(
            array_unique($reference),
            static fn (string $route): bool => !in_array($route, $reachable, true) && !array_key_exists($route, $exceptions) && !array_key_exists($route, self::NOT_NEEDED),
        ));

        self::assertSame([], $missing, "Links of the old header missing in the {$set} set (link them or give a reason)");
    }

    /**
     * @param list<string> $selectors
     * @return list<string>
     */
    private function routes(Crawler $page, array $selectors): array
    {
        $router = self::getContainer()->get(RouterInterface::class);
        $routes = [];

        foreach ($selectors as $selector) {
            $containers = $page->filter($selector);
            self::assertGreaterThan(0, $containers->count(), "The container {$selector} is missing");

            foreach ($containers as $container) {
                $links = (new Crawler($container))->filter('a[href^="/"]');

                if ($container instanceof \DOMElement && $container->nodeName === 'a') {
                    $links = new Crawler($container);
                }

                foreach ($links as $link) {
                    assert($link instanceof \DOMElement);

                    try {
                        $match = $router->match(rawurldecode((string) parse_url($link->getAttribute('href'), PHP_URL_PATH)));
                    } catch (RoutingException) {
                        continue;
                    }

                    $name = $match['_canonical_route'] ?? $match['_route'];
                    $routes[] = is_string($name) ? $name : '';
                }
            }
        }

        return array_values(array_unique($routes));
    }

    private function path(string $route): string
    {
        return self::getContainer()->get(RouterInterface::class)->generate($route, ['_locale' => 'en']);
    }
}
