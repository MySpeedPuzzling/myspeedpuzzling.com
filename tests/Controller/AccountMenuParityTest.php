<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use SpeedPuzzling\Web\Tests\Controller\Native\NativeChromeTest;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\NativeAppPurchaseCanaryTest;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Routing\RouterInterface;

/**
 * One list of the player's own items, drawn three ways (phase 1b, docs/features/home-feed/phase-1b-navigation.md "The
 * shared account list"; Jan 2026-12-08: "different layout, same items so people get familiar"): the desktop avatar
 * panel (variant C), the web You page and the apps' You page show the same items, in the same groups, with the same
 * labels, in the same order - Log out the last of Account everywhere. The older shells' More page lists them in the
 * same order. The differences are only these, on purpose:
 */
final class AccountMenuParityTest extends WebTestCase
{
    /** Route => why only the web has it */
    private const array WEB_ONLY = [
        'affiliate_dashboard' => 'the Referral Program - a purchase path (D5, is_web())',
    ];

    /** Route => why only the apps have it */
    private const array APP_ONLY = [
        'push_notification_settings' => 'push notifications exist only in the apps (web push does not)',
    ];

    /** In the apps only for a member (the status page) or in a binary that sells (the store paywall) - D5 */
    private const string APP_CONDITIONAL = 'membership';

    private const array GROUPS = ['puzzling', 'puzzles', 'data', 'account'];

    private const array PLAYERS = [PlayerFixture::PLAYER_REGULAR, PlayerFixture::PLAYER_WITH_STRIPE, PlayerFixture::PLAYER_ADMIN];

    public function testTheDesktopPanelAndTheWebYouPageAreTheSameList(): void
    {
        foreach (self::PLAYERS as $player) {
            $browser = $this->signedIn($player);

            $panel = $this->panel($browser);
            $you = $this->webYou($browser);

            self::assertSame($panel, $you, "The desktop panel and the web You page differ ({$player}) - both draw _account_menu_items.html.twig");
            self::assertSame(['logout', 'Log out'], array_slice($panel['account'], -1)[0], 'Log out is the last item of Account');
            self::assertContains(['membership', 'Membership'], $panel['account'], 'the web always links Membership');
        }
    }

    public function testTheAppsYouPageIsTheSameListWithItsDocumentedDifferences(): void
    {
        foreach (self::PLAYERS as $player) {
            // A binary that does not sell (store billing is off in the tests): Membership only for a member (D5)
            foreach (['iOS' => NativeChromeTest::ios('button', 'auth-state', 'top-bar'), 'Android' => NativeChromeTest::android('button', 'auth-state', 'top-bar')] as $binary => $userAgent) {
                $browser = $this->signedIn($player);
                $web = $this->webYou($browser);
                $isMember = $this->isMember($browser);

                $app = $this->groupedItems($browser->request('GET', '/native/en/you', server: ['HTTP_USER_AGENT' => $userAgent]), static fn (string $group): string => '[data-testid="native-you-' . $group . '"] a[data-account-menu-item]', '[data-testid="native-you-sign-out"]');

                $expected = $web;
                $expected['account'] = array_values(array_filter($web['account'], static fn (array $item): bool => !array_key_exists($item[0], self::WEB_ONLY)
                    && ($item[0] !== self::APP_CONDITIONAL || $isMember)));
                $actual = $app;
                $actual['account'] = array_values(array_filter($app['account'], static fn (array $item): bool => !array_key_exists($item[0], self::APP_ONLY)));

                self::assertSame($expected, $actual, "The apps' You page ({$binary}) and the web's differ ({$player})");
                self::assertSame(['logout', 'Log out'], array_slice($app['account'], -1)[0]);
                self::assertContains('push_notification_settings', array_column($app['account'], 0));
                self::assertNotContains('affiliate_dashboard', array_column($app['account'], 0));
            }
        }
    }

    public function testTheMorePageOfAnOlderShellKeepsTheListsOrder(): void
    {
        foreach (self::PLAYERS as $player) {
            $browser = $this->signedIn($player);
            $app = $this->groupedItems($browser->request('GET', '/native/en/you', server: ['HTTP_USER_AGENT' => NativeChromeTest::ios('button', 'auth-state', 'top-bar')]), static fn (string $group): string => '[data-testid="native-you-' . $group . '"] a[data-account-menu-item]', '[data-testid="native-you-sign-out"]');

            $more = $browser->request('GET', '/native/en/more', server: ['HTTP_USER_AGENT' => NativeChromeTest::ios('button', 'auth-state')]);
            self::assertResponseIsSuccessful();
            $items = $this->items($more->filter('[data-testid="native-more-account"] a[data-account-menu-item], [data-testid="native-more-sign-out"]'));

            self::assertSame(array_merge(...array_values($app)), $items, "The older shells' More page lists the You page's items in its order ({$player})");
        }
    }

    public function testTheSheetOfATopBarShellLeavesThePlayerToTheYouPage(): void
    {
        foreach (self::PLAYERS as $player) {
            $browser = $this->signedIn($player);

            $sheet = $browser->request('GET', '/native/en/menu', server: ['HTTP_USER_AGENT' => NativeChromeTest::android('button', 'auth-state', 'top-bar')]);
            self::assertResponseIsSuccessful();
            self::assertCount(0, $sheet->filter('[data-account-menu-item]'), 'An item of the player\'s own menu in the ☰ sheet - it is on the "You" page');
        }
    }

    public function testNoAppGetsTheWebOnlyItems(): void
    {
        foreach (NativeAppPurchaseCanaryTest::APP_USER_AGENTS as $userAgent) {
            $browser = $this->signedIn(PlayerFixture::PLAYER_REGULAR);
            $crawler = $browser->request('GET', '/native/en/more', server: ['HTTP_USER_AGENT' => $userAgent]);
            self::assertResponseIsSuccessful();
            self::assertCount(0, $crawler->filter('a[href="/en/referral-program"], a[data-testid="menu-referral"]'));
        }
    }

    private function signedIn(string $player): KernelBrowser
    {
        self::ensureKernelShutdown();
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, $player);

        return $browser;
    }

    private function isMember(KernelBrowser $browser): bool
    {
        $crawler = $browser->request('GET', '/en/me');

        return $crawler->filter('[data-testid="native-you-player"] .native-menu-me-member')->count() > 0;
    }

    /** @return array<string, list<array{string, string}>> */
    private function panel(KernelBrowser $browser): array
    {
        $crawler = $browser->request('GET', '/en/faq');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-testid="account-panel"]'));

        return $this->groupedItems($crawler, static fn (string $group): string => '[data-testid="account-panel-' . $group . '"] a[data-account-menu-item]', null);
    }

    /** @return array<string, list<array{string, string}>> */
    private function webYou(KernelBrowser $browser): array
    {
        return $this->groupedItems($browser->request('GET', '/en/me'), static fn (string $group): string => '[data-testid="native-you-' . $group . '"] a[data-account-menu-item]', '[data-testid="native-you-sign-out"]');
    }

    /**
     * @param callable(string): string $selector
     * @return array<string, list<array{string, string}>>
     */
    private function groupedItems(Crawler $page, callable $selector, null|string $logout): array
    {
        self::assertResponseIsSuccessful();
        $groups = [];

        foreach (self::GROUPS as $group) {
            $groups[$group] = $this->items($page->filter($selector($group)));
            self::assertNotEmpty($groups[$group], "The group {$group} is empty");
        }

        if ($logout !== null) {
            $groups['account'] = [...$groups['account'], ...$this->items($page->filter($logout))];
        }

        return $groups;
    }

    /** @return list<array{string, string}> [route, label] */
    private function items(Crawler $links): array
    {
        $router = self::getContainer()->get(RouterInterface::class);
        $items = [];

        foreach ($links as $link) {
            assert($link instanceof \DOMElement);
            $match = $router->match((string) parse_url($link->getAttribute('href'), PHP_URL_PATH));
            $route = $match['_canonical_route'] ?? $match['_route'] ?? '';
            assert(is_string($route));
            $label = (new Crawler($link))->filter('span')->first()->text();
            $items[] = [$route, trim($label)];
        }

        return $items;
    }
}
