<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Native;

use PHPUnit\Framework\Attributes\DataProvider;
use SpeedPuzzling\Web\Services\Native\NativeSnapshotPolicy;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Routing\RouterInterface;

/**
 * The apps' page cache (docs/features/mobile-apps/native-chrome.md "Page cache", NativeSnapshotPolicy): in a shell that
 * advertises `top-bar` and `nav-badges`, exactly the class A and B pages say `turbo-cache-control: no-preview` (kept for
 * Back) and only the B pages (and the C pages of NativeSnapshotPolicy::REVISIT_ROUTES - NativeAccountNoticesTest) carry the
 * refresh meta, every other page `no-cache`; the web and older shells always `no-cache`, byte for byte as before. Every layout the apps can visit
 * carries the meta - the shells recognise our own pages by its name (BlockCheck.swift|kt) - or is listed with the
 * reason no app WebView visits it.
 */
final class NativeSnapshotCacheTest extends WebTestCase
{
    private const string TEMPLATES = __DIR__ . '/../../../templates';

    private const string NO_CACHE_META = '<meta name="turbo-cache-control" content="no-cache">';

    private const string BACK_ONLY_META = '<meta name="turbo-cache-control" content="no-preview">';

    /** base.html.twig: the policy decides (no-cache for the web and every page not in class A) */
    private const string POLICY_META = '<meta name="turbo-cache-control" content="{{ native_snapshot_cache_control() }}">';

    /** A shell with the page cache (the walked builds iOS 1159 / Android 1167 advertise all of these) */
    private const string IOS_CURRENT = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Mobile/15E148 MySpeedPuzzling iOS/1.0.0; build/1159; Hotwire Native iOS; Turbo Native iOS; bridge-components: [auth-state button top-bar nav-badges share haptic system-browser]';

    private const string ANDROID_CURRENT = 'MySpeedPuzzling Android/1.0.0; build/1167; Hotwire Native Android; Turbo Native Android; bridge-components: [auth-state button top-bar nav-badges overlay share haptic system-browser]; Mozilla/5.0 (Linux; Android 15; Pixel 8; wv) AppleWebKit/537.36 (KHTML, like Gecko) Version/4.0 Chrome/131.0.0.0 Mobile Safari/537.36';

    /** A top-bar shell without count badges: its unread icons come from the page itself */
    private const string IOS_WITHOUT_BADGES = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Mobile/15E148 MySpeedPuzzling iOS/1.0.0; Hotwire Native iOS; Turbo Native iOS; bridge-components: [auth-state button top-bar]';

    /** `nav-badges` without the top bar: the template draws no count badges then, the unread state is in the page */
    private const string IOS_BADGES_WITHOUT_TOP_BAR = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Mobile/15E148 MySpeedPuzzling iOS/1.0.0; Hotwire Native iOS; Turbo Native iOS; bridge-components: [auth-state button nav-badges]';

    /** Layout => why no app WebView ever visits it (so it has no snapshot to show) */
    public const array NOT_VISITED_IN_THE_APPS = [
        'puzzle_chess/copy.html.twig' => 'puzzle chess without a signal, kept by the service worker, which the apps do not run',
        'profile_link/preview.html.twig' => 'a page of meta tags for apps that only preview a /@code link; people and the apps are redirected to the profile',
        'asset-recovery.html.twig' => 'no Turbo; opens in the system browser (NativePathConfiguration::EXTERNAL_ROUTES)',
        'print_round_tables.html.twig' => 'print sheet without Turbo; opens in the system browser',
        'live_results/name_tags.html.twig' => 'print sheet without Turbo; opens in the system browser',
        'live_results/competition_tags.html.twig' => 'print sheet without Turbo; opens in the system browser',
        'seating/print.html.twig' => 'print sheet without Turbo; opens in the system browser',
        'collections/print.html.twig' => 'print sheet without Turbo; only the web has the line that opens it',
        'online_rounds/links_qr_sheet.html.twig' => 'print sheet without Turbo; opens in the system browser',
        'analytics_studio/layout.html.twig' => 'a venue screen without Turbo; opens in the system browser',
        'competition_display/display.html.twig' => 'a venue screen without Turbo; opens in the system browser',
        'competition_display/not_found.html.twig' => 'the display page\'s 404; opens in the system browser',
        'standing/embed.html.twig' => 'an <iframe> page for organisers\' websites; opens in the system browser',
        'standing/embed_not_found.html.twig' => 'the embed\'s 404; opens in the system browser',
        'league/embed.html.twig' => 'the league\'s <iframe> page for organisers\' websites (leagues PUB); opens in the system browser',
        'league/ranking/embed.html.twig' => 'the same <iframe> page of a ranking over time; opens in the system browser',
        'league/embed_not_found.html.twig' => 'the league embed\'s 404; opens in the system browser',
        'native/browser_ticket_used.html.twig' => 'the system browser\'s page of a used one-time link, never a WebView',
        'native/confirm_sign_in.html.twig' => 'the system browser\'s confirmation page of the social sign-in, never a WebView',
        'native/auth_callback.html.twig' => 'the https callback page of the social sign-in in the system browser (a sign-in that did not reach the app), never a WebView',
        'oauth2/consent.html.twig' => 'a third-party app\'s OAuth consent in that app\'s browser',
        'sandbox/gate.html.twig' => 'the sandbox\'s entry gate before the site, no Turbo; the apps open production',
        'online_program/page.html.twig' => 'the Broadcast\'s program page for an OBS browser source, no Turbo; never opened in the apps',
        'online_program/gone.html.twig' => 'the program page\'s 404 for OBS, no Turbo; never opened in the apps',
        'online_broadcast_seat/page.html.twig' => 'a commentator seat\'s page, standalone, no Turbo; the apps open it in the system browser',
        'online_broadcast_seat/gone.html.twig' => 'a commentator seat\'s 404, standalone, no Turbo; never opened in the apps',
    ];

    public function testEveryLayoutTheAppsVisitCarriesTheCacheControlMeta(): void
    {
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::TEMPLATES, \FilesystemIterator::SKIP_DOTS));
        $layouts = [];

        foreach ($iterator as $file) {
            if (!$file instanceof \SplFileInfo || !str_ends_with($file->getFilename(), '.twig')) {
                continue;
            }

            $source = (string) file_get_contents($file->getPathname());

            if (preg_match('/<html[\s>]/', $source) !== 1) {
                continue;
            }

            $name = ltrim(str_replace(realpath(self::TEMPLATES) ?: self::TEMPLATES, '', realpath($file->getPathname()) ?: ''), '/');
            $layouts[] = $name;

            if (array_key_exists($name, self::NOT_VISITED_IN_THE_APPS)) {
                continue;
            }

            // Only the main layout asks the policy; every other layout the apps visit keeps its copies off
            $expected = $name === 'base.html.twig' ? self::POLICY_META : self::NO_CACHE_META;
            self::assertStringContainsString($expected, $source, "{$name} is a layout the apps can visit: it needs {$expected} (or a reason in NOT_VISITED_IN_THE_APPS)");
        }

        self::assertContains('base.html.twig', $layouts);
        self::assertContains('live_results/_layout.html.twig', $layouts);

        foreach (array_keys(self::NOT_VISITED_IN_THE_APPS) as $listed) {
            self::assertContains($listed, $layouts, "{$listed} is listed but is no layout any more");
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function instantPages(): iterable
    {
        yield 'faq' => ['/en/faq'];
        yield 'guides' => ['/en/guides'];
        yield 'guide' => ['/en/guides/what-is-speed-puzzling'];
        yield 'data deletion' => ['/en/data-deletion'];
        yield 'contact' => ['/en/contact'];
        yield 'for developers' => ['/en/for-developers'];
    }

    #[DataProvider('instantPages')]
    public function testAClassAPageIsKeptForBackOnlyInShellsWithCountBadges(string $url): void
    {
        $browser = self::createClient();

        foreach ([self::IOS_CURRENT, self::ANDROID_CURRENT] as $app) {
            $page = $browser->request('GET', $url, server: ['HTTP_USER_AGENT' => $app]);
            self::assertResponseIsSuccessful();
            self::assertSame(NativeSnapshotPolicy::BACK_ONLY, $page->filter('meta[name="turbo-cache-control"]')->attr('content'), $url);
            self::assertStringContainsString(self::BACK_ONLY_META, (string) $browser->getResponse()->getContent());
        }

        foreach ([NativeChromeTest::WEB, NativeChromeTest::IOS_1_0_0, self::IOS_WITHOUT_BADGES, self::IOS_BADGES_WITHOUT_TOP_BAR] as $other) {
            $browser->request('GET', $url, server: ['HTTP_USER_AGENT' => $other]);
            self::assertResponseIsSuccessful();
            $html = (string) $browser->getResponse()->getContent();
            self::assertStringContainsString(self::NO_CACHE_META, $html, "{$url} for {$other}");
            self::assertStringNotContainsString('no-preview', $html);
        }
    }

    /**
     * Every route of the A list, whatever is added later: kept for Back in the current shells, never on the web
     */
    public function testEveryClassARouteRendersBackOnlyInTheAppsAndNoCacheOnTheWeb(): void
    {
        $browser = self::createClient();
        $router = self::getContainer()->get(RouterInterface::class);
        // Route parameters an A page needs (a guide per piece count - the fixtures have enough 500-piece solves)
        $parameters = ['guide_puzzle_time_for_pieces' => ['pieces' => 500]];

        foreach (array_keys(NativeSnapshotPolicy::INSTANT_ROUTES) as $route) {
            $url = $router->generate($route, ['_locale' => 'en', ...($parameters[$route] ?? [])]);

            $app = $browser->request('GET', $url, server: ['HTTP_USER_AGENT' => self::ANDROID_CURRENT]);

            // A guide whose piece count has too few solves answers 404 (the fixtures): an error page is never kept
            if ($browser->getResponse()->getStatusCode() === 404) {
                self::assertStringNotContainsString(self::BACK_ONLY_META, (string) $browser->getResponse()->getContent(), $route);
                continue;
            }

            self::assertResponseIsSuccessful($route);
            self::assertSame(NativeSnapshotPolicy::BACK_ONLY, $app->filter('meta[name="turbo-cache-control"]')->attr('content'), $route);

            $browser->request('GET', $url, server: ['HTTP_USER_AGENT' => NativeChromeTest::WEB]);
            self::assertStringContainsString(self::NO_CACHE_META, (string) $browser->getResponse()->getContent(), $route);
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function freshPages(): iterable
    {
        yield 'notifications' => ['/en/notifications'];
        yield 'times of followed puzzlers' => ['/en/notifications/times'];
        yield 'add form' => ['/en/puzzle-add'];
        yield 'stopwatch' => ['/en/stopwatch'];
        yield 'more' => ['/native/en/more'];
    }

    /**
     * @return iterable<string, array{0: string, 1?: string}>
     */
    public static function refreshedPages(): iterable
    {
        yield 'hub' => ['/en/hub'];
        yield 'recent activity' => ['/en/recent-activity'];
        yield 'puzzle detail' => ['/en/puzzle/' . PuzzleFixture::PUZZLE_500_01];
        yield 'player profile' => ['/en/player-profile/' . PlayerFixture::PLAYER_REGULAR];
        yield 'brand' => ['/en/puzzle/brand/ravensburger'];
        yield 'brand directory' => ['/en/puzzle/brands'];
        yield 'puzzlers' => ['/en/puzzlers'];
        yield 'messages' => ['/en/messages'];
        yield 'puzzle list' => ['/en/puzzle'];
        // A Records board: the rows its reveals bring are held over the refresh (times_board_controller.js)
        yield 'full board' => ['/en/ladder/solo/500-pieces'];
        yield 'full board of pairs' => ['/en/ladder/pairs/1000-pieces'];
        yield 'full board of a country' => ['/en/ladder/groups/500-pieces/country/cz'];
    }

    #[DataProvider('refreshedPages')]
    public function testAClassBPageIsKeptAndRefreshedInPlaceOnlyInShellsWithCountBadges(string $url, string $viewer = PlayerFixture::PLAYER_WITH_FAVORITES): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, $viewer);

        foreach ([self::IOS_CURRENT, self::ANDROID_CURRENT] as $app) {
            $page = $browser->request('GET', $url, server: ['HTTP_USER_AGENT' => $app]);
            self::assertResponseIsSuccessful($url);
            self::assertSame(NativeSnapshotPolicy::BACK_ONLY, $page->filter('meta[name="turbo-cache-control"]')->attr('content'), $url);
            self::assertStringContainsString(self::BACK_ONLY_META . NativeSnapshotPolicy::REFRESH_META, (string) $browser->getResponse()->getContent(), $url);
        }

        foreach ([NativeChromeTest::WEB, NativeChromeTest::IOS_1_0_0, self::IOS_WITHOUT_BADGES, self::IOS_BADGES_WITHOUT_TOP_BAR] as $other) {
            $browser->request('GET', $url, server: ['HTTP_USER_AGENT' => $other]);
            self::assertResponseIsSuccessful();
            $html = (string) $browser->getResponse()->getContent();
            self::assertStringContainsString(self::NO_CACHE_META . "\n", $html, "{$url} for {$other}: the web's bytes as before");
            self::assertStringNotContainsString('msp-page-cache', $html);
        }
    }

    public function testAClassAPageCarriesNoRefreshMeta(): void
    {
        $browser = self::createClient();
        $browser->request('GET', '/en/faq', server: ['HTTP_USER_AGENT' => self::ANDROID_CURRENT]);

        self::assertStringNotContainsString('msp-page-cache', (string) $browser->getResponse()->getContent());
    }

    #[DataProvider('freshPages')]
    public function testEveryOtherPageStaysFreshInTheApps(string $url): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_FAVORITES);

        $browser->request('GET', $url, server: ['HTTP_USER_AGENT' => self::IOS_CURRENT]);
        self::assertLessThan(400, $browser->getResponse()->getStatusCode(), $url);

        if ($browser->getResponse()->isRedirection()) {
            $browser->followRedirect();
            self::assertResponseIsSuccessful();
        }

        self::assertStringContainsString(self::NO_CACHE_META, (string) $browser->getResponse()->getContent(), $url);
        self::assertStringNotContainsString('msp-page-cache', (string) $browser->getResponse()->getContent(), $url);
    }

    /**
     * The page cache drops every WebView's copies when the viewer changes (native_page_cache.js): the apps' auth meta
     * names the player and whether they are a member - a guest is empty; the web never gets the meta
     */
    public function testTheAppsPagesNameTheViewer(): void
    {
        $browser = self::createClient();

        $guest = $browser->request('GET', '/en/faq', server: ['HTTP_USER_AGENT' => self::IOS_CURRENT]);
        self::assertSame('', $guest->filter('meta[name="msp-native-auth"]')->attr('data-msp-viewer'));
        self::assertSame('out', $guest->filter('meta[name="msp-native-auth"]')->attr('content'));

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $player = $browser->request('GET', '/en/faq', server: ['HTTP_USER_AGENT' => self::IOS_CURRENT]);
        self::assertSame(PlayerFixture::PLAYER_REGULAR, $player->filter('meta[name="msp-native-auth"]')->attr('data-msp-viewer'));
        self::assertSame('in', $player->filter('meta[name="msp-native-auth"]')->attr('content'));

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $member = $browser->request('GET', '/en/faq', server: ['HTTP_USER_AGENT' => self::IOS_CURRENT]);
        self::assertSame(PlayerFixture::PLAYER_WITH_STRIPE . ':member', $member->filter('meta[name="msp-native-auth"]')->attr('data-msp-viewer'));

        $web = $browser->request('GET', '/en/faq', server: ['HTTP_USER_AGENT' => NativeChromeTest::WEB]);
        self::assertCount(0, $web->filter('meta[name="msp-native-auth"]'));
    }
}
