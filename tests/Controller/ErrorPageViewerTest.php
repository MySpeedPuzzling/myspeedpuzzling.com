<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Twig\Environment;

/**
 * An address no route knows is refused before anybody's sign-in is read (ViewerIsKnown). Its page speaks neither to a guest nor to
 * a player ("Me" leads both on), tells the apps nothing about the sign-in, and costs neither a session nor a query. The kernel without debug makes
 * the real error page, not Symfony's own.
 */
final class ErrorPageViewerTest extends WebTestCase
{
    /** No route at all, a wrong method, and an address without any sign-in (the `stateless` firewall) */
    private const array NOBODY_KNOWS = ['/en/there-is-no-such-page' => ['GET', 404], '/compare/launcher-aside' => ['GET', 405], '/sitemap-of-nothing' => ['GET', 404]];

    /** The route is there, the puzzle is not: refused after the sign-in was read */
    private const string NO_SUCH_PUZZLE = '/en/puzzle/018d0000-ffff-7000-8000-00000000dead';

    private const string GUEST = 'header a[href="/register"], header a[href="/en/my-profile"], .phone-menu .side-menu-guest, .footer-newsletter';
    private const string PLAYER = 'header .navbar-avatar-toggle';
    private const string SIGN_IN_FOR_THE_APPS = 'meta[name="msp-native-auth"], [data-controller="native-auth-state"], [data-controller="native-widget"], [data-id="account"]';
    private const string APP = 'MySpeedPuzzling %1$s/1.4.0; Hotwire Native %1$s; Turbo Native %1$s; bridge-components: [auth-state widget button top-bar nav-badges page-name search]';

    public function testAPageMadeBeforeTheSignInWasReadSpeaksToNobody(): void
    {
        $browser = $this->browser();

        foreach (['guest', 'player'] as $viewer) {
            if ($viewer === 'player') {
                TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
            }

            foreach (self::NOBODY_KNOWS as $url => [$method, $status]) {
                $page = $this->open($browser, $url, $status, method: $method);
                self::assertCount(0, $page->filter(self::GUEST), "$viewer $url");
                self::assertCount(0, $page->filter(self::PLAYER), "$viewer $url");
                // In place of both, on a tablet and on a computer: the phone bar's "Me", without a menu
                self::assertSame(['Me', 'Me'], $page->filter('header .navbar-tool[href="/en/me"], header .desk-word--me')->each(static fn (Crawler $me): string => trim($me->text())), "$viewer $url");
                self::assertGreaterThan(0, $page->filter('header a[href="/en/search"]')->count(), "$viewer $url: the rest of the header stays");
            }
        }
    }

    public function testAPageMadeAfterItKnowsBoth(): void
    {
        $browser = $this->browser();
        $guest = $this->open($browser, self::NO_SUCH_PUZZLE, 404);
        self::assertGreaterThan(0, $guest->filter('header a[href="/register"]')->count());
        self::assertCount(1, $guest->filter('.footer-newsletter'));

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $player = $this->open($browser, self::NO_SUCH_PUZZLE, 404);
        // Their own menu leads to the profile, where a guest's "Sign in" leads too
        self::assertCount(0, $player->filter('header a[href="/register"], .footer-newsletter'));
        self::assertCount(1, $player->filter(self::PLAYER));
    }

    /** The words of the page, of the bar and the addresses in it. Our Czech addresses begin without a language: those stay English */
    public function testItSpeaksTheLanguageItsAddressBeginsWith(): void
    {
        $browser = $this->browser();
        $languages = [
            '/de/gibt-es-nicht' => ['de', 'Seite nicht gefunden', '/de/zentrale'],
            '/ja/nothing' => ['ja', 'ページが見つかりません', '/ja/%E3%83%8F%E3%83%96'],
            '/cs/neni' => ['cs', 'Stránka nenalezena', '/hub'],
            '/en/there-is-no-such-page' => ['en', 'Page not found', '/en/hub'],
            '/takova-stranka-neni' => ['en', 'Page not found', '/en/hub'],
            '/design/nothing' => ['en', 'Page not found', '/en/hub'],
        ];

        foreach ($languages as $url => [$language, $title, $home]) {
            $browser->request('GET', $url, server: ['HTTP_USER_AGENT' => 'Mozilla/5.0', 'HTTP_ACCEPT_LANGUAGE' => 'fr']);

            self::assertSame(404, $browser->getResponse()->getStatusCode(), $url);
            $page = $browser->getCrawler();
            self::assertSame($language, $page->filter('html')->attr('lang'), $url);
            self::assertSame($title, trim($page->filter('h1')->text()), $url);
            self::assertSame($home, $page->filter('header .desk-words > .desk-word')->attr('href'), $url);
        }
    }

    /** "Signed out" would start every other tab over and drop what was typed there; the bar still gets the page's name */
    public function testTheAppsAreNotToldThatSomebodySignedOut(): void
    {
        $browser = $this->browser();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        foreach (['iOS', 'Android'] as $platform) {
            $app = sprintf(self::APP, $platform);
            $lost = $this->open($browser, '/en/there-is-no-such-page', 404, $app);
            self::assertCount(0, $lost->filter(self::SIGN_IN_FOR_THE_APPS), $platform);
            self::assertCount(1, $lost->filter('[data-controller="native-page-name"]'), $platform);
            self::assertSame('Page not found', trim($lost->filter('h1')->text()), $platform);
            self::assertCount(1, $lost->filter('[data-controller="native-nav-buttons"] [data-id="search"]'), $platform);

            $known = $this->open($browser, self::NO_SUCH_PUZZLE, 404, $app);
            self::assertSame('in', $known->filter('meta[name="msp-native-auth"]')->attr('content'), $platform);
            self::assertSame('true', $known->filter('[data-controller="native-auth-state"]')->attr('data-native-auth-state-signed-in-value'), $platform);
        }
    }

    /** Most of these addresses are asked for by bots */
    public function testItCostsNoSessionAndNoQuery(): void
    {
        $browser = $this->browser();
        $this->open($browser, '/en/there-is-no-such-page', 404);

        self::assertFalse(self::getContainer()->get(Connection::class)->isConnected(), 'the database was asked');
        self::assertSame([], $browser->getResponse()->headers->getCookies());
        self::assertFalse($browser->getRequest()->hasSession() && $browser->getRequest()->getSession()->isStarted());
    }

    /** A kernel without debug never looks whether a template has changed since it was compiled: here it does */
    private function browser(): KernelBrowser
    {
        $browser = self::createClient(['debug' => false]);
        $browser->disableReboot();
        self::getContainer()->get(Environment::class)->enableAutoReload();

        return $browser;
    }

    private function open(KernelBrowser $browser, string $url, int $status, string $userAgent = 'Mozilla/5.0', string $method = 'GET'): Crawler
    {
        $page = $browser->request($method, $url, server: ['HTTP_USER_AGENT' => $userAgent]);
        self::assertSame($status, $browser->getResponse()->getStatusCode(), $url);

        return $page;
    }
}
