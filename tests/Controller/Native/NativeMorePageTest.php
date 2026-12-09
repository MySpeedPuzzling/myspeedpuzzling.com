<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Native;

use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Routing\Exception\ExceptionInterface as RoutingException;
use Symfony\Component\Routing\RouterInterface;

/**
 * The apps' More page (docs/features/mobile-apps/native-chrome.md, V1-PLAN WP11): it replaces the web header's menus,
 * the moderators' top bar and the footer in a shell with native bar buttons, so every link of those is on it - or
 * listed here with the reason it is not. A shell with the native top bar (`top-bar`) has it as the ☰ sheet without the
 * player's own items, which are on the Profile tab's "You" page (Jan's "Variant C", 2026-12-05): there every link is on
 * one of the two.
 */
final class NativeMorePageTest extends WebTestCase
{
    private const string ROOT = __DIR__ . '/../../..';

    /** Route => why the More page does not link it */
    private const array NOT_ON_THE_MORE_PAGE = [
        'homepage' => 'the Home tab',
        'hub' => 'the Home tab',
        'puzzles' => 'the Puzzles tab',
        'puzzle_add' => 'the Add tab',
        'players' => 'the Community tab',
        'my_profile' => 'the Profile tab (and the player row of the "You" page / the older shells\' More page)',
        'you' => 'the web\'s You page (the phone tab bar\'s Me) - the apps\' Me tab is native_you',
        'register' => 'the sign-in buttons of the More page and the gates (with the apps\' return)',
        'notifications' => 'the bell button of the Home tab',
        'site_search' => 'the top bar\'s Search button (the native search screen, or the search bar of older shells)',
        'notifications_dropdown' => 'a frame of the web bell, not a page',
        'unlisted_puzzles' => 'shown only to a player who has unlisted puzzles (the same condition as the web menu) - the test admin has none',
        'membership' => 'linked for a member (the status page, D5) or when the binary sells (sells_membership() - the store paywall); the test signs in a non-member with a shell that does not sell',
        'affiliate_dashboard' => 'referral program - a web purchase path (D5)',
        'puzzle_tracker_app' => 'the landing page that advertises the app',
        'newsletter_turn_on' => 'a form of the footer; the newsletter is in Edit profile',
        // The footer's "popular searches" for search engines; the catalogue is the Puzzles tab
        'brand_pieces_puzzles' => 'a search-engine link of the footer',
        'brand_puzzles' => 'a search-engine link of the footer',
        'pieces_puzzles' => 'a search-engine link of the footer',
        'pieces_hardest_puzzles' => 'a search-engine link of the footer',
        'guide_puzzle_time_by_pieces' => 'a search-engine link of the footer (in Guides)',
        'guide_average_puzzle_time' => 'a search-engine link of the footer (in Guides)',
        'event_detail' => 'a search-engine link of the footer (World Championship editions, in its hub)',
    ];

    public function testEveryMenuAndFooterLinkIsOnTheMorePage(): void
    {
        $browser = self::createClient();
        $guest = $this->linkedRoutes($browser->request('GET', '/native/en/more', server: ['HTTP_USER_AGENT' => NativeChromeTest::ios('button')])->filter('[data-testid="native-more"]'));

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $signedIn = $this->linkedRoutes($browser->request('GET', '/native/en/more', server: ['HTTP_USER_AGENT' => NativeChromeTest::ios('button')])->filter('[data-testid="native-more"]'));

        $onThePage = array_unique([...$signedIn, ...$guest]);
        $missing = [];

        foreach ($this->routesOfTheWebChrome() as $route) {
            if (!in_array($route, $onThePage, true) && !array_key_exists($route, self::NOT_ON_THE_MORE_PAGE)) {
                $missing[] = $route;
            }
        }

        self::assertSame([], $missing, 'Links of the web header / footer / app menu missing on the More page (add them or give a reason in NOT_ON_THE_MORE_PAGE)');
    }

    public function testEveryMenuAndFooterLinkIsOnTheSheetOrTheYouPageOfATopBarShell(): void
    {
        $topBar = ['HTTP_USER_AGENT' => NativeChromeTest::ios('button', 'auth-state', 'top-bar')];
        $browser = self::createClient();
        $guest = $this->linkedRoutes($browser->request('GET', '/native/en/menu', server: $topBar)->filter('[data-testid="native-more"]'));

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $sheet = $this->linkedRoutes($browser->request('GET', '/native/en/menu', server: $topBar)->filter('[data-testid="native-more"]'));
        $you = $this->linkedRoutes($browser->request('GET', '/native/en/you', server: $topBar)->filter('[data-testid="native-you"]'));

        $reachable = array_unique([...$guest, ...$sheet, ...$you]);
        $missing = [];

        foreach ($this->routesOfTheWebChrome() as $route) {
            if (!in_array($route, $reachable, true) && !array_key_exists($route, self::NOT_ON_THE_MORE_PAGE)) {
                $missing[] = $route;
            }
        }

        self::assertSame([], $missing, 'Links of the web header / footer / app menu on neither the ☰ sheet nor the "You" page (add them or give a reason in NOT_ON_THE_MORE_PAGE)');
    }

    public function testTheSheetOfATopBarShellKeepsTheSiteAndLeavesThePlayerToTheYouPage(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $crawler = $browser->request('GET', '/native/en/menu', server: ['HTTP_USER_AGENT' => NativeChromeTest::android('button', 'auth-state', 'top-bar')]);

        self::assertResponseIsSuccessful();
        // The player's own things are on the Profile tab: no player row, no "Your account", no Log out here
        self::assertCount(0, $crawler->filter('[data-testid="native-more-player"]'));
        self::assertCount(0, $crawler->filter('[data-testid="native-more-account"]'));
        self::assertCount(0, $crawler->filter('[data-testid="native-more-sign-out"]'));
        // The site stays, and account deletion stays one tap from any tab (Apple 5.1.1(v))
        self::assertGreaterThan(5, $crawler->filter('[data-testid="native-more-explore"] a')->count());
        self::assertGreaterThan(3, $crawler->filter('[data-testid="native-more-learn"] a')->count());
        self::assertCount(6, $crawler->filter('[data-testid="native-more-language"] a'));
        self::assertStringEndsWith('#danger-zone', (string) $crawler->filter('[data-testid="native-more-delete-account"]')->attr('href'));
        $about = $this->linkedRoutes($crawler->filter('[data-testid="native-more-about"]'));
        self::assertContains('privacy_policy', $about);
        self::assertContains('terms_of_service', $about);

        // A guest keeps the sign-in card
        self::ensureKernelShutdown();
        $browser = self::createClient();
        $crawler = $browser->request('GET', '/native/en/menu', server: ['HTTP_USER_AGENT' => NativeChromeTest::android('button', 'auth-state', 'top-bar')]);
        self::assertCount(1, $crawler->filter('[data-testid="native-more-guest"]'));
    }

    /**
     * Phase 1b (Jan 2026-12-08): the site first - the main tiles open the ☰ sheet (their "Explore" heading for screen
     * readers only), then Moderation, Admin, Learn (with Getting started and How progress works), the language, help;
     * on /more of older builds the main tiles sit above the player card
     */
    public function testTheSheetAndTheMorePageStartWithTheMainTiles(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        $sheet = $browser->request('GET', '/native/en/menu', server: ['HTTP_USER_AGENT' => NativeChromeTest::ios('button', 'auth-state', 'top-bar')]);
        self::assertResponseIsSuccessful();
        $order = $this->order($sheet, ['native-more-explore', 'native-more-moderation', 'native-more-admin', 'native-more-learn', 'native-more-language', 'native-more-about']);
        self::assertSame($order, array_values(array_filter($order, static fn (int $position): bool => $position >= 0)), 'every part is there');
        $sorted = $order;
        sort($sorted);
        self::assertSame($sorted, $order, 'main tiles, Moderation, Admin, Learn, language, help - in this order');
        $explore = $sheet->filter('[data-testid="native-more-explore"]')->getNode(0);
        assert($explore instanceof \DOMElement);
        $heading = $explore->previousElementSibling;
        self::assertNotNull($heading);
        self::assertSame('visually-hidden', $heading->getAttribute('class'), 'the Explore heading stays for screen readers only');
        $learn = $this->linkedRoutes($sheet->filter('[data-testid="native-more-learn"]'));
        self::assertContains('getting_started', $learn);
        self::assertContains('progression_hub', $learn);

        $more = $browser->request('GET', '/native/en/more', server: ['HTTP_USER_AGENT' => NativeChromeTest::ios('button', 'auth-state')]);
        self::assertResponseIsSuccessful();
        $order = $this->order($more, ['native-more-explore', 'native-more-player', 'native-more-account', 'native-more-moderation', 'native-more-learn']);
        $sorted = $order;
        sort($sorted);
        self::assertSame($sorted, $order, '/more: the main tiles above the player card and the player\'s own list');
    }

    public function testDeletionPrivacyAndTermsAreOneTapAway(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $crawler = $browser->request('GET', '/native/cs/more', server: ['HTTP_USER_AGENT' => NativeChromeTest::android('button')]);

        self::assertResponseIsSuccessful();
        self::assertSame('noindex', $browser->getResponse()->headers->get('X-Robots-Tag'));
        self::assertStringEndsWith('#danger-zone', (string) $crawler->filter('[data-testid="native-more-delete-account"]')->attr('href'));
        self::assertCount(1, $crawler->filter('[data-testid="native-more-sign-out"]'));
        $about = $this->linkedRoutes($crawler->filter('[data-testid="native-more-about"]'));
        self::assertContains('privacy_policy', $about);
        self::assertContains('terms_of_service', $about);
        self::assertContains('contact', $about);
        self::assertStringContainsString('1.1.0', $crawler->filter('[data-testid="native-more-version"]')->text());
        // No moderation for a player
        self::assertCount(0, $crawler->filter('[data-testid="native-more-moderation"]'));
        // Nothing to buy (D5)
        self::assertStringNotContainsString('checkout', (string) $browser->getResponse()->getContent());
    }

    public function testTheVersionLineNamesTheBuildWhenTheShellSendsIt(): void
    {
        $browser = self::createClient();

        $crawler = $browser->request('GET', '/native/en/menu', server: ['HTTP_USER_AGENT' => 'MySpeedPuzzling Android/1.0.0; build/1123; Hotwire Native Android; Turbo Native Android; bridge-components: [button top-bar]; Mozilla/5.0 (Linux; Android 15; Pixel 8 Build/AP3A.241005.015; wv)']);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('app version 1.0.0 (1123)', $crawler->filter('[data-testid="native-more-version"]')->text());

        // Builds before the build token keep the version alone
        $crawler = $browser->request('GET', '/native/en/menu', server: ['HTTP_USER_AGENT' => NativeChromeTest::IOS_1_0_0]);
        self::assertResponseIsSuccessful();
        $line = $crawler->filter('[data-testid="native-more-version"]')->text();
        self::assertStringContainsString('app version 1.0.0', $line);
        self::assertStringNotContainsString('(', $line);
    }

    public function testAModeratorFindsTheQueues(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $crawler = $browser->request('GET', '/native/en/more', server: ['HTTP_USER_AGENT' => NativeChromeTest::ios('button')]);

        self::assertGreaterThan(5, $crawler->filter('[data-testid="native-more-moderation"] a')->count());
        // …and an admin every admin tool (NativeAdminMenuParityTest)
        self::assertGreaterThan(10, $crawler->filter('[data-testid="native-more-admin"] a')->count());
    }

    /**
     * The position of each part in the page's markup (-1 when missing)
     *
     * @param list<string> $testIds
     * @return list<int>
     */
    private function order(Crawler $page, array $testIds): array
    {
        $html = (string) $page->html();

        return array_map(static fn (string $testId): int => ($position = strpos($html, 'data-testid="' . $testId . '"')) === false ? -1 : $position, $testIds);
    }

    /**
     * @return list<string>
     */
    private function linkedRoutes(Crawler $crawler): array
    {
        self::assertResponseIsSuccessful();
        $router = self::getContainer()->get(RouterInterface::class);
        $routes = [];

        foreach ($crawler->filter('a[href^="/"]') as $link) {
            assert($link instanceof \DOMElement);
            $path = (string) parse_url($link->getAttribute('href'), PHP_URL_PATH);

            try {
                $match = $router->match(rawurldecode($path));
            } catch (RoutingException) {
                continue;
            }

            $name = $match['_canonical_route'] ?? $match['_route'];
            $routes[] = is_string($name) ? $name : '';
        }

        return $routes;
    }

    /**
     * The routes linked by the web header (phase 1b: the bar, the utility row with the key menu's list, the avatar panel's
     * list, the tab bar, the ☰ dialog and its parts), the footer and the older shells' header and menu.
     *
     * @return list<string>
     */
    private function routesOfTheWebChrome(): array
    {
        $templates = [
            '_site_header.html.twig',
            '_web_tab_bar.html.twig',
            '_site_menu_dialog.html.twig',
            '_site_menu/_main_tiles.html.twig',
            '_site_menu/_learn_chips.html.twig',
            '_site_menu/_help_links.html.twig',
            '_feedback_link.html.twig',
            '_account_menu_items.html.twig',
            '_account_menu_macros.html.twig',
            '_account_menu_panel.html.twig',
            '_admin_menu_items.html.twig',
            '_footer.html.twig',
            'native/_legacy_header.html.twig',
            'native/_legacy_account_dropdown.html.twig',
            'native/_menu_items.html.twig',
        ];
        $sources = '';

        foreach ($templates as $template) {
            self::assertFileExists(self::ROOT . '/templates/' . $template, 'A part of the web chrome moved - point this test at it');
            $sources .= file_get_contents(self::ROOT . '/templates/' . $template);
        }

        preg_match_all("/path\\('([a-z0-9_]+)'/", $sources, $paths);
        preg_match_all("/route: '([a-z0-9_]+)'/", (string) file_get_contents(self::ROOT . '/templates/_legal_links.html.twig'), $legal);

        self::assertContains('ladder', $paths[1], 'The web chrome links the leaderboards - a sign the sources above are still the chrome');

        return array_values(array_unique([...$paths[1], ...$legal[1]]));
    }
}
