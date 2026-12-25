<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Native;

use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Routing\RouterInterface;

/**
 * The apps carry the web header's shield menu (moderators and admins - Jan 2026-12-06: "admins don't see every menu item
 * the website shows them"): the same items from the same list (_admin_menu_items.html.twig), drawn in the ☰ sheet as
 * "Moderation" (the queues and the guide) and, for admins, "Admin" (every admin tool), each queue with the web's count
 * badge. This fails when a route is in the web's menu but not in the app's for the same person, or the other way round.
 *
 * A "time reviewer" is no role of its own: REVIEW_SUSPICIOUS_TIMES (SuspiciousResultsVoter) is granted to the same
 * people as PUZZLE_MODERATION_ACCESS (admins and community moderators), so the moderator covers it.
 */
final class NativeAdminMenuParityTest extends WebTestCase
{
    private const string WEB = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Safari/537.36';

    private const string ADMIN_TOOLS = '[data-testid="native-more-admin"]';
    private const string MODERATION = '[data-testid="native-more-moderation"]';

    /** @return iterable<string, array{string, string}> */
    public static function surfaces(): iterable
    {
        yield 'the ☰ sheet of a top-bar shell' => ['/native/en/menu', NativeChromeTest::ios('button', 'auth-state', 'top-bar')];
        yield 'the More page of an older shell' => ['/native/en/more', NativeChromeTest::android('button')];
    }

    #[DataProvider('surfaces')]
    public function testAnAdminHasEveryItemOfTheWebMenu(string $page, string $userAgent): void
    {
        // What a moderator sees is "Moderation" for an admin too, the rest is "Admin"
        $moderatorsItems = $this->webMenu($this->signedIn(PlayerFixture::PLAYER_WITH_STRIPE, moderator: true));

        $browser = $this->signedIn(PlayerFixture::PLAYER_ADMIN);
        $web = $this->webMenu($browser);
        self::assertContains('admin_revenue', $web, 'The admin\'s web menu lost its admin tools - the fixture or the selector changed');

        $sheet = $browser->request('GET', $page, server: ['HTTP_USER_AGENT' => $userAgent]);
        self::assertResponseIsSuccessful();

        $moderation = $this->routes($sheet->filter(self::MODERATION . ' a'));
        $admin = $this->routes($sheet->filter(self::ADMIN_TOOLS . ' a'));

        $this->assertSameItems($web, [...$moderation, ...$admin]);
        self::assertSame(array_values(array_intersect($web, $moderation)), $moderation, 'The Moderation tiles keep the web menu\'s order');
        self::assertSame(array_values(array_intersect($web, $admin)), $admin, 'The Admin tiles keep the web menu\'s order');
        self::assertSame($moderatorsItems, $moderation);
        self::assertNotEmpty($admin);
        $this->assertSameBadges($browser, $sheet);
    }

    #[DataProvider('surfaces')]
    public function testAModeratorHasTheirQueuesAndNoAdminTools(string $page, string $userAgent): void
    {
        $browser = $this->signedIn(PlayerFixture::PLAYER_WITH_STRIPE, moderator: true);
        $web = $this->webMenu($browser);
        self::assertNotContains('admin_vouchers', $web);
        self::assertContains('admin_time_verification', $web, 'REVIEW_SUSPICIOUS_TIMES - the moderators\' time verification queue');

        $sheet = $browser->request('GET', $page, server: ['HTTP_USER_AGENT' => $userAgent]);
        self::assertResponseIsSuccessful();

        self::assertCount(0, $sheet->filter(self::ADMIN_TOOLS), 'A moderator sees no admin tools');
        $moderation = $this->routes($sheet->filter(self::MODERATION . ' a'));
        $this->assertSameItems($web, $moderation);
        self::assertSame($web, $moderation, 'The Moderation tiles keep the web menu\'s order');
        $this->assertSameBadges($browser, $sheet);
    }

    #[DataProvider('surfaces')]
    public function testAPlayerAndAGuestSeeNone(string $page, string $userAgent): void
    {
        $browser = $this->signedIn(PlayerFixture::PLAYER_REGULAR);
        self::assertSame([], $this->webMenu($browser));
        $sheet = $browser->request('GET', $page, server: ['HTTP_USER_AGENT' => $userAgent]);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $sheet->filter(self::MODERATION));
        self::assertCount(0, $sheet->filter(self::ADMIN_TOOLS));
        self::assertCount(0, $sheet->filter('[data-admin-menu-item], [data-testid^="queue-count-"]'));

        self::ensureKernelShutdown();
        $guest = self::createClient();
        $sheet = $guest->request('GET', $page, server: ['HTTP_USER_AGENT' => $userAgent]);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $sheet->filter('[data-admin-menu-item]'));
    }

    /** Every page of the menu opens in the apps for whom it is shown - none is #[NotInNativeApp], each in the app layout */
    public function testEveryPageOfTheMenuOpensInTheApps(): void
    {
        $userAgent = NativeChromeTest::ios('button', 'auth-state', 'top-bar');

        foreach ([PlayerFixture::PLAYER_ADMIN => false, PlayerFixture::PLAYER_WITH_STRIPE => true] as $player => $moderator) {
            $browser = $this->signedIn($player, $moderator);
            $sheet = $browser->request('GET', '/native/en/menu', server: ['HTTP_USER_AGENT' => $userAgent]);
            $links = $sheet->filter('[data-admin-menu-item]');
            self::assertGreaterThan(5, $links->count());

            foreach ($links as $link) {
                assert($link instanceof \DOMElement);
                $href = $link->getAttribute('href');
                $page = $browser->request('GET', $href, server: ['HTTP_USER_AGENT' => $userAgent]);
                self::assertResponseIsSuccessful(sprintf('%s in the app', $href));
                // The apps' layout: no web header in a shell with native bar buttons, the snapshot meta every app layout keeps
                self::assertCount(0, $page->filter('header.sticky-top'), sprintf('%s shows the web header in the app', $href));
                self::assertCount(1, $page->filter('meta[name="turbo-cache-control"]'), $href);
            }
        }
    }

    private function signedIn(string $player, bool $moderator = false): KernelBrowser
    {
        self::ensureKernelShutdown();
        $browser = self::createClient();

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
     * The routes of the web header's shield menu, in its order
     *
     * @return list<string>
     */
    private function webMenu(KernelBrowser $browser): array
    {
        $web = $browser->request('GET', '/en/faq', server: ['HTTP_USER_AGENT' => self::WEB]);
        self::assertResponseIsSuccessful();

        return $this->routes($this->keyMenu($web)->filter('a.dropdown-item'));
    }

    /** The web header's shield menu (the topbar's other dropdowns - language… - are not it) */
    private function keyMenu(Crawler $page): Crawler
    {
        $key = $page->filter('.topbar .dropdown-toggle > i.topbar-moderation');

        if ($key->count() === 0) {
            return $key;
        }

        $dropdown = $key->closest('.dropdown');
        self::assertNotNull($dropdown);

        return $dropdown->filter('.dropdown-menu');
    }

    /**
     * @param list<string> $web
     * @param list<string> $app
     */
    private function assertSameItems(array $web, array $app): void
    {
        self::assertNotEmpty($web);
        $sortedWeb = $web;
        $sortedApp = $app;
        sort($sortedWeb);
        sort($sortedApp);

        self::assertSame(
            $sortedWeb,
            $sortedApp,
            sprintf(
                'The web\'s shield menu and the app\'s menu differ - both render _admin_menu_items.html.twig. Only on the web: [%s], only in the app: [%s]',
                implode(', ', array_diff($web, $app)),
                implode(', ', array_diff($app, $web)),
            ),
        );
    }

    /** Every count badge of the web menu is on its tile, with the same number and colour */
    private function assertSameBadges(KernelBrowser $browser, Crawler $sheet): void
    {
        $sheetBadges = $this->badges($sheet->filter(self::MODERATION . ', ' . self::ADMIN_TOOLS));

        $web = $browser->request('GET', '/en/faq', server: ['HTTP_USER_AGENT' => self::WEB]);
        $webBadges = $this->badges($this->keyMenu($web));

        self::assertNotEmpty($webBadges);
        self::assertSame($webBadges, $sheetBadges, 'The app\'s tiles show other queue counts than the web\'s shield menu');
    }

    /** @return array<string, array{string, bool}> test id => [count, waiting (warning colour)] */
    private function badges(Crawler $menu): array
    {
        $badges = [];

        foreach ($menu->filter('[data-testid^="queue-count-"]') as $badge) {
            assert($badge instanceof \DOMElement);
            $badges[$badge->getAttribute('data-testid')] = [trim($badge->textContent), str_contains($badge->getAttribute('class'), 'bg-warning')];
        }

        ksort($badges);

        return $badges;
    }

    /** @return list<string> */
    private function routes(Crawler $links): array
    {
        $router = self::getContainer()->get(RouterInterface::class);
        $routes = [];

        foreach ($links as $link) {
            assert($link instanceof \DOMElement);
            $match = $router->match((string) parse_url($link->getAttribute('href'), PHP_URL_PATH));
            $route = $match['_canonical_route'] ?? $match['_route'] ?? '';
            assert(is_string($route));
            $routes[] = $route;
        }

        return $routes;
    }
}
