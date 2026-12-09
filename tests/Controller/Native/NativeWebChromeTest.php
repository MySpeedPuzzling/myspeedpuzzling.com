<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Native;

use PHPUnit\Framework\Attributes\DataProvider;
use SpeedPuzzling\Web\Tests\ConfiguresSocialLoginProviders;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\GoldenFile;
use SpeedPuzzling\Web\Tests\NativeAppPurchaseCanaryTest;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\OauthProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * The website's chrome inside the native apps (docs/features/mobile-apps/README.md "Web chrome in the apps"): short
 * titles for the native bar, a slim header without what the tab bar already offers, no social sign-in until the
 * system-browser hand-off exists (D8) - and the web unchanged.
 */
final class NativeWebChromeTest extends WebTestCase
{
    use ConfiguresSocialLoginProviders;
    use GoldenFile;

    private const string WEB_USER_AGENT = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.0 Mobile/15E148 Safari/604.1';

    protected function tearDown(): void
    {
        $this->restoreSocialLoginEnv();

        parent::tearDown();
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function apps(): iterable
    {
        foreach (NativeAppPurchaseCanaryTest::APP_USER_AGENTS as $app => $userAgent) {
            yield $app => [$userAgent];
        }
    }

    #[DataProvider('apps')]
    public function testTheAppsGetShortTitles(string $userAgent): void
    {
        $browser = self::createClient();

        $browser->request('GET', '/en/puzzle', server: ['HTTP_USER_AGENT' => self::WEB_USER_AGENT]);
        self::assertSame('Jigsaw Puzzle Database & Solve Times – MySpeedPuzzling', $this->title($browser), 'control: the web title');

        // A tab root is titled like its tab
        $browser->request('GET', '/en/puzzle', server: ['HTTP_USER_AGENT' => $userAgent]);
        self::assertSame('Puzzles', $this->title($browser));

        $browser->request('GET', '/de/zentrale', server: ['HTTP_USER_AGENT' => $userAgent]);
        self::assertSame('Start', $this->title($browser));

        // Any other page: no site name, only what comes before the first " – "
        $browser->request('GET', '/en/faq', server: ['HTTP_USER_AGENT' => $userAgent]);
        self::assertSame('Speed Puzzling FAQ', $this->title($browser));

        $browser->request('GET', '/en/player-profile/' . PlayerFixture::PLAYER_REGULAR, server: ['HTTP_USER_AGENT' => $userAgent]);
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('–', $this->title($browser));
        self::assertStringNotContainsString('MySpeedPuzzling', $this->title($browser));
    }

    #[DataProvider('apps')]
    public function testAGuestGetsASlimHeader(string $userAgent): void
    {
        $browser = self::createClient();

        $web = $browser->request('GET', '/en/faq', server: ['HTTP_USER_AGENT' => self::WEB_USER_AGENT]);
        // control: the web's own header since phase 1b (_site_header.html.twig, WebSiteHeaderTest)
        self::assertCount(1, $web->filter('header .topbar'), 'control: the web utility row');
        self::assertCount(1, $web->filter('header .site-logo'), 'control: the web logo');
        self::assertCount(1, $web->filter('header a[data-testid="header-register"][href="/register"]'), 'control: the web register button');
        self::assertCount(1, $web->filter('header a[data-testid="header-add"][href="/en/puzzle-add"]'), 'control: the web add button');
        self::assertCount(1, $web->filter('header [data-testid="site-places"] a[data-testid="place-home"]'), 'control: the web bar has Home');
        self::assertCount(1, $web->filter('[data-testid="web-tab-bar"]'), 'control: the web tab bar');
        self::assertCount(0, $web->filter('[data-testid="native-menu-feedback"]'));

        $app = $browser->request('GET', '/en/faq', server: ['HTTP_USER_AGENT' => $userAgent]);
        self::assertCount(1, $app->filter('header'));
        self::assertCount(0, $app->filter('[data-testid="web-tab-bar"], [data-testid="site-header"], [data-testid="site-menu"]'), 'never the web\'s tab bar, header or ☰ in an app');
        self::assertCount(0, $app->filter('header .topbar'), 'feedback and language moved into the menu');
        self::assertCount(0, $app->filter('header .navbar-brand'), 'the Home tab is the way home');
        self::assertCount(0, $app->filter('header a.navbar-tool[href="/register"], header a.navbar-tool[href="/en/my-profile"]'), 'the Profile tab signs in');
        self::assertCount(0, $app->filter('header a.navbar-tool[href="/en/puzzle-add"]'), 'the Add tab adds');
        self::assertCount(0, $app->filter('header a[href="/en/notifications"]'), 'no bell without an account');
        self::assertCount(1, $app->filter('header [data-action="click->global-search#toggleSearchBar"]'), 'search stays');
        self::assertCount(1, $app->filter('header .navbar-toggler'), 'the menu stays');
        self::assertCount(0, $app->filter('header .navbar-nav a[href="/en/hub"], header .navbar-nav a[href="/en/puzzle"]'), 'the tabs are not repeated');
        self::assertCount(1, $app->filter('header .navbar-nav a[href="/en/events"]'), 'the rest of the menu stays');
        self::assertCount(1, $app->filter('header [data-testid="native-menu-feedback"]'));
        self::assertCount(6, $app->filter('header [data-testid="native-menu-language"] a'), 'all six languages');
        self::assertCount(1, $app->filter('header [data-testid="native-menu-language"] a[href="/caste-dotazy"]'));
    }

    #[DataProvider('apps')]
    public function testAPlayerKeepsMessagesNotificationsAndTheirMenu(string $userAgent): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $app = $browser->request('GET', '/en/faq', server: ['HTTP_USER_AGENT' => $userAgent]);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $app->filter('header .topbar'), 'no topbar for a player');
        self::assertCount(1, $app->filter('header .navbar-avatar-toggle'), 'their own menu');
        self::assertGreaterThan(0, $app->filter('header a[href="/logout"]')->count(), 'sign out');
        self::assertGreaterThan(0, $app->filter('header a[href="/en/edit-profile"]')->count(), 'edit profile');
        self::assertCount(1, $app->filter('header [data-controller="notifications-dropdown"]'), 'the bell');
        self::assertCount(0, $app->filter('header .dropdown-menu a[href="/en/my-profile"]'), 'the Profile tab is their profile');
        self::assertCount(1, $app->filter('header [data-testid="native-menu-feedback"][data-turbo-frame="modal-frame"]'));
    }

    #[DataProvider('apps')]
    public function testModeratorsKeepTheirQueues(string $userAgent): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        $app = $browser->request('GET', '/en/faq', server: ['HTTP_USER_AGENT' => $userAgent]);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $app->filter('header .topbar'));
        self::assertCount(1, $app->filter('header .topbar a[href="/en/moderator-guide"]'));
        self::assertCount(0, $app->filter('header .topbar .topbar-feedback-label'), 'feedback lives in the menu');
    }

    #[DataProvider('apps')]
    public function testTheSignInModalHasNoHeader(string $userAgent): void
    {
        $browser = self::createClient();

        foreach (['/login', '/register', '/login-link'] as $url) {
            $app = $browser->request('GET', $url, server: ['HTTP_USER_AGENT' => $userAgent]);
            self::assertResponseIsSuccessful();
            self::assertCount(0, $app->filter('header'), $url);

            $web = $browser->request('GET', $url, server: ['HTTP_USER_AGENT' => self::WEB_USER_AGENT]);
            self::assertCount(1, $web->filter('header'), "control: {$url} on the web");
        }
    }

    #[DataProvider('apps')]
    public function testNoSocialSignInInTheApps(string $userAgent): void
    {
        $this->enableSocialLoginProvider(OauthProvider::Google, OauthProvider::Apple, OauthProvider::Microsoft, OauthProvider::Facebook);
        $browser = self::createClient();

        foreach (['/login', '/register'] as $url) {
            $web = $browser->request('GET', $url, server: ['HTTP_USER_AGENT' => self::WEB_USER_AGENT]);
            self::assertGreaterThan(0, $web->filter('a[href^="/login/social/"]')->count(), "control: {$url} on the web offers social sign-in");

            $app = $browser->request('GET', $url, server: ['HTTP_USER_AGENT' => $userAgent]);
            self::assertResponseIsSuccessful();
            self::assertCount(0, $app->filter('a[href^="/login/social/"]'), $url);
            self::assertCount(0, $app->filter('.auth-divider'), "{$url}: no 'or continue with' leading nowhere");
        }

        // /register opens the e-mail form at once - no "Continue with email" step in front of nothing
        $app = $browser->request('GET', '/register', server: ['HTTP_USER_AGENT' => $userAgent]);
        self::assertCount(0, $app->filter('#register-email[hidden]'));
        self::assertCount(0, $app->filter('.btn-email-signin'));

        // Connecting a provider to the account is web only too
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $web = $browser->request('GET', '/en/edit-profile', server: ['HTTP_USER_AGENT' => self::WEB_USER_AGENT]);
        self::assertGreaterThan(0, $web->filter('a[href^="/account/social/"]')->count(), 'control: the web connects providers');

        $app = $browser->request('GET', '/en/edit-profile', server: ['HTTP_USER_AGENT' => $userAgent]);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $app->filter('a[href^="/account/social/"]'));
    }

    /**
     * Shells without the native bar buttons (`button`) keep the header they always had, byte for byte (phase 1b,
     * docs/features/home-feed/phase-1b-navigation.md: "App items in the collapse (older builds): unchanged") - the web's
     * new header never reaches them. Recorded from the header before phase 1b.
     *
     * @return iterable<string, array{string, string, string|null}>
     */
    public static function legacyShells(): iterable
    {
        foreach (NativeAppPurchaseCanaryTest::APP_USER_AGENTS as $app => $userAgent) {
            yield "{$app} guest" => [strtolower($app) . '-guest', $userAgent, null];
            yield "{$app} player" => [strtolower($app) . '-player', $userAgent, PlayerFixture::PLAYER_REGULAR];
            yield "{$app} admin" => [strtolower($app) . '-admin', $userAgent, PlayerFixture::PLAYER_ADMIN];
        }
    }

    #[DataProvider('legacyShells')]
    public function testTheHeaderOfOlderShellsStaysAsItWas(string $golden, string $userAgent, null|string $player): void
    {
        $browser = self::createClient();

        if ($player !== null) {
            TestingLogin::asPlayer($browser, $player);
        }

        $browser->request('GET', '/en/faq', server: ['HTTP_USER_AGENT' => $userAgent]);
        self::assertResponseIsSuccessful();
        $html = (string) $browser->getResponse()->getContent();
        self::assertSame(1, preg_match('~<header class="sticky-top.*?</header>~s', $html, $header), 'The older shells keep their header');

        self::assertMatchesGoldenFile(__DIR__ . "/golden/legacy-header-{$golden}.html", $header[0], "The legacy header ({$golden})");
    }

    private function title(KernelBrowser $browser): string
    {
        return trim((new Crawler((string) $browser->getResponse()->getContent()))->filter('title')->text());
    }
}
