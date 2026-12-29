<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Message\StartFreeTrial;
use SpeedPuzzling\Web\Services\OnlineEventPages;
use SpeedPuzzling\Web\Services\PhoneBar;
use SpeedPuzzling\Web\Tests\Controller\Native\NativeChromeTest;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\OverridesFeatureFlagEnv;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\FreeTrialSource;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Exception\ExceptionInterface as RoutingException;
use Symfony\Component\Routing\RouterInterface;

/**
 * The website's bar on a phone (docs/design-system/phone-bar.md): who has it on which page, what its places open, and that
 * nothing the header of before held is lost.
 */
final class PhoneBarTest extends WebTestCase
{
    use OverridesFeatureFlagEnv;

    private const array PLACES = ['hub', 'puzzles', 'puzzle_add', 'players', 'me'];

    protected function tearDown(): void
    {
        $this->restoreFeatureFlagEnv();
        parent::tearDown();
    }

    public function testTheSwitchSaysWhoHasIt(): void
    {
        foreach (['nobody' => [false, false, false], 'admins' => [false, false, true], 'everybody' => [true, true, true], 'yes' => [false, false, false]] as $setting => $expected) {
            foreach ([null, PlayerFixture::PLAYER_REGULAR, PlayerFixture::PLAYER_ADMIN] as $i => $player) {
                $page = $this->browser($setting, $player)->request('GET', '/en/faq');
                self::assertResponseIsSuccessful();
                self::assertCount($expected[$i] ? 1 : 0, $page->filter('nav.phone-bar'), $setting . ' ' . $player);
                self::assertCount($expected[$i] ? 1 : 0, $page->filter('body.has-phone-bar'), $setting . ' ' . $player);
            }
        }

        // Switched off, a page has not a word of it
        self::assertStringNotContainsString('phone-', (string) $this->browser('nobody')->request('GET', '/en/faq')->filter('header')->html());
    }

    public function testTheAppsHaveTheirOwn(): void
    {
        $browser = $this->browser('everybody', PlayerFixture::PLAYER_ADMIN);
        $browser->request('GET', '/en/faq', server: ['HTTP_USER_AGENT' => NativeChromeTest::ios('button', 'auth-state', 'top-bar')]);

        self::assertStringNotContainsString('phone-bar', (string) $browser->getResponse()->getContent());
    }

    /** The online events, the displays, the Results desk and the participants sheet keep every pixel until March 2027 */
    public function testNoBarOnThePagesThatStayAsTheyAre(): void
    {
        $this->browser('everybody');
        $container = self::getContainer();
        $requests = $container->get(RequestStack::class);
        $bar = $container->get(PhoneBar::class);
        $routes = $container->get(OnlineEventPages::class)->routesStayingLight();
        self::assertContains('results_desk', $routes);
        self::assertGreaterThan(20, count($routes));

        foreach ([...array_fill_keys($routes, false), 'faq' => true] as $route => $expected) {
            $requests->push(new Request(attributes: ['_route' => $route . '.en', '_canonical_route' => $route]));
            self::assertSame($expected, $bar->isOn(), $route);
            $requests->pop();
        }
    }

    /** The pages with something unsaved ask before a Turbo visit (profile_form_controller.js, organizer_leave_guard.js) */
    public function testALeavingPageCanAsk(): void
    {
        $page = $this->browser('everybody', PlayerFixture::PLAYER_REGULAR)->request('GET', '/en/edit-profile');

        self::assertCount(5, $page->filter('nav.phone-bar a[href]'));
        self::assertGreaterThan(8, $page->filter('#navbarCollapse a[href]')->count());
        self::assertCount(0, $page->filter('nav.phone-bar, #navbarCollapse')->filter('[data-turbo="false"], a[target]'));
    }

    public function testItsPlacesAndTheLitOne(): void
    {
        $guest = $this->browser('everybody');

        foreach (['/en/puzzle' => 'puzzles', '/en/events' => 'players', '/en/me' => 'me', '/en/faq' => null] as $address => $lit) {
            $page = $guest->request('GET', $address);
            self::assertResponseIsSuccessful();
            self::assertSame(self::PLACES, $this->routes($page->filter('.phone-bar a')));
            self::assertSame($lit === null ? [] : [$lit], $this->routes($page->filter('.phone-bar a[aria-current]')), $address);
        }

        self::assertCount(1, $guest->request('GET', '/en/me')->filter('.phone-bar a[aria-current="page"]'));
        self::assertCount(1, $guest->request('GET', '/en/events')->filter('.phone-bar a[aria-current="true"]'));

        // A player's own face with the level ring
        $page = $this->browser('everybody', PlayerFixture::PLAYER_REGULAR)->request('GET', '/en/me');
        self::assertCount(1, $page->filter('.phone-bar .xp-avatar-ring .lb-avatar'));
        self::assertCount(1, $page->filter('.native-menu-me .xp-avatar-ring .lb-avatar'));
    }

    public function testAGuestSignsInOrCreatesAnAccountOnMe(): void
    {
        $page = $this->browser('everybody')->request('GET', '/en/me');
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('X-Robots-Tag', 'noindex');

        self::assertStringEndsWith('?return=/en/me', (string) $page->filter('[data-testid="native-gate-sign-in"]')->attr('href'));
        self::assertSame(['register'], $this->routes($page->filter('[data-testid="native-gate-register"]')));
        self::assertSame(['register'], $this->routes($page->filter('.phone-only a')->first()));
        self::assertSame(['my_profile'], $this->routes($page->filter('a.phone-sign-in')));
    }

    public function testInTheAppsTheAddressLeadsToTheirOwnPage(): void
    {
        $browser = $this->browser('everybody', PlayerFixture::PLAYER_REGULAR);
        $browser->request('GET', '/en/me', server: ['HTTP_USER_AGENT' => NativeChromeTest::ios('button', 'auth-state', 'top-bar')]);

        self::assertResponseRedirects('/native/en/you');
    }

    /** Membership is on Me for every player of the website, in an app that does not sell only for a member and without a trial */
    public function testMembershipAndTheTrial(): void
    {
        $browser = $this->browser('everybody', PlayerFixture::PLAYER_REGULAR);
        $tiles = $browser->request('GET', '/en/me')->filter('[data-testid="native-you-account"]');

        self::assertCount(1, $tiles->filter('a[href="/en/membership"]'));
        self::assertCount(0, $tiles->filter('.native-menu-tile-pill'));
        self::assertContains('affiliate_dashboard', $this->routes($tiles->filter('a')));
        self::assertCount(0, $tiles->filter('.dropdown-item'));

        $app = $browser->request('GET', '/native/en/you', server: ['HTTP_USER_AGENT' => NativeChromeTest::ios('button', 'auth-state', 'top-bar')]);
        self::assertCount(0, $app->filter('[data-testid="native-you-account"] a[href="/en/membership"], .native-menu-tile-pill, .xp-avatar-ring'));

        self::getContainer()->get(MessageBusInterface::class)->dispatch(new StartFreeTrial(PlayerFixture::PLAYER_REGULAR, FreeTrialSource::MembershipPage));
        self::assertSame('Trial', $browser->request('GET', '/en/me')->filter('[data-testid="native-you-account"] a[href="/en/membership"] .native-menu-tile-pill')->text());

        // On trial a player is a member: the app shows the page of the membership, without a word about the trial
        $app = $browser->request('GET', '/native/en/you', server: ['HTTP_USER_AGENT' => NativeChromeTest::ios('button', 'auth-state', 'top-bar')]);
        self::assertSame('Membership', $app->filter('[data-testid="native-you-account"] a[href="/en/membership"]')->text());
    }

    /** Every link of the header a phone had before is in the bar, in the header that goes with it, in its ☰ or on Me */
    public function testNothingOfThePhonesHeaderIsLost(): void
    {
        self::getContainer()->get(Connection::class)->executeStatement('UPDATE player SET moderator_since = ' . TestClock::SQL_NOW . ' WHERE id = :id', ['id' => PlayerFixture::PLAYER_WITH_STRIPE]);

        foreach ([null, PlayerFixture::PLAYER_REGULAR, PlayerFixture::PLAYER_WITH_STRIPE, PlayerFixture::PLAYER_ADMIN] as $player) {
            $old = $this->browser('nobody', $player)->request('GET', '/en/faq');
            $before = $this->routes($old->filter('header .topbar a, header .navbar-toolbar > .navbar-tool a, header .navbar-toolbar > a.navbar-tool, header .navbar-collapse a, header .navbar-brand'));

            $browser = $this->browser('everybody', $player);
            $page = $browser->request('GET', '/en/faq');
            $now = $this->routes($page->filter('.phone-bar a, header .navbar-toolbar > .navbar-tool:first-child, header a.phone-sign-in, header .desk-shared a, header .navbar-collapse a, header .navbar-brand'));
            $me = $browser->request('GET', '/en/me');
            $now = [...$now, ...$this->routes($me->filter('main a'))];

            if ($player === PlayerFixture::PLAYER_WITH_STRIPE || $player === PlayerFixture::PLAYER_ADMIN) {
                self::assertContains('native_moderation', $now);
                $now = [...$now, ...$this->routes($browser->request('GET', '/native/en/moderation')->filter('main a'))];
                self::assertResponseIsSuccessful();
            }

            // The first row of Me opens the profile itself
            $now = str_replace('player_profile', 'my_profile', $now);
            self::assertGreaterThan(12, count($before));
            self::assertSame([], array_values(array_diff($before, $now)), 'Lost for ' . ($player ?? 'a guest'));

            // The five other languages, as links to this page
            self::assertCount(5, $page->filter('.phone-languages a[href]'));
        }
    }

    private function browser(string $setting, null|string $player = null): KernelBrowser
    {
        $this->overrideFeatureFlagEnvValue('PHONE_BAR_WEB', $setting);
        self::ensureKernelShutdown();
        $browser = self::createClient();

        if ($player !== null) {
            TestingLogin::asPlayer($browser, $player);
        }

        return $browser;
    }

    /** @return list<string> */
    private function routes(Crawler $links): array
    {
        $router = self::getContainer()->get(RouterInterface::class);
        $routes = [];

        foreach ($links as $link) {
            assert($link instanceof \DOMElement);
            $path = (string) parse_url($link->getAttribute('href'), PHP_URL_PATH);

            if ($path === '') {
                continue;
            }

            try {
                $match = $router->match($path);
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
