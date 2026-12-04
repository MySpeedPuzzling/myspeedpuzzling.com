<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Native;

use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Routing\RouterInterface;

/**
 * The apps' menu sheet (☰ of the top bar, native/more.html.twig) carries the web header's avatar dropdown: the same items,
 * from the same list (_account_menu_items.html.twig - Jan 2026-12-02). Since the menu rework (Variant 1, 2026-12-04)
 * the sheet draws them as "Your account" tiles, and the pages to read among them (How progress works, Getting started)
 * as chips of "Learn and take part". This fails when the two drift apart: every item of the dropdown is in the sheet
 * exactly once, and each part keeps the dropdown's order.
 */
final class NativeAccountMenuParityTest extends WebTestCase
{
    /** Route => why the web dropdown has it and the app's sheet does not */
    private const array WEB_ONLY = [
        'my_profile' => 'the Profile tab and the sheet\'s player row (is_web())',
        'affiliate_dashboard' => 'the referral program - a purchase path (D5, is_web())',
        'logout' => 'the menu sheet ends with its own Log out button',
    ];

    /** Route => why the app's "Your account" has it and the web dropdown does not */
    private const array APP_ONLY = [
        'membership' => 'the membership status page for a member, or the store paywall (the web links it from its own menus)',
    ];

    public function testTheAppsMenuSheetHasTheWebDropdownsItems(): void
    {
        foreach ([PlayerFixture::PLAYER_REGULAR, PlayerFixture::PLAYER_WITH_STRIPE, PlayerFixture::PLAYER_ADMIN] as $player) {
            self::ensureKernelShutdown();
            $browser = self::createClient();
            TestingLogin::asPlayer($browser, $player);

            $web = $browser->request('GET', '/en/faq');
            self::assertResponseIsSuccessful();
            $webItems = $this->routes($web->filter('.navbar-avatar-toggle + .dropdown-menu a.dropdown-item'), self::WEB_ONLY);

            $app = $browser->request('GET', '/native/en/menu', server: ['HTTP_USER_AGENT' => NativeChromeTest::ios('button', 'auth-state', 'top-bar')]);
            self::assertResponseIsSuccessful();
            $tiles = $this->routes($app->filter('[data-testid="native-more-account"] a'), self::APP_ONLY);
            $chips = $this->routes($app->filter('[data-testid="native-more-learn"] a[data-account-menu-item]'), []);

            self::assertNotEmpty($webItems);
            self::assertContains('progression_hub', $chips);
            self::assertContains('getting_started', $chips);
            // Every "Your account" tile is one of the list's items (nothing drawn beside it but APP_ONLY)
            self::assertCount(count($tiles), $app->filter('[data-testid="native-more-account"] a[data-account-menu-item]'), 'A "Your account" tile that is not from _account_menu_items.html.twig');
            self::assertSame($this->sorted($webItems), $this->sorted([...$tiles, ...$chips]), 'The app\'s menu sheet and the web\'s avatar dropdown differ - both render _account_menu_items.html.twig');
            self::assertSame(array_values(array_intersect($webItems, $tiles)), $tiles, 'The tiles keep the dropdown\'s order');
            self::assertSame(array_values(array_intersect($webItems, $chips)), $chips, 'The chips keep the dropdown\'s order');
        }
    }

    /**
     * @param list<string> $routes
     * @return list<string>
     */
    private function sorted(array $routes): array
    {
        sort($routes);

        return $routes;
    }

    /**
     * @param array<string, string> $skip
     * @return list<string>
     */
    private function routes(Crawler $links, array $skip): array
    {
        $router = self::getContainer()->get(RouterInterface::class);
        $routes = [];

        foreach ($links as $link) {
            assert($link instanceof \DOMElement);
            $match = $router->match((string) parse_url($link->getAttribute('href'), PHP_URL_PATH));
            $route = $match['_canonical_route'] ?? $match['_route'] ?? '';
            assert(is_string($route));

            if (!array_key_exists($route, $skip)) {
                $routes[] = $route;
            }
        }

        return $routes;
    }
}
