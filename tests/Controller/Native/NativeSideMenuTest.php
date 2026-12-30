<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Native;

use Doctrine\ORM\EntityManagerInterface;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Query\GetAdminQueueCounts;
use SpeedPuzzling\Web\Services\Native\NativeSideMenu;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\OverridesFeatureFlagEnv;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Routing\Exception\ExceptionInterface as RoutingException;
use Symfony\Component\Routing\RouterInterface;

/**
 * The apps' menu under the page (docs/features/mobile-apps/side-menu.md): what is in it for whom, its ☰ and switch, and that
 * nothing of today's menu is lost
 */
final class NativeSideMenuTest extends WebTestCase
{
    use OverridesFeatureFlagEnv;

    private const array SHELL = ['button', 'auth-state', 'top-bar', 'nav-badges', 'search', 'app-language'];

    /** Pages a tab begins with, never Add */
    private const array FIRST_PAGES = ['/en/hub', '/en/puzzle', '/en/puzzlers', '/native/en/you'];

    /** A line of today's menu => the page that links it now */
    private const array MOVED = [
        'puzzle_picker' => '/en/puzzle',
        'puzzle_brands' => '/en/puzzle',
        'artists' => '/en/puzzle',
        'multiscan' => '/en/puzzle',
        'puzzles_needing_improvement' => '/en/puzzle',
        'partner_finder' => '/en/puzzlers',
        'comparison' => '/en/puzzlers',
        'recent_activity' => '/en/puzzlers',
        'wjpc_hub' => '/en/puzzlers',
        'badges_overview' => '/en/puzzlers',
        'import_guide' => '/en/faq',
    ];

    protected function tearDown(): void
    {
        $this->restoreFeatureFlagEnv();
        parent::tearDown();
    }

    public function testTheAddressLeadsToTheMenuInThePlayersLanguage(): void
    {
        $browser = self::createClient();
        $browser->request('GET', '/native/side-menu', server: ['HTTP_USER_AGENT' => $this->ios(), 'HTTP_ACCEPT_LANGUAGE' => 'de']);

        self::assertResponseRedirects('/native/de/side-menu');
        self::assertStringContainsString('no-store', (string) $browser->getResponse()->headers->get('Cache-Control'));
        self::assertResponseHeaderSame('X-Robots-Tag', 'noindex');
    }

    public function testAGuestAPlayerAModeratorAndAnAdmin(): void
    {
        $guest = $this->menu($this->browser());
        self::assertCount(1, $guest->filter('[data-testid="side-menu-guest"]'));
        self::assertCount(0, $guest->filter('[data-testid="side-menu-moderation"]'));
        self::assertSame(['privacy_policy', 'terms_of_service', 'data_deletion'], $this->routes($guest->filter('[data-testid="side-menu-legal"]')));
        self::assertSame('out', $guest->filter('meta[name="msp-native-auth"]')->attr('content'));

        $player = $this->menu($this->browser(PlayerFixture::PLAYER_REGULAR));
        self::assertCount(0, $player->filter('[data-testid="side-menu-guest"]'));
        self::assertCount(0, $player->filter('[data-testid="side-menu-moderation"]'));
        self::assertSame(['events', 'msp_rating_ladder', 'marketplace', 'stopwatch'], $this->routes($player->filter('[data-testid="side-menu-shortcuts"]')));
        self::assertSame(['privacy_policy', 'terms_of_service', 'settings_delete_account'], $this->routes($player->filter('[data-testid="side-menu-legal"]')));
        self::assertSame('in', $player->filter('meta[name="msp-native-auth"]')->attr('content'));
        self::assertStringContainsString('1.1.0', $player->filter('[data-testid="side-menu-version"]')->text());

        foreach ([[PlayerFixture::PLAYER_WITH_STRIPE, false], [PlayerFixture::PLAYER_ADMIN, true]] as [$id, $isAdmin]) {
            $browser = $this->browser($id, moderator: !$isAdmin);
            $line = $this->menu($browser)->filter('[data-testid="side-menu-moderation"] a');
            self::assertSame(['native_moderation'], $this->routes($line->ancestors()->first()));

            // The number is the sum of those on the page it opens
            $page = $browser->request('GET', '/native/en/moderation', server: ['HTTP_USER_AGENT' => $this->ios()]);
            self::assertResponseIsSuccessful();
            $sum = array_sum($page->filter('[data-testid="native-moderation"] .label-count--unread')->each(static fn (Crawler $number): int => (int) $number->text()));
            self::assertGreaterThan(0, $sum);
            self::assertSame((string) $sum, $line->filter('.label-count--unread')->text());
            self::assertSame($sum, self::getContainer()->get(GetAdminQueueCounts::class)->forViewer($isAdmin)->waitingFor(true));
            self::assertCount($isAdmin ? 1 : 0, $page->filter('[data-testid="native-moderation-admin"]'));
        }
    }

    public function testInstagramAndGitHubCloseHelp(): void
    {
        $help = $this->menu($this->browser())->filter('[data-testid="side-menu-help"] a.menu-line');

        self::assertSame(['Instagram', 'GitHub'], array_slice($help->each(static fn (Crawler $line): string => $line->text()), -2));
        self::assertSame([
            'https://www.instagram.com/myspeedpuzzling/',
            'https://github.com/MySpeedPuzzling/myspeedpuzzling.com',
        ], array_slice($help->each(static fn (Crawler $line): string => (string) $line->attr('href')), -2));
        // The sign of a way out of the app, on these two only
        self::assertCount(2, $help->filter('.bi-box-arrow-up-right:last-child'));
        self::assertCount($help->count() - 2, $help->filter('.bi-chevron-right'));
    }

    public function testOnlyModeratorsOpenThePageModeration(): void
    {
        $browser = $this->browser(PlayerFixture::PLAYER_REGULAR);
        $browser->request('GET', '/native/en/moderation', server: ['HTTP_USER_AGENT' => $this->ios()]);

        self::assertResponseStatusCodeSame(403);
    }

    /**
     * It stays loaded behind the page and loads again after signing in: a message, an announcement or a live connection
     * of the page in front is not its own
     */
    public function testItTakesNothingFromThePageInFront(): void
    {
        $menu = $this->menu($this->browser(PlayerFixture::PLAYER_REGULAR));

        foreach (['turbo-stream-source', '[data-native-nav-buttons-target]', '[data-controller~="native-auth-state"]', '.modal', '.alert', 'header', 'footer'] as $selector) {
            self::assertCount(0, $menu->filter($selector), $selector);
        }

        // The language is chosen here, so the app hears of it here
        self::assertCount(1, $menu->filter('[data-controller="native-app-language"]'));

        // A normal page of the tab in front, also "Send feedback"
        self::assertCount(0, $menu->filter('a[data-turbo-frame], a[data-turbo], a[href^="/native/tab/"]'));
        self::assertSame('/en/feedback', $menu->filter('a[href*="feedback"]')->attr('href'));
    }

    public function testALanguageShowsTheMenuInIt(): void
    {
        $browser = $this->browser(PlayerFixture::PLAYER_REGULAR);
        $menu = $this->menu($browser);
        self::assertSame('English', $menu->filter('[data-testid="side-menu-language"] [aria-current]')->text());

        $button = $menu->filter('[data-testid="side-menu-language"] button[lang="de"]');
        $browser->request('POST', (string) $button->attr('formaction'), ['return' => $button->attr('value')], server: ['HTTP_USER_AGENT' => $this->ios()]);
        self::assertResponseRedirects('/native/de/side-menu', 303);

        $browser->request('GET', '/native/side-menu', server: ['HTTP_USER_AGENT' => $this->ios()]);
        self::assertResponseRedirects('/native/de/side-menu');
    }

    public function testNothingOfTodaysMenuIsLost(): void
    {
        $today = [];
        $now = [];

        foreach ([null, PlayerFixture::PLAYER_ADMIN] as $player) {
            $browser = $this->browser($player);
            $today = [...$today, ...$this->routes($browser->request('GET', '/native/en/menu', server: ['HTTP_USER_AGENT' => $this->ios()])->filter('[data-testid="native-more"]'))];
            $now = [...$now, ...$this->routes($this->menu($browser))];
        }

        $now = [...$now, ...$this->routes($browser->request('GET', '/native/en/moderation', server: ['HTTP_USER_AGENT' => $this->ios()])->filter('[data-testid="native-moderation"]'))];

        foreach (self::MOVED as $route => $page) {
            self::assertContains($route, $this->routes($browser->request('GET', $page, server: ['HTTP_USER_AGENT' => $this->ios()])->filter('#main-content')), "{$page} no longer links {$route}");
            $now[] = $route;
        }

        self::assertNotEmpty($today);
        self::assertSame([], array_values(array_diff(array_unique($today), $now)), 'In today\'s menu of the apps, but not in the menu under the page (native/side_menu.html.twig, SiteMenuGroup): add it, or say in MOVED which page links it');
    }

    /**
     * The ground has to be the one the app paints behind the clock, and each version paints its own
     */
    public function testOnlyAnAppThatDimsThePageMoreGetsTheLighterGround(): void
    {
        $first = NativeSideMenu::LIFTED_FROM_APP_VERSION;
        $browser = $this->browser();

        foreach (['1.4.0' => false, $first => true, '1.10.0' => true, '' => false] as $version => $isLifted) {
            foreach ([NativeChromeTest::ios(...self::SHELL), NativeChromeTest::android(...self::SHELL)] as $app) {
                $userAgent = (string) preg_replace('~MySpeedPuzzling (iOS|Android)/1\.1\.0;~', $version === '' ? '' : 'MySpeedPuzzling $1/' . $version . '; build/1842;', $app);
                $browser->request('GET', '/native/en/side-menu', server: ['HTTP_USER_AGENT' => $userAgent]);
                self::assertSelectorCount($isLifted ? 1 : 0, 'body.side-menu-page.is-lifted', $version . ': ' . $userAgent);
            }
        }
    }

    public function testTheButtonIsOnlyForAnAppThatShowsTheMenuWhileItsSwitchIsOn(): void
    {
        $shows = NativeChromeTest::ios(...[...self::SHELL, 'side-menu']);
        $showsAndroid = NativeChromeTest::android(...[...self::SHELL, 'nav-drawer', 'side-menu']);
        $older = NativeChromeTest::android(...[...self::SHELL, 'nav-drawer']);

        // As the switches stand in config/services.php: everybody, on both phones, and only in an app that can
        $browser = $this->browser(PlayerFixture::PLAYER_REGULAR);
        self::assertSame(['/native/en/side-menu', 'left', 'side-menu'], $this->menuButton($browser, '/en/hub', $shows));
        self::assertSame(['/native/en/side-menu', 'left', 'side-menu'], $this->menuButton($browser, '/en/hub', $showsAndroid));
        self::assertSame(['/native/en/menu', 'left', 'drawer'], $this->menuButton($browser, '/en/hub', $older));

        // For admins alone
        $this->overrideFeatureFlagEnvValue('SIDE_MENU_IOS', 'admins');
        $this->overrideFeatureFlagEnvValue('SIDE_MENU_ANDROID', 'admins');

        foreach ([PlayerFixture::PLAYER_REGULAR => false, PlayerFixture::PLAYER_ADMIN => true] as $player => $isAdmin) {
            $browser = $this->browser($player);
            self::assertSame($isAdmin ? ['/native/en/side-menu', 'left', 'side-menu'] : ['/native/en/menu', 'right', null], $this->menuButton($browser, '/en/hub', $shows));
            self::assertSame($isAdmin ? ['/native/en/side-menu', 'left', 'side-menu'] : ['/native/en/menu', 'left', 'drawer'], $this->menuButton($browser, '/en/hub', $showsAndroid));
            self::assertSame(['/native/en/menu', 'left', 'drawer'], $this->menuButton($browser, '/en/hub', $older));
        }

        // One switch per phone
        $this->overrideFeatureFlagEnvValue('SIDE_MENU_ANDROID', 'everybody');
        $browser = $this->browser(PlayerFixture::PLAYER_REGULAR);
        self::assertSame(['/native/en/menu', 'right', null], $this->menuButton($browser, '/en/hub', $shows));
        self::assertSame(['/native/en/side-menu', 'left', 'side-menu'], $this->menuButton($browser, '/en/hub', $showsAndroid));
        self::assertSame(['/native/en/menu', 'left', 'drawer'], $this->menuButton($browser, '/en/hub', $older));

        // Off again, and a word nobody knows: not even for an admin
        foreach (['nobody', 'yes'] as $setting) {
            $this->overrideFeatureFlagEnvValue('SIDE_MENU_IOS', $setting);
            self::assertSame(['/native/en/menu', 'right', null], $this->menuButton($this->browser(PlayerFixture::PLAYER_ADMIN), '/en/hub', $shows), $setting);
        }
    }

    public function testTheButtonStandsOnTheFirstPageOfATabAndNeverOnAdd(): void
    {
        $this->overrideFeatureFlagEnvValue('SIDE_MENU_IOS', 'everybody');
        $shows = NativeChromeTest::ios(...[...self::SHELL, 'side-menu']);
        $browser = $this->browser(PlayerFixture::PLAYER_REGULAR);

        foreach (self::FIRST_PAGES as $page) {
            self::assertSame(['/native/en/side-menu', 'left', 'side-menu'], $this->menuButton($browser, $page, $shows), $page);
            // The first one on the left, before the logo
            self::assertSame('menu', $browser->getCrawler()->filter('[data-native-nav-buttons-target="button"]')->first()->attr('data-id'), $page);
        }

        foreach (['/en/puzzle-add', '/en/faq', '/en/events', '/en/player-profile/' . PlayerFixture::PLAYER_REGULAR] as $page) {
            self::assertNull($this->menuButton($browser, $page, $shows), $page);
        }

        // A guest's first pages: Home and the way in on Me
        $guest = $this->browser();
        self::assertSame(['/native/en/side-menu', 'left', 'side-menu'], $this->menuButton($guest, '/native/en/welcome', $shows));
        self::assertSame(['/native/en/side-menu', 'left', 'side-menu'], $this->menuButton($guest, '/native/en/sign-in/profile', $shows));
        self::assertNull($this->menuButton($guest, '/native/en/sign-in/add', $shows));
    }

    /**
     * @return null|array{null|string, null|string, null|string} address, side, style
     */
    private function menuButton(KernelBrowser $browser, string $page, string $userAgent): null|array
    {
        $buttons = $browser->request('GET', $page, server: ['HTTP_USER_AGENT' => $userAgent])->filter('[data-native-nav-buttons-target="button"][data-id="menu"]');
        self::assertResponseIsSuccessful($page);
        self::assertLessThan(2, $buttons->count(), $page);

        return $buttons->count() === 0 ? null : [$buttons->attr('href'), $buttons->attr('data-side'), $buttons->attr('data-style')];
    }

    private function ios(): string
    {
        return NativeChromeTest::ios(...self::SHELL);
    }

    private function menu(KernelBrowser $browser): Crawler
    {
        $page = $browser->request('GET', '/native/en/side-menu', server: ['HTTP_USER_AGENT' => $this->ios()]);
        self::assertResponseIsSuccessful();

        return $page;
    }

    private function browser(null|string $player = null, bool $moderator = false): KernelBrowser
    {
        self::ensureKernelShutdown();
        $browser = self::createClient();

        if ($player === null) {
            return $browser;
        }

        if ($moderator) {
            $entityManager = self::getContainer()->get(EntityManagerInterface::class);
            $profile = $entityManager->find(Player::class, $player);
            self::assertNotNull($profile);
            $profile->moderatorSince = TestClock::now()->modify('-1 year');
            $entityManager->flush();
        }

        TestingLogin::asPlayer($browser, $player);

        return $browser;
    }

    /**
     * @return list<string>
     */
    private function routes(Crawler $page): array
    {
        $router = self::getContainer()->get(RouterInterface::class);
        $routes = [];

        foreach ($page->filter('a[href^="/"]') as $link) {
            assert($link instanceof \DOMElement);

            try {
                $match = $router->match(rawurldecode((string) parse_url($link->getAttribute('href'), PHP_URL_PATH)));
            } catch (RoutingException) {
                continue;
            }

            $route = $match['_canonical_route'] ?? $match['_route'] ?? '';
            assert(is_string($route));
            $routes[] = $route;
        }

        return $routes;
    }
}
