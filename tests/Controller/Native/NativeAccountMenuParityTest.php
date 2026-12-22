<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Native;

use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Routing\RouterInterface;

/**
 * The apps carry the web header's avatar dropdown: the same items, from the same list (_account_menu_items.html.twig -
 * Jan 2026-12-02), drawn as "Your account" tiles, and the pages to read among them (How progress works, Getting started)
 * as chips. Where they are depends on the shell:
 * - with the native top bar (`top-bar`): on the Profile tab's "You" page (Jan's "Variant C", 2026-12-05) - and no
 *   longer in the ☰ sheet;
 * - older shells: on the More page (/more), as before.
 * This fails when the list and a surface drift apart: every item of the dropdown is there exactly once, and each part
 * keeps the dropdown's order.
 */
final class NativeAccountMenuParityTest extends WebTestCase
{
    /** Route => why the web dropdown has it and the apps' surface does not */
    private const array WEB_ONLY = [
        'my_profile' => 'the player row (of the "You" page / the More page) opens the profile (is_web())',
        'affiliate_dashboard' => 'the referral program - only app versions reviewed with it (shows_referral_program(), ReferralProgramInTheAppsTest)',
        'logout' => 'the "You" page and the More page end with their own Log out button',
    ];

    /** Route => why the app's "Your account" has it and the web dropdown does not */
    private const array APP_ONLY = [
        'membership' => 'the membership status page for a member, or the store paywall (the web links it from its own menus)',
    ];

    private const array PLAYERS = [PlayerFixture::PLAYER_REGULAR, PlayerFixture::PLAYER_WITH_STRIPE, PlayerFixture::PLAYER_ADMIN];

    public function testTheYouPageHasTheWebDropdownsItems(): void
    {
        foreach (self::PLAYERS as $player) {
            $browser = $this->signedIn($player);
            $webItems = $this->webItems($browser);

            $you = $browser->request('GET', '/native/en/you', server: ['HTTP_USER_AGENT' => NativeChromeTest::ios('button', 'auth-state', 'top-bar')]);
            self::assertResponseIsSuccessful();
            $this->assertSameItems($webItems, $you, '[data-testid="native-you-account"]', '[data-testid="native-you-learn"]');
        }
    }

    public function testTheMenuSheetOfATopBarShellLeavesThemToTheYouPage(): void
    {
        foreach (self::PLAYERS as $player) {
            $browser = $this->signedIn($player);

            $sheet = $browser->request('GET', '/native/en/menu', server: ['HTTP_USER_AGENT' => NativeChromeTest::android('button', 'auth-state', 'top-bar')]);
            self::assertResponseIsSuccessful();
            self::assertCount(0, $sheet->filter('[data-account-menu-item]'), 'An item of the player\'s own menu in the ☰ sheet - it is on the "You" page');
            self::assertCount(0, $sheet->filter('[data-testid="native-more-account"]'));
            self::assertCount(0, $sheet->filter('[data-testid="native-more-player"]'));
        }
    }

    public function testTheMorePageOfAnOlderShellHasTheWebDropdownsItems(): void
    {
        foreach (self::PLAYERS as $player) {
            $browser = $this->signedIn($player);
            $webItems = $this->webItems($browser);

            $more = $browser->request('GET', '/native/en/more', server: ['HTTP_USER_AGENT' => NativeChromeTest::ios('button', 'auth-state')]);
            self::assertResponseIsSuccessful();
            $this->assertSameItems($webItems, $more, '[data-testid="native-more-account"]', '[data-testid="native-more-learn"]');
        }
    }

    private function signedIn(string $player): KernelBrowser
    {
        self::ensureKernelShutdown();
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, $player);

        return $browser;
    }

    /** @return list<string> */
    private function webItems(KernelBrowser $browser): array
    {
        $web = $browser->request('GET', '/en/faq');
        self::assertResponseIsSuccessful();
        $items = $this->routes($web->filter('.navbar-avatar-toggle + .dropdown-menu a.dropdown-item'), self::WEB_ONLY);
        self::assertNotEmpty($items);

        return $items;
    }

    /** @param list<string> $webItems */
    private function assertSameItems(array $webItems, Crawler $page, string $tilesSelector, string $chipsSelector): void
    {
        $tiles = $this->routes($page->filter($tilesSelector . ' a'), self::APP_ONLY);
        $chips = $this->routes($page->filter($chipsSelector . ' a[data-account-menu-item]'), []);

        self::assertContains('progression_hub', $chips);
        self::assertContains('getting_started', $chips);
        // Every "Your account" tile is one of the list's items (nothing drawn beside it but APP_ONLY)
        self::assertCount(count($tiles), $page->filter($tilesSelector . ' a[data-account-menu-item]'), 'A "Your account" tile that is not from _account_menu_items.html.twig');
        self::assertSame($this->sorted($webItems), $this->sorted([...$tiles, ...$chips]), 'The app\'s surface and the web\'s avatar dropdown differ - both render _account_menu_items.html.twig');
        self::assertSame(array_values(array_intersect($webItems, $tiles)), $tiles, 'The tiles keep the dropdown\'s order');
        self::assertSame(array_values(array_intersect($webItems, $chips)), $chips, 'The chips keep the dropdown\'s order');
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
