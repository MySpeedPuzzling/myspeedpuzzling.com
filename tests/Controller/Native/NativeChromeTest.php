<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Native;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\EventSubscriber\NativeAppMinimumVersionSubscriber;
use SpeedPuzzling\Web\Query\GetConversations;
use SpeedPuzzling\Web\Services\PlatformDetector;
use SpeedPuzzling\Web\Tests\DataFixtures\ConversationFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OfficialResultsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\OneThingPageAssertions;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\BellCount;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Twig\Environment;

/**
 * The apps' native chrome on the server side (docs/features/mobile-apps/native-chrome.md): what a shell advertising a
 * component gets, what an older shell (TestFlight 1.0.0: `social-sign-in` only) keeps, and the web unchanged.
 */
final class NativeChromeTest extends WebTestCase
{
    use OneThingPageAssertions;

    public const string WEB = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.0 Mobile/15E148 Safari/604.1';

    /** The first TestFlight build */
    public const string IOS_1_0_0 = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Mobile/15E148 MySpeedPuzzling iOS/1.0.0; Hotwire Native iOS; Turbo Native iOS; bridge-components: [social-sign-in]';

    public static function ios(string ...$components): string
    {
        return 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Mobile/15E148 MySpeedPuzzling iOS/1.1.0; Hotwire Native iOS; Turbo Native iOS; bridge-components: [' . implode(' ', $components) . ']';
    }

    public static function android(string ...$components): string
    {
        return 'MySpeedPuzzling Android/1.1.0; Hotwire Native Android; Turbo Native Android; bridge-components: [' . implode(' ', $components) . ']; Mozilla/5.0 (Linux; Android 15; Pixel 8; wv) AppleWebKit/537.36 (KHTML, like Gecko) Version/4.0 Chrome/131.0.0.0 Mobile Safari/537.36';
    }

    public function testTheAuthStateIsReportedOnlyToAShellThatListens(): void
    {
        $browser = self::createClient();

        $browser->request('GET', '/en/faq', server: ['HTTP_USER_AGENT' => self::WEB]);
        self::assertSelectorNotExists('[data-controller="native-auth-state"]');

        $browser->request('GET', '/en/faq', server: ['HTTP_USER_AGENT' => self::IOS_1_0_0]);
        self::assertSelectorNotExists('[data-controller="native-auth-state"]');

        foreach ([self::ios('social-sign-in', 'auth-state'), self::android('auth-state')] as $userAgent) {
            $crawler = $browser->request('GET', '/en/faq', server: ['HTTP_USER_AGENT' => $userAgent]);
            self::assertSame('false', $crawler->filter('[data-controller="native-auth-state"]')->attr('data-native-auth-state-signed-in-value'));
        }

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $crawler = $browser->request('GET', '/en/faq', server: ['HTTP_USER_AGENT' => self::ios('auth-state')]);
        self::assertSame('true', $crawler->filter('[data-controller="native-auth-state"]')->attr('data-native-auth-state-signed-in-value'));
    }

    public function testTheUpdatePageIsOffByDefault(): void
    {
        $browser = self::createClient();
        $browser->request('GET', '/en/faq', server: ['HTTP_USER_AGENT' => self::IOS_1_0_0]);

        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('[data-testid="native-update-required"]');
    }

    public function testVersionComparison(): void
    {
        self::assertTrue(NativeAppMinimumVersionSubscriber::isTooOld('1.0.0', '1.1.0'));
        self::assertTrue(NativeAppMinimumVersionSubscriber::isTooOld('1.9', '1.10'));
        self::assertTrue(NativeAppMinimumVersionSubscriber::isTooOld(null, '1.0.0'));
        self::assertFalse(NativeAppMinimumVersionSubscriber::isTooOld('1.1.0', '1.1.0'));
        self::assertFalse(NativeAppMinimumVersionSubscriber::isTooOld('2.0.0', '1.1.0'));

        // The build number never reaches the version comparison (NATIVE_APP_MIN_BUILD_* is its own - below)
        $withBuild = 'Mozilla/5.0 (iPhone) MySpeedPuzzling iOS/1.0.0; build/1116; Hotwire Native iOS; Turbo Native iOS; bridge-components: []';
        self::assertFalse(NativeAppMinimumVersionSubscriber::isTooOld(PlatformDetector::appVersion($withBuild), '1.0.0'));
        self::assertTrue(NativeAppMinimumVersionSubscriber::isTooOld(PlatformDetector::appVersion($withBuild), '1.0.1'));
    }

    public function testBuildComparison(): void
    {
        self::assertTrue(NativeAppMinimumVersionSubscriber::isBuildTooOld('1123', '1200'));
        self::assertTrue(NativeAppMinimumVersionSubscriber::isBuildTooOld('999', '1000'), 'Numbers, not strings');
        self::assertTrue(NativeAppMinimumVersionSubscriber::isBuildTooOld(null, '1200'), 'A binary from before the build token');
        self::assertFalse(NativeAppMinimumVersionSubscriber::isBuildTooOld('1200', '1200'));
        self::assertFalse(NativeAppMinimumVersionSubscriber::isBuildTooOld('10000', '1200'));
        self::assertFalse(NativeAppMinimumVersionSubscriber::isBuildTooOld(null, ''), 'Off without a minimum build');
        self::assertFalse(NativeAppMinimumVersionSubscriber::isBuildTooOld('1', '1.2'), 'A minimum that is no number counts as off');
    }

    /**
     * NATIVE_APP_MIN_BUILD_ANDROID (R3-4): one bad build of a version gets the update page; the JSON the shells and the
     * widgets fetch stays JSON
     */
    public function testAMinimumBuildTargetsOneBuildAndLeavesTheShellsJsonAlone(): void
    {
        $previous = $_SERVER['NATIVE_APP_MIN_BUILD_ANDROID'] ?? null;
        $_SERVER['NATIVE_APP_MIN_BUILD_ANDROID'] = '1200';
        $android = static fn (string $build): string => 'MySpeedPuzzling Android/1.0.0; ' . $build . 'Hotwire Native Android; Turbo Native Android; bridge-components: []; Mozilla/5.0 (Linux; Android 15; Pixel 8; wv)';

        try {
            $browser = self::createClient();

            $page = $browser->request('GET', '/en/faq', server: ['HTTP_USER_AGENT' => $android('build/1123; ')]);
            self::assertResponseIsSuccessful();
            self::assertSaysOneThing($page, 'native-update-required', 'Please update the app', 'market://details?id=com.myspeedpuzzling.app');

            $browser->request('GET', '/en/faq', server: ['HTTP_USER_AGENT' => $android('')]);
            self::assertSelectorExists('[data-testid="native-update-required"]', 'A binary without the build token is older');

            // The fixed build of the same version, iOS (no minimum build) and the web are untouched
            foreach ([$android('build/1200; '), self::ios('auth-state'), self::WEB] as $userAgent) {
                $browser->request('GET', '/en/faq', server: ['HTTP_USER_AGENT' => $userAgent]);
                self::assertSelectorNotExists('[data-testid="native-update-required"]');
            }

            // What the shells and the widgets fetch: JSON, never the update page
            $browser->request('GET', '/native/widget/community_v1.json', server: ['HTTP_USER_AGENT' => 'MySpeedPuzzling Android/1.0.0; widget']);
            self::assertResponseIsSuccessful();
            self::assertResponseHeaderSame('Content-Type', 'application/json');
            $browser->request('GET', '/native/path-configuration/android_v1.json', server: ['HTTP_USER_AGENT' => $android('build/1123; ')]);
            self::assertResponseIsSuccessful();
            self::assertResponseHeaderSame('Content-Type', 'application/json');
            $browser->request('GET', '/native/widget/open', server: ['HTTP_USER_AGENT' => $android('build/1123; ')]);
            self::assertResponseRedirects();
        } finally {
            if ($previous === null) {
                unset($_SERVER['NATIVE_APP_MIN_BUILD_ANDROID']);
            } else {
                $_SERVER['NATIVE_APP_MIN_BUILD_ANDROID'] = $previous;
            }
        }
    }

    public function testAnOldAppGetsTheUpdatePageAndKeepsTheLegalPages(): void
    {
        $previous = $_SERVER['NATIVE_APP_MIN_VERSION_IOS'] ?? null;
        $_SERVER['NATIVE_APP_MIN_VERSION_IOS'] = '1.1.0';

        try {
            $browser = self::createClient();

            $browser->request('GET', '/en/faq', server: ['HTTP_USER_AGENT' => self::IOS_1_0_0]);
            self::assertResponseIsSuccessful();
            self::assertSelectorExists('[data-testid="native-update-required"]');
            self::assertSelectorExists('a[href="itms-apps://apps.apple.com/app/id6841723655"]');

            $browser->request('GET', '/en/privacy-policy', server: ['HTTP_USER_AGENT' => self::IOS_1_0_0]);
            self::assertSelectorNotExists('[data-testid="native-update-required"]');

            // A current version, Android (no minimum set) and the web are untouched
            foreach ([self::ios('auth-state'), self::android(), self::WEB] as $userAgent) {
                $browser->request('GET', '/en/faq', server: ['HTTP_USER_AGENT' => $userAgent]);
                self::assertSelectorNotExists('[data-testid="native-update-required"]');
            }
        } finally {
            if ($previous === null) {
                unset($_SERVER['NATIVE_APP_MIN_VERSION_IOS']);
            } else {
                $_SERVER['NATIVE_APP_MIN_VERSION_IOS'] = $previous;
            }
        }
    }
    public function testAShellWithNativeButtonsGetsNoWebHeader(): void
    {
        $browser = self::createClient();

        $web = $browser->request('GET', '/en/faq', server: ['HTTP_USER_AGENT' => self::WEB]);
        self::assertCount(1, $web->filter('header.sticky-top'), 'control: the web header');
        self::assertCount(0, $web->filter('[data-testid="native-nav-buttons"]'));
        self::assertNull($web->filter('html')->attr('class'), 'the web has no app class');

        $old = $browser->request('GET', '/en/faq', server: ['HTTP_USER_AGENT' => self::IOS_1_0_0]);
        self::assertCount(1, $old->filter('header.sticky-top'), 'an older shell keeps the slim header');
        self::assertCount(0, $old->filter('[data-testid="native-nav-buttons"]'));

        foreach ([self::ios('button'), self::android('button')] as $userAgent) {
            $app = $browser->request('GET', '/en/faq', server: ['HTTP_USER_AGENT' => $userAgent]);
            self::assertCount(0, $app->filter('header'));
            // A page without buttons still sends its (empty) list
            self::assertCount(1, $app->filter('[data-testid="native-nav-buttons"]'));
            self::assertCount(0, $app->filter('[data-native-nav-buttons-target="button"]'));
        }
    }

    public function testTheTabRootsHaveTheirButtons(): void
    {
        $browser = self::createClient();
        $app = ['HTTP_USER_AGENT' => self::ios('button')];

        self::assertSame(['account', 'search'], $this->buttons($browser->request('GET', '/native/en/welcome', server: $app)));
        self::assertSame(['account', 'scan'], $this->buttons($browser->request('GET', '/en/puzzle', server: $app)));
        self::assertSame(['account'], $this->buttons($browser->request('GET', '/en/puzzlers', server: $app)), 'a guest has no messages');
        self::assertSame(['account', 'more'], $this->buttons($browser->request('GET', '/native/en/sign-in/profile', server: $app)));
        self::assertSame([], $this->buttons($browser->request('GET', '/en/faq', server: $app)), 'a pushed page: Back, no avatar');

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $hub = $browser->request('GET', '/en/hub', server: $app);
        self::assertSame(['account', 'search', 'notifications'], $this->buttons($hub));
        self::assertSame('standard', $hub->filter('[data-testid="native-nav-buttons"]')->attr('data-native-nav-buttons-layout-value'));
        self::assertSame('left', $hub->filter('[data-id="account"]')->attr('data-side'));
        self::assertSame('J', $hub->filter('[data-id="account"]')->attr('data-initials'));
        self::assertStringEndsWith('/img/flags/cz.png', (string) $hub->filter('[data-id="account"]')->attr('data-image-url'), 'no photo: the flag, the letter only without a country');
        self::assertSame(['account', 'messages'], $this->buttons($browser->request('GET', '/en/puzzlers', server: $app)));
        self::assertSame(['account', 'share'], $this->buttons($browser->request('GET', '/en/player-profile/' . PlayerFixture::PLAYER_REGULAR, server: $app)));
        self::assertSame([], $this->buttons($browser->request('GET', '/en/player-profile/' . PlayerFixture::PLAYER_WITH_FAVORITES, server: $app)), 'someone else\'s profile');
    }

    /**
     * The top bar of Jan's decision (2026-12-02) for shells advertising `top-bar`: no title among the buttons; on the five
     * tab roots the logo (to Home, natively), Search, Messages + Notifications (signed in) or Sign in (a guest), and
     * the menu ☰ rightmost - the More page as a sheet. Every other page: Back + the same actions (v5); sheets none.
     */
    public function testTheTopBarOfShellsThatAdvertiseIt(): void
    {
        $browser = self::createClient();
        $app = ['HTTP_USER_AGENT' => self::android('button', 'auth-state', 'top-bar')];

        foreach (['/native/en/welcome', '/en/puzzle', '/en/puzzlers', '/native/en/sign-in/add', '/native/en/sign-in/profile'] as $tabRoot) {
            $crawler = $browser->request('GET', $tabRoot, server: $app);
            self::assertSame(['home', 'search', 'account', 'menu'], $this->buttons($crawler), $tabRoot . ' (guest)');
            self::assertSame('no-title', $crawler->filter('[data-testid="native-nav-buttons"]')->attr('data-native-nav-buttons-layout-value'), $tabRoot);
            self::assertSame('home', $crawler->filter('[data-id="home"]')->attr('data-tab'));
            self::assertSame('logo', $crawler->filter('[data-id="home"]')->attr('data-style'));
            self::assertStringEndsWith('/native/en/menu', (string) $crawler->filter('[data-id="menu"]')->attr('href'));
        }

        // v5: a pushed page has the same actions - only the left differs (the shell's Back instead of the logo)
        $faq = $browser->request('GET', '/en/faq', server: $app);
        self::assertSame(['search', 'account', 'menu'], $this->buttons($faq), 'a pushed page: Back + the same actions');
        self::assertSame('no-title', $faq->filter('[data-testid="native-nav-buttons"]')->attr('data-native-nav-buttons-layout-value'));
        // Sheets keep their own close control and no actions
        self::assertSame([], $this->buttons($browser->request('GET', '/login', server: $app)), 'the sign-in sheet');
        self::assertSame([], $this->buttons($browser->request('GET', '/native/en/menu', server: $app)), 'the menu sheet');

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        foreach (['/en/hub', '/en/puzzle', '/en/puzzlers', '/en/player-profile/' . PlayerFixture::PLAYER_REGULAR, '/en/puzzle-add'] as $tabRoot) {
            $crawler = $browser->request('GET', $tabRoot, server: $app);
            self::assertSame(['home', 'search', 'messages', 'notifications', 'menu'], $this->buttons($crawler), $tabRoot);
        }
        self::assertSame(['search', 'messages', 'notifications', 'menu'], $this->buttons($browser->request('GET', '/en/player-profile/' . PlayerFixture::PLAYER_WITH_FAVORITES, server: $app)), 'someone else\'s profile');
        self::assertSame(['search', 'messages', 'notifications', 'menu'], $this->buttons($browser->request('GET', '/en/puzzle-add/' . PuzzleFixture::PUZZLE_500_01, server: $app)), 'a form for one puzzle is pushed');

        // The Profile tab's icon: the player's initial (and picture, without a photo the flag) through auth-state - only for such a shell
        $hub = $browser->request('GET', '/en/hub', server: $app);
        self::assertSame('J', $hub->filter('[data-controller="native-auth-state"]')->attr('data-native-auth-state-initials-value'));
        self::assertStringEndsWith('/img/flags/cz.png', (string) $hub->filter('[data-controller="native-auth-state"]')->attr('data-native-auth-state-avatar-value'));
        $old = $browser->request('GET', '/en/hub', server: ['HTTP_USER_AGENT' => self::android('button', 'auth-state')]);
        self::assertNull($old->filter('[data-controller="native-auth-state"]')->attr('data-native-auth-state-initials-value'));
    }

    /**
     * The page's name in the bar once its heading is gone (Jan 2026-12-28, native-chrome.md "The page's name in the
     * bar"): only for shells advertising `page-name`, and only on inner pages.
     */
    public function testThePagesNameForShellsThatAdvertiseIt(): void
    {
        $browser = self::createClient();
        $asks = static fn (string $url, string $agent): int => $browser->request('GET', $url, server: ['HTTP_USER_AGENT' => $agent])->filter('[data-controller="native-page-name"]')->count();
        $app = self::ios('button', 'auth-state', 'top-bar', 'page-name');

        self::assertSame(1, $asks('/en/faq', $app));
        self::assertSame(1, $asks('/en/faq', self::android('button', 'auth-state', 'top-bar', 'page-name')));
        $short = static fn (string $url): null|string => $browser->request('GET', $url, server: ['HTTP_USER_AGENT' => $app])->filter('[data-controller="native-page-name"]')->attr('data-native-page-name-short-value');
        self::assertSame('FAQ', $short('/en/faq'), 'a long heading: the short name of the page');
        self::assertNull($short('/en/marketplace'), 'a short one is read from the page');
        // A person's name is only ever read from the heading, where a private player is masked
        // (a private player's statistics send a visitor to the profile)
        foreach (
            [
            '/en/player-profile/' . PlayerFixture::PLAYER_PRIVATE,
            '/en/player-results/' . PlayerFixture::PLAYER_PRIVATE,
            '/en/player-profile/' . PlayerFixture::PLAYER_REGULAR,
            '/en/player-results/' . PlayerFixture::PLAYER_REGULAR,
            '/en/player-statistics/' . PlayerFixture::PLAYER_REGULAR,
            ] as $playerPage
        ) {
            self::assertNull($short($playerPage), $playerPage);
        }
        self::assertSame(0, $asks('/en/faq', self::ios('button', 'auth-state', 'top-bar')), 'the installed apps');
        self::assertSame(0, $asks('/en/faq', 'Mozilla/5.0'), 'the web');
        self::assertSame(0, $asks('/en/puzzle/' . PuzzleFixture::PUZZLE_500_01, $app), 'its own strip under the bar shows the name');

        foreach (['/native/en/welcome', '/en/puzzle', '/en/puzzlers', '/native/en/sign-in/add', '/native/en/sign-in/profile'] as $firstPage) {
            self::assertSame(0, $asks($firstPage, $app), $firstPage . ' (guest)');
        }
        foreach (['/login', '/native/en/menu', '/native/en/search'] as $sheet) {
            self::assertSame(0, $asks($sheet, $app), $sheet);
        }

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        foreach (['/en/hub', '/en/puzzle', '/en/puzzlers', '/native/en/you', '/en/puzzle-add'] as $firstPage) {
            self::assertSame(0, $asks($firstPage, $app), $firstPage);
        }
        self::assertSame(1, $asks('/en/puzzle-add/' . PuzzleFixture::PUZZLE_500_01, $app), 'a form for one puzzle is pushed');
        self::assertSame(1, $asks('/en/player-profile/' . PlayerFixture::PLAYER_REGULAR, $app), 'the own profile is opened from "You"');
        // An online event's own pages stay as they are until March 2027
        self::assertSame(0, $asks('/en/round-stopwatch/' . OfficialResultsFixture::ROUND_GROUP_A, $app));
    }

    /**
     * The navigation drawer (Jan 2026-12-11, native-chrome.md "Navigation drawer"): an Android shell advertising
     * `nav-drawer` gets the ☰ as a leading button on every page - the shell shows it as the navigation icon with the
     * logo after it on a tab's first screen and right after Back on a pushed one - with TalkBack's "Open navigation
     * menu". A shell without the name never gets a leading ☰: it would draw it as an action on the right.
     */
    public function testTheNavigationDrawerOfShellsThatAdvertiseIt(): void
    {
        $browser = self::createClient();
        $drawer = ['HTTP_USER_AGENT' => self::android('button', 'auth-state', 'top-bar', 'nav-badges', 'nav-drawer')];

        foreach (['/native/en/welcome', '/en/puzzle', '/en/faq'] as $url) {
            $crawler = $browser->request('GET', $url, server: $drawer);
            $menu = $crawler->filter('[data-id="menu"]');
            self::assertSame('left', $menu->attr('data-side'), $url);
            self::assertSame('drawer', $menu->attr('data-style'), $url);
            self::assertSame('Open navigation menu', $menu->attr('data-title'), $url);
            self::assertStringEndsWith('/native/en/menu', (string) $menu->attr('href'));
        }
        // The tab roots keep the logo (the shell puts it after the ☰), a pushed page has none - Back is there
        self::assertSame(['home', 'search', 'account', 'menu'], $this->buttons($browser->request('GET', '/en/puzzle', server: $drawer)));
        self::assertSame(['search', 'account', 'menu'], $this->buttons($browser->request('GET', '/en/faq', server: $drawer)));
        // Sheets and the drawer itself: no buttons
        self::assertSame([], $this->buttons($browser->request('GET', '/native/en/menu', server: $drawer)));

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        self::assertSame(['home', 'search', 'messages', 'notifications', 'menu'], $this->buttons($browser->request('GET', '/en/hub', server: $drawer)));
        $czech = $browser->request('GET', '/hub', server: $drawer);
        self::assertSame('Otevřít navigační menu', $czech->filter('[data-id="menu"]')->attr('data-title'));

        // Every shell without the name: the ☰ on the right, as before
        foreach ([self::android('button', 'auth-state', 'top-bar', 'nav-badges'), self::ios('button', 'auth-state', 'top-bar', 'nav-badges'), self::ios('button', 'auth-state', 'top-bar', 'nav-badges', 'nav-drawer')] as $agent) {
            $menu = $browser->request('GET', '/en/hub', server: ['HTTP_USER_AGENT' => $agent])->filter('[data-id="menu"]');
            self::assertSame('right', $menu->attr('data-side'), $agent);
            self::assertNull($menu->attr('data-style'), $agent);
            self::assertSame('More', $menu->attr('data-title'), $agent);
        }
    }

    /**
     * Unread badges on Messages and Notifications (Jan 2026-12-03: a new message showed no mark on his iPhone): a shell
     * advertising `nav-badges` gets plain icons and the counts - the same queries as the web header - in hidden
     * targets the Mercure stream replaces; a guest gets none; an older top-bar shell keeps the unread icons.
     */
    public function testTheTopBarCarriesUnreadBadges(): void
    {
        $browser = self::createClient();
        $app = ['HTTP_USER_AGENT' => self::ios('button', 'auth-state', 'top-bar', 'nav-badges')];

        $guest = $browser->request('GET', '/en/puzzle', server: $app);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $guest->filter('[data-native-nav-buttons-target="badge"]'), 'a guest has no badges');
        self::assertNull($guest->filter('[data-testid="native-nav-buttons"]')->attr('data-native-nav-buttons-unread-counts-url-value'));

        // News about the player - the finishes of puzzlers they follow are not in the number
        self::getContainer()->get(Connection::class)->executeStatement(
            "INSERT INTO notification (id, player_id, type, notified_at) VALUES (:id, :player, 'UnlistedPuzzlesFound', " . TestClock::SQL_NOW . ')',
            ['id' => Uuid::uuid7()->toString(), 'player' => PlayerFixture::PLAYER_WITH_FAVORITES],
        );
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_FAVORITES);
        $getConversations = self::getContainer()->get(GetConversations::class);
        $messages = $getConversations->countUnreadForPlayer(PlayerFixture::PLAYER_WITH_FAVORITES);
        self::assertGreaterThan(0, $messages, 'fixture: the player has unread messages');

        foreach (['/en/hub', '/en/faq'] as $url) {
            $page = $browser->request('GET', $url, server: $app);
            self::assertResponseIsSuccessful();
            self::assertSame((string) $messages, $page->filter('#native-nav-badge-messages')->attr('value'), $url);
            self::assertSame('1', $page->filter('#native-nav-badge-notifications')->attr('value'), $url);
            self::assertSame('bubble.left.and.bubble.right', $page->filter('[data-id="messages"]')->attr('data-ios-image'), 'the badge is the mark - no filled icon');
            self::assertSame('bell', $page->filter('[data-id="notifications"]')->attr('data-ios-image'));
            self::assertSame('messages', $page->filter('[data-id="messages"]')->attr('data-android-image'));
            self::assertSame('Messages, unread: %count%', $page->filter('[data-id="messages"]')->attr('data-badge-label'));
            self::assertSame('Notifications, new for you: %count%', $page->filter('[data-id="notifications"]')->attr('data-badge-label'));
            self::assertSame('Notifications, new finishes', $page->filter('[data-id="notifications"]')->attr('data-dot-label'), 'the dot\'s spoken label');
            self::assertContains($page->filter('#native-nav-badge-notifications')->attr('data-dot'), ['0', '1'], 'the bell says whether its dot is on');
            self::assertNull($page->filter('#native-nav-badge-messages')->attr('data-dot'), 'Messages has no dot: the shell keeps what it has');
            self::assertSame('/native/unread-counts', $page->filter('[data-testid="native-nav-buttons"]')->attr('data-native-nav-buttons-unread-counts-url-value'));
        }

        // The notifications page has just marked everything read: its bar says 0, like the web header
        $page = $browser->request('GET', '/en/notifications', server: $app);
        self::assertResponseIsSuccessful();
        self::assertSame('0', $page->filter('#native-nav-badge-notifications')->attr('value'));
        self::assertSame('0', $page->filter('#native-nav-badge-notifications')->attr('data-dot'), 'nothing new: no dot either');

        // The foreground refresh answers the same counts (the notifications are read now)
        $browser->request('GET', '/native/unread-counts', server: $app);
        self::assertResponseIsSuccessful();
        self::assertSame(['messages' => $messages, 'notifications' => 0, 'newFinishes' => false], json_decode((string) $browser->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR));
        self::assertStringContainsString('no-store', (string) $browser->getResponse()->headers->get('Cache-Control'));

        // A top-bar shell without badges keeps the unread icons
        $old = $browser->request('GET', '/en/hub', server: ['HTTP_USER_AGENT' => self::android('button', 'auth-state', 'top-bar')]);
        self::assertCount(0, $old->filter('[data-native-nav-buttons-target="badge"]'));
        self::assertSame('messages_unread', $old->filter('[data-id="messages"]')->attr('data-android-image'));
        self::assertNull($old->filter('[data-id="messages"]')->attr('data-badge-label'));
    }

    /**
     * Message requests count on the Messages badge (Jan 2026-12-03) - the web header and the apps the same number;
     * answering the request takes it off: declined at once, accepted once the conversation is opened (the redirect
     * after accepting does that).
     */
    #[DataProvider('answers')]
    public function testAnsweringAMessageRequestTakesItOffTheBadge(string $answer): void
    {
        $app = ['HTTP_USER_AGENT' => self::ios('button', 'auth-state', 'top-bar', 'nav-badges')];
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $count = static function () use ($browser, $app): int {
            $hub = $browser->request('GET', '/en/hub', server: $app);
            self::assertResponseIsSuccessful();

            return (int) $hub->filter('#native-nav-badge-messages')->attr('value');
        };

        $before = $count();
        $web = $browser->request('GET', '/en/hub', server: ['HTTP_USER_AGENT' => self::WEB]);
        self::assertSame((string) $before, trim($web->filter('#unread-badge-container .navbar-tool-label')->text()), 'the web header counts the same');

        // CONVERSATION_PENDING: WITH_STRIPE's request to REGULAR
        $browser->request('POST', '/en/messages/' . ConversationFixture::CONVERSATION_PENDING . '/' . $answer, server: $app);
        self::assertResponseRedirects();
        $browser->followRedirect();
        self::assertSame($before - 1, $count(), $answer);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function answers(): iterable
    {
        yield 'declined' => ['ignore'];
        yield 'accepted, then opened by the redirect' => ['accept'];
    }

    public function testTheUnreadCountsOfAGuestAreNothing(): void
    {
        $browser = self::createClient();
        $browser->request('GET', '/native/unread-counts', server: ['HTTP_USER_AGENT' => self::ios('button', 'top-bar', 'nav-badges')]);
        self::assertResponseStatusCodeSame(204);
    }

    /** The live update: the Mercure stream of a new or read message also replaces the apps' hidden count */
    public function testTheUnreadStreamCarriesTheAppsCount(): void
    {
        self::bootKernel();
        $html = self::getContainer()->get(Environment::class)->render('messaging/_unread_badge_stream.html.twig', ['count' => 3]);

        self::assertStringContainsString('target="unread-badge-container"', $html, 'the web header as before');
        self::assertSame(1, substr_count($html, 'ci-mail'), 'the letter, for the page of an online event');
        self::assertSame(1, substr_count($html, 'navbar-tool-icon own-icon'), 'our own sign, for every other page');
        self::assertStringContainsString('<turbo-stream action="replace" target="native-nav-badge-messages">', $html);
        self::assertStringContainsString('<data hidden id="native-nav-badge-messages" value="3" data-native-nav-buttons-target="badge" data-for="messages"></data>', $html);
    }

    /**
     * From 100 on "99+" like the bell; the pages of online events keep the number itself. The stream does not know whose page it
     * reaches and carries both (_own-icons.scss shows the page's own).
     */
    public function testManyMessagesReadLikeTheBell(): void
    {
        self::bootKernel();
        $twig = self::getContainer()->get(Environment::class);
        $number = static fn (string $html): Crawler => new Crawler($html)->filter('#messages-number');

        $page = $number($twig->render('messaging/_unread_badge.html.twig', ['count' => 123]));
        self::assertSame('99+', trim($page->text()));
        self::assertStringContainsString('navbar-tool-label-wide', (string) $page->attr('class'));

        $online = $number($twig->render('messaging/_unread_badge.html.twig', ['count' => 123, 'links_as_before' => true]));
        self::assertSame('123', trim($online->text()));
        self::assertStringNotContainsString('navbar-tool-label-wide', (string) $online->attr('class'));

        $stream = $twig->render('messaging/_unread_badge_stream.html.twig', ['count' => 123]);
        self::assertStringContainsString('<span class="messages-number-exact">123</span><span class="messages-number-short">99+</span>', $stream);
    }

    /**
     * The website's letter: a number only with something new. The live update is rendered in the sender's request, so it
     * names no words, only the elements on the reader's page that hold them.
     */
    #[DataProvider('letters')]
    public function testTheLetterShowsANumberOnlyWithSomethingNew(int $count, bool $hidden, string $name): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $page = $browser->request('GET', '/hub', server: ['HTTP_USER_AGENT' => self::WEB]);
        self::assertResponseIsSuccessful();

        $html = self::getContainer()->get(Environment::class)->render('messaging/_unread_badge.html.twig', ['count' => $count]);
        $letter = new Crawler($html);
        self::assertSame($hidden, $letter->filter('.navbar-tool-label')->attr('hidden') !== null);
        self::assertStringNotContainsString('Messages', $html, 'the words of whoever sent the message');

        $words = array_map(
            static fn (string $id): string => trim(($id === 'messages-number' ? $letter : $page)->filter('#' . $id)->text()),
            explode(' ', (string) $letter->filter('a')->attr('aria-labelledby')),
        );
        self::assertSame($name, implode(' ', $words));
    }

    /**
     * @return iterable<string, array{int, bool, string}>
     */
    public static function letters(): iterable
    {
        yield 'nothing new' => [0, true, 'Zprávy'];
        yield 'one new message' => [1, false, 'Zprávy, nové pro tebe: 1'];
        yield 'as many as the round number holds' => [99, false, 'Zprávy, nové pro tebe: 99'];
        yield 'more, like the bell' => [100, false, 'Zprávy, nové pro tebe: 99+'];
    }

    /** The live bell (MercureNotifier::notifyNotificationsCountChanged()) also carries the apps' dot for new finishes */
    public function testTheLiveBellCarriesTheAppsDot(): void
    {
        self::bootKernel();
        $twig = self::getContainer()->get(Environment::class);

        $finishes = $twig->render('notifications/_unread_count_stream.html.twig', ['bell' => new BellCount(0, true)]);
        self::assertStringContainsString('<data hidden id="native-nav-badge-notifications" value="0" data-native-nav-buttons-target="badge" data-for="notifications" data-dot="1"></data>', $finishes);

        $news = $twig->render('notifications/_unread_count_stream.html.twig', ['bell' => new BellCount(2, false)]);
        self::assertStringContainsString('<data hidden id="native-nav-badge-notifications" value="2" data-native-nav-buttons-target="badge" data-for="notifications" data-dot="0"></data>', $news);
    }

    public function testTheOtherTopBarLayoutsAreOneSwitchAway(): void
    {
        $previous = $_SERVER['NATIVE_TOP_BAR_VARIANT'] ?? null;

        try {
            $_SERVER['NATIVE_TOP_BAR_VARIANT'] = '2';
            $browser = self::createClient();
            TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
            $hub = $browser->request('GET', '/en/hub', server: ['HTTP_USER_AGENT' => self::ios('button')]);
            self::assertSame('search', $hub->filter('[data-testid="native-nav-buttons"]')->attr('data-native-nav-buttons-layout-value'));
            self::assertSame(['account', 'search', 'notifications'], $this->buttons($hub));
            self::assertSame('center', $hub->filter('[data-id="search"]')->attr('data-side'));
            self::ensureKernelShutdown();

            $_SERVER['NATIVE_TOP_BAR_VARIANT'] = '3';
            $browser = self::createClient();
            TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
            $hub = $browser->request('GET', '/en/hub', server: ['HTTP_USER_AGENT' => self::ios('button')]);
            self::assertSame('large-title', $hub->filter('[data-testid="native-nav-buttons"]')->attr('data-native-nav-buttons-layout-value'));
            self::assertSame(['search', 'notifications', 'account'], $this->buttons($hub), 'the avatar last');
            self::assertSame('right', $hub->filter('[data-id="account"]')->attr('data-side'));
        } finally {
            if ($previous === null) {
                unset($_SERVER['NATIVE_TOP_BAR_VARIANT']);
            } else {
                $_SERVER['NATIVE_TOP_BAR_VARIANT'] = $previous;
            }
        }
    }

    /**
     * @return list<string>
     */
    private function buttons(\Symfony\Component\DomCrawler\Crawler $crawler): array
    {
        self::assertResponseIsSuccessful();

        return array_values(array_map(
            static fn (\DOMNode $node): string => $node instanceof \DOMElement ? $node->getAttribute('data-id') : '',
            iterator_to_array($crawler->filter('[data-native-nav-buttons-target="button"]')),
        ));
    }
}
