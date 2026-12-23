<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\SiteSearch;

use PHPUnit\Framework\Attributes\DataProvider;
use SpeedPuzzling\Web\Tests\DataFixtures\OrganizationFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * The site search's pages and hosts (docs/features/site-search.md): the web overlay on every web page, the search page,
 * the results fragment, the apps' native search page for shells advertising `search` - and older app builds keeping
 * today's overlay. The barcode scanner stays members-only everywhere.
 */
final class SiteSearchControllerTest extends WebTestCase
{
    private const string WEB = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 15_0) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.0 Safari/605.1.15';

    /** The shells of this change: they advertise `search` */
    public const array NEW_APPS = [
        'iOS' => 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Mobile/15E148 MySpeedPuzzling iOS/1.1.0; build/1300; Hotwire Native iOS; Turbo Native iOS; bridge-components: [auth-state button top-bar nav-badges system-browser share haptic app-settings search]',
        'Android' => 'MySpeedPuzzling Android/1.1.0; build/1300; Hotwire Native Android; Turbo Native Android; bridge-components: [auth-state button top-bar nav-badges system-browser share haptic overlay app-settings search]; Mozilla/5.0 (Linux; Android 15; Pixel 8; wv) AppleWebKit/537.36 (KHTML, like Gecko) Version/4.0 Chrome/131.0.0.0 Mobile Safari/537.36',
    ];

    /** The store builds before it: no `search` */
    public const array OLD_APPS = [
        'iOS' => 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Mobile/15E148 MySpeedPuzzling iOS/1.0.0; build/1176; Hotwire Native iOS; Turbo Native iOS; bridge-components: [auth-state button top-bar nav-badges system-browser share haptic app-settings]',
        'Android' => 'MySpeedPuzzling Android/1.0.0; build/1183; Hotwire Native Android; Turbo Native Android; bridge-components: [auth-state button top-bar nav-badges system-browser share haptic overlay app-settings]; Mozilla/5.0 (Linux; Android 15; Pixel 8; wv) AppleWebKit/537.36 (KHTML, like Gecko) Version/4.0 Chrome/131.0.0.0 Mobile Safari/537.36',
    ];

    public function testTheWebGetsTheNewOverlayAndNotTheOldSearch(): void
    {
        $crawler = $this->page(self::WEB, '/en/faq');

        self::assertCount(1, $crawler->filter('.ss-overlay[hidden] [data-controller~="site-search"]'));
        self::assertCount(0, $crawler->filter('.global-search'), 'The old overlay is gone from the web');
        self::assertCount(0, $crawler->filter('[data-controller~="global-search"]'));
        self::assertCount(1, $crawler->filter('body[data-controller~="site-search-overlay"]'));
        // The header link: the overlay with JavaScript, the search page without
        self::assertSame('/en/search', $crawler->filter('header [data-action="click->site-search-overlay#open"]')->attr('href'));
        // No favourites query with the page: the overlay asks for them on its first open
        self::assertCount(0, $crawler->filter('.ss-overlay .ss-people'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function oldApps(): iterable
    {
        foreach (self::OLD_APPS as $name => $userAgent) {
            yield $name => [$userAgent];
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function newApps(): iterable
    {
        foreach (self::NEW_APPS as $name => $userAgent) {
            yield $name => [$userAgent];
        }
    }

    #[DataProvider('oldApps')]
    public function testOlderAppBuildsKeepTodaysOverlay(string $userAgent): void
    {
        $crawler = $this->page($userAgent, '/en/faq', PlayerFixture::PLAYER_REGULAR);

        self::assertCount(1, $crawler->filter('.global-search [data-controller~="barcode-scanner"]'), 'GlobalSearch is still there');
        self::assertCount(1, $crawler->filter('.global-search-overlay'));
        self::assertCount(1, $crawler->filter('body[data-controller~="global-search"]'));
        self::assertCount(0, $crawler->filter('.ss-overlay'));
        $search = $crawler->filter('[data-native-nav-buttons-target="button"][data-id="search"]');
        self::assertSame('#', $search->attr('href'));
        self::assertSame('click->global-search#toggleSearchBar', $search->attr('data-action'));

        $this->browser()->request('GET', '/native/en/search');
        self::assertResponseStatusCodeSame(404);
    }

    #[DataProvider('newApps')]
    public function testNewAppBuildsOpenTheNativeSearchScreen(string $userAgent): void
    {
        $crawler = $this->page($userAgent, '/en/faq', PlayerFixture::PLAYER_REGULAR);

        self::assertCount(0, $crawler->filter('.global-search'));
        self::assertCount(0, $crawler->filter('.ss-overlay'));
        self::assertCount(0, $crawler->filter('body[data-controller~="global-search"]'));
        $search = $crawler->filter('[data-native-nav-buttons-target="button"][data-id="search"]');
        self::assertSame('/native/en/search', $search->attr('href'));
        self::assertNull($search->attr('data-action'));

        $crawler = $this->browser()->request('GET', '/native/en/search');
        self::assertResponseIsSuccessful();
        $panel = $crawler->filter('[data-controller~="native-search"][data-controller~="site-search"]');
        self::assertCount(1, $panel);
        self::assertSame('hidden', $panel->filter('input[name="q"]')->attr('type'), 'The shell\'s field drives it');
        self::assertCount(0, $crawler->filter('[data-controller="native-nav-buttons"]'), 'The screen is the shell\'s: no top bar from the page');
        self::assertSame('Puzzles, players, events, EAN…', $panel->attr('data-native-search-placeholder-value'));
    }

    /**
     * The Community page's "Search puzzlers" row (docs/features/home-feed/phase-1-community.md): the screen starts on
     * Players also before anything is typed, and the shell's field says so.
     */
    #[DataProvider('newApps')]
    public function testTheCommunityPageOpensTheScreenOnPlayers(string $userAgent): void
    {
        $this->page($userAgent, '/en/faq');
        $crawler = $this->browser()->request('GET', '/native/en/search?type=players');

        self::assertResponseIsSuccessful();
        $panel = $crawler->filter('[data-controller~="native-search"][data-controller~="site-search"]');
        self::assertSame('players', $panel->attr('data-site-search-type-value'));
        self::assertSame('Search puzzlers', $panel->attr('data-native-search-placeholder-value'));

        // An unknown kind is All, as before
        $crawler = $this->browser()->request('GET', '/native/en/search?type=nonsense');
        self::assertNull($crawler->filter('[data-controller~="site-search"]')->attr('data-site-search-type-value'));
    }

    public function testTheNativeSearchPageIsNoWebPage(): void
    {
        $this->client(self::WEB)->request('GET', '/native/en/search');
        self::assertResponseStatusCodeSame(404);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function scannerHosts(): iterable
    {
        yield 'web overlay' => [self::WEB, '/en/faq'];
        yield 'web search page' => [self::WEB, '/en/search'];
        foreach (self::NEW_APPS as $name => $userAgent) {
            yield "native search screen {$name}" => [$userAgent, '/native/en/search'];
        }
    }

    /**
     * Members-only as before: a member's scan control starts the camera, anybody else's opens the members-only modal
     * (base.html.twig - in the apps it offers no web purchase)
     */
    #[DataProvider('scannerHosts')]
    public function testOnlyMembersScan(string $userAgent, string $url): void
    {
        $member = $this->page($userAgent, $url, PlayerFixture::PLAYER_WITH_STRIPE)->filter('[data-controller~="site-search"]');
        self::assertCount(1, $member->filter('[data-action="click->barcode-scanner#toggle"][data-site-search-target="scanButton"]'));
        self::assertCount(0, $member->filter('[data-bs-target="#membersExclusiveModal"]'));
        if (str_contains($url, '/native/')) {
            self::assertSame('false', $member->attr('data-native-search-scan-locked-value'));
        }

        foreach ([PlayerFixture::PLAYER_REGULAR, null] as $viewer) {
            $crawler = $this->page($userAgent, $url, $viewer);
            $panel = $crawler->filter('[data-controller~="site-search"]');
            self::assertCount(0, $panel->filter('[data-action="click->barcode-scanner#toggle"]'));
            self::assertCount(1, $panel->filter('[data-site-search-target="scanButton"][data-bs-target="#membersExclusiveModal"] .ci-locked'));
            self::assertCount(1, $crawler->filter('#membersExclusiveModal'));
            if (str_contains($url, '/native/')) {
                self::assertSame('true', $panel->attr('data-native-search-scan-locked-value'));
                self::assertCount(0, $crawler->filter('#membersExclusiveModal a[href*="/membership"]'), 'No web purchase in the apps');
            }
        }
    }

    public function testTheResultsFragment(): void
    {
        $browser = $this->client(self::WEB);
        $crawler = $browser->request('GET', '/en/search/results?q=' . rawurlencode('riverbend'));

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('no-store', (string) $browser->getResponse()->headers->get('Cache-Control'));
        self::assertSame('noindex', $browser->getResponse()->headers->get('X-Robots-Tag'));
        self::assertCount(1, $crawler->filter('[data-site-search-group="organizers"] a[href="/en/organizations/' . OrganizationFixture::ORGANIZATION_RIVERBEND_SLUG . '"]'));
        self::assertCount(1, $crawler->filter('[data-site-search-group="events"]'));
        self::assertGreaterThan(0, $crawler->filter('[data-site-search-option][data-site-search-hit]')->count());
    }

    public function testAPuzzleIsFoundByItsNameWithTheBrandAndPieces(): void
    {
        $crawler = $this->client(self::WEB)->request('GET', '/en/search/results?q=' . rawurlencode('puzzle 1 ravensburger 500'));

        self::assertResponseIsSuccessful();
        self::assertGreaterThan(0, $crawler->filter('[data-site-search-group="puzzles"] [data-site-search-option]')->count());
    }

    public function testNoMatchSaysSoAndOffersToAddThePuzzle(): void
    {
        $crawler = $this->client(self::WEB)->request('GET', '/en/search/results?q=zzqxwv');

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('No matches for “zzqxwv”', $crawler->filter('[data-site-search-none]')->text());
        self::assertCount(1, $crawler->filter('a[href="/en/puzzle-add"]'));
    }

    public function testNothingTypedAnswersTheFavouritePuzzlers(): void
    {
        $browser = $this->client(self::WEB);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_FAVORITES);
        $crawler = $browser->request('GET', '/en/search/results');

        self::assertResponseIsSuccessful();
        self::assertGreaterThan(0, $crawler->filter('.ss-people .ss-person')->count());

        $guest = $this->client(self::WEB);
        $guest->request('GET', '/en/search/results');
        self::assertResponseIsSuccessful();
        self::assertSame('', trim((string) $guest->getResponse()->getContent()));
    }

    public function testTheSearchPageRendersResultsWithoutJavaScript(): void
    {
        $browser = $this->client(self::WEB);
        $crawler = $browser->request('GET', '/en/search?q=riverbend');

        self::assertResponseIsSuccessful();
        self::assertSame('noindex', $browser->getResponse()->headers->get('X-Robots-Tag'));
        self::assertSame('riverbend', $crawler->filter('.ss-page input[name="q"]')->attr('value'));
        self::assertCount(1, $crawler->filter('.ss-page [data-site-search-group="organizers"]'));
        // The page has its own panel - no second one in an overlay
        self::assertCount(1, $crawler->filter('[data-controller~="site-search"]'));
    }

    public function testEveryLocaleAnswers(): void
    {
        $browser = $this->client(self::WEB);

        foreach (['en', 'cs', 'de', 'es', 'fr', 'ja'] as $locale) {
            $browser->request('GET', "/{$locale}/search/results?q=riverbend");
            self::assertResponseIsSuccessful($locale);
            $browser->request('GET', "/{$locale}/search");
            self::assertResponseIsSuccessful($locale);
        }
    }

    private null|KernelBrowser $browser = null;

    private function browser(): KernelBrowser
    {
        self::assertNotNull($this->browser);

        return $this->browser;
    }

    private function client(string $userAgent = self::WEB): KernelBrowser
    {
        self::ensureKernelShutdown();

        return $this->browser = self::createClient(server: ['HTTP_USER_AGENT' => $userAgent]);
    }

    private function page(string $userAgent, string $url, null|string $viewer = null): Crawler
    {
        $browser = $this->client($userAgent);
        if ($viewer !== null) {
            TestingLogin::asPlayer($browser, $viewer);
        }
        $crawler = $browser->request('GET', $url);
        self::assertResponseIsSuccessful();

        return $crawler;
    }
}
