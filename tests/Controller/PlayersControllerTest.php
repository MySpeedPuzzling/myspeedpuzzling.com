<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use SpeedPuzzling\Web\Message\RecalculateCommunityStats;
use SpeedPuzzling\Web\MessageHandler\RecalculateCommunityStatsHandler;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The Community page (docs/features/home-feed/phase-1-community.md): the one-line header per platform, the period panels,
 * search per platform.
 */
final class PlayersControllerTest extends WebTestCase
{
    private const string IOS = 'Mozilla/5.0 (iPhone) MySpeedPuzzling iOS/1.0.0; build/1300; Hotwire Native iOS; bridge-components: [button tab-links share haptic search overlay link-menu top-bar]';
    private const string ANDROID = 'Mozilla/5.0 (Linux; Android 15) MySpeedPuzzling Android/1.0.0; build/1300; Hotwire Native Android; bridge-components: [button tab-links share haptic search overlay link-menu top-bar]';
    private const string ANDROID_WITHOUT_TOP_BAR = 'Mozilla/5.0 (Linux; Android 15) MySpeedPuzzling Android/1.0.0; build/1200; Hotwire Native Android; bridge-components: [button tab-links share haptic search overlay]';
    private const string IOS_WITHOUT_SEARCH = 'Mozilla/5.0 (iPhone) MySpeedPuzzling iOS/1.0.0; build/1000; Hotwire Native iOS; bridge-components: [button tab-links share]';

    public function testAnonymousUserCanAccessPage(): void
    {
        $browser = self::createClient();

        $browser->request('GET', '/en/puzzlers');

        $this->assertResponseIsSuccessful();
    }

    public function testLoggedInUserCanAccessPage(): void
    {
        $browser = self::createClient();

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $browser->request('GET', '/en/puzzlers');

        $this->assertResponseIsSuccessful();
    }

    public function testThePageOpensOnTheWorld(): void
    {
        $browser = self::createClient();
        $browser->request('GET', '/en/puzzlers');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('h1', 'Community');
        self::assertSelectorTextSame('.community-scope-button-name', 'World');
        self::assertSelectorExists('meta[name="robots"][content="index, follow"]');
    }

    public function testAScopeOpensThatCountryAsANoindexVariant(): void
    {
        $browser = self::createClient();
        $browser->request('GET', '/en/puzzlers?scope=cz');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('.community-scope-button-name', 'Czechia');
        self::assertSelectorExists('meta[name="robots"][content="noindex, follow"]');
    }

    public function testAnUnknownScopeIsTheWorld(): void
    {
        $browser = self::createClient();
        $browser->request('GET', '/en/puzzlers?scope=xx');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('.community-scope-button-name', 'World');
    }

    public function testASignedInPlayerGetsTheirCountryOneTapAway(): void
    {
        $browser = self::createClient();
        // John Doe lives in Czechia
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $browser->request('GET', '/en/puzzlers');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('.community-scope-menu a[href="/en/puzzlers?scope=cz"]');
    }

    public function testTheCountryTypeaheadListsWorldFirstThenTheCountriesWithTheMostPuzzlers(): void
    {
        $browser = self::createClient();
        (self::getContainer()->get(RecalculateCommunityStatsHandler::class))(new RecalculateCommunityStats());

        $crawler = $browser->request('GET', '/en/puzzlers?scope=cz');

        self::assertResponseIsSuccessful();
        $select = $crawler->filter('select#players-scope-select[data-controller="country-typeahead"]');
        self::assertCount(1, $select);

        // It picks another country than the chips show (R4-18): "Another country…", then World, then the countries
        $options = $select->filter('option');
        self::assertSame('', $options->first()->attr('value'));
        self::assertSame('Another country…', $options->first()->text());
        self::assertSame('Another country…', $select->attr('data-country-typeahead-placeholder-value'));
        self::assertSame([''], $select->filter('option[selected]')->each(static fn ($option): string => (string) $option->attr('value')));
        self::assertSame('world', $options->eq(1)->attr('value'));
        self::assertSame('bi bi-globe2', $options->eq(1)->attr('data-icon'));

        $counts = $options->slice(2)->each(static fn ($option): int => (int) str_replace(',', '', (string) $option->attr('data-count')));
        self::assertNotEmpty($counts);
        $sorted = $counts;
        rsort($sorted);
        self::assertSame($sorted, $counts, 'Most puzzlers first');
        self::assertSame('fi fi-cz', $select->filter('option[value="cz"]')->attr('data-icon'));
    }

    /**
     * R4-18: a guest on the world saw "World" twice - the active chip and the select under it. The chips name the
     * country the short way, in the page's language
     */
    public function testWorldIsNamedOnceAndTheChipsUseTheShortLocalisedName(): void
    {
        $browser = self::createClient();
        (self::getContainer()->get(RecalculateCommunityStatsHandler::class))(new RecalculateCommunityStats());

        $crawler = $browser->request('GET', '/en/puzzlers');
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('#players-scope-select option[selected][value="world"]'));
        self::assertSame(['World'], $crawler->filter('.community-scope-menu .dropdown-item:not([hidden])')->each(static fn ($item): string => trim($item->text())));

        $crawler = $browser->request('GET', '/en/puzzlers?scope=gb');
        self::assertResponseIsSuccessful();
        self::assertSame('United Kingdom', trim($crawler->filter('.community-scope-button-name')->text()));

        $crawler = $browser->request('GET', '/puzzleri?scope=gb');
        self::assertResponseIsSuccessful();
        self::assertSame('Spojené království', trim($crawler->filter('.community-scope-button-name')->text()));

        // The picker shows the Czech name and still finds the English one and the code (Players page and Directory)
        foreach (['/puzzleri', '/puzzleri/vsichni'] as $page) {
            $crawler = $browser->request('GET', $page);
            self::assertResponseIsSuccessful();

            $czechia = $crawler->filter('select.country-typeahead option[value="cz"]');
            self::assertCount(1, $czechia, $page);
            self::assertSame('Česko', trim($czechia->text()), $page);
            self::assertSame('Czechia cz', $czechia->attr('data-search'), $page);
        }
    }

    public function testThePageNoLongerListsTheViewersFavorites(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_FAVORITES);
        $browser->request('GET', '/en/puzzlers');

        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('.players-favorites');
    }

    public function testEveryPeriodIsInThePageMonthShownFirst(): void
    {
        $browser = self::createClient();
        (self::getContainer()->get(RecalculateCommunityStatsHandler::class))(new RecalculateCommunityStats());

        $crawler = $browser->request('GET', '/en/puzzlers');
        self::assertResponseIsSuccessful();

        $tabs = $crawler->filter('[data-testid="community-period"] [role="tab"]');
        self::assertSame(['week', 'month', 'last_month', 'all_time'], $tabs->each(static fn ($tab): string => (string) $tab->attr('data-players-tabs-value-param')));
        self::assertSame(['Week', 'Month', 'Sept', 'All time'], $tabs->each(static fn ($tab): string => trim($tab->text())), 'last month named from the stored row (TestClock: October)');
        self::assertSame('true', $crawler->filter('#community-period-tab-month')->attr('aria-selected'));

        foreach (['week', 'month', 'last_month', 'all_time'] as $period) {
            self::assertCount(1, $crawler->filter('.community-facts-panel[data-tab-period="' . $period . '"]'), $period);
            self::assertCount(1, $crawler->filter('.community-most-active-panel[data-tab-period="' . $period . '"]'), $period);
        }

        self::assertNull($crawler->filter('#community-facts-month')->attr('hidden'));
        self::assertNotNull($crawler->filter('#community-facts-week')->attr('hidden'));

        // The world's facts: puzzles, pieces, hours, countries, new puzzlers (+ busiest day, favourite pieces)
        $keys = $crawler->filter('#community-facts-all_time .community-fact')->each(static fn ($card): string => (string) $card->attr('id'));
        self::assertSame(['fact-all_time-puzzles', 'fact-all_time-pieces', 'fact-all_time-hours', 'fact-all_time-countries', 'fact-all_time-new'], array_slice($keys, 0, 5));
        self::assertNotContains('fact-all_time-busiest', $keys, 'All time has no busiest day');
    }

    public function testThePeriodQueryOpensAnotherPanel(): void
    {
        $browser = self::createClient();
        (self::getContainer()->get(RecalculateCommunityStatsHandler::class))(new RecalculateCommunityStats());

        $crawler = $browser->request('GET', '/en/puzzlers?period=all_time');
        self::assertResponseIsSuccessful();
        self::assertSame('true', $crawler->filter('#community-period-tab-all_time')->attr('aria-selected'));
        self::assertNull($crawler->filter('#community-facts-all_time')->attr('hidden'));
        self::assertNotNull($crawler->filter('#community-facts-month')->attr('hidden'));
        self::assertSelectorExists('meta[name="robots"][content="noindex, follow"]');
    }

    public function testSeeAllOpensTheFullListOfThatPeriod(): void
    {
        $browser = self::createClient();
        (self::getContainer()->get(RecalculateCommunityStatsHandler::class))(new RecalculateCommunityStats());

        $crawler = $browser->request('GET', '/en/puzzlers');
        self::assertResponseIsSuccessful();

        self::assertSame('/en/puzzlers/all', $crawler->filter('#community-most-active-month .community-see-all')->attr('href'));
        self::assertSame('/en/puzzlers/all?period=all_time', $crawler->filter('#community-most-active-all_time .community-see-all')->attr('href'));

        // Last month names the closed month (September at the frozen clock), visibly and in "Show all"'s hidden text
        self::assertSame('In September', trim($crawler->filter('.community-most-active .part-head-note [data-tab-period="last_month"]')->text(null, true)));
        self::assertSame('in September', trim($crawler->filter('#community-facts-last_month .community-window')->text()));
        self::assertSame('- in September', trim($crawler->filter('#community-most-active-last_month .community-see-all .visually-hidden')->text()));

        $crawler = $browser->request('GET', '/en/puzzlers?scope=cz');
        self::assertSame('/en/puzzlers/all?scope=cz&period=all_time', $crawler->filter('#community-most-active-all_time .community-see-all')->attr('href'));
    }

    public function testOnIosTheSearchOpensTheNativeScreenAndTheScopeTheSheet(): void
    {
        $browser = self::createClient(server: ['HTTP_USER_AGENT' => self::IOS]);
        $crawler = $browser->request('GET', '/en/puzzlers');

        self::assertResponseIsSuccessful();
        self::assertSame('/native/en/search?type=players', $crawler->filter('[data-testid="community-search-row"]')->attr('href'));
        self::assertSelectorNotExists('#players-search-input');
        self::assertSame('/native/en/community/scope', $crawler->filter('a[data-testid="community-scope-button"]')->attr('href'));
        self::assertSelectorExists('.community-period:not(.seg-switch--android)[role="tablist"]');

        // A pushed country screen tells the sheet, so another country replaces it
        $crawler = $browser->request('GET', '/en/puzzlers?scope=cz');
        self::assertSame('/native/en/community/scope?from=cz', $crawler->filter('a[data-testid="community-scope-button"]')->attr('href'));
    }

    public function testOnAndroidTheAppBarSearchesAndTheScopeIsTheSameButtonAsOnIos(): void
    {
        $browser = self::createClient(server: ['HTTP_USER_AGENT' => self::ANDROID]);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $crawler = $browser->request('GET', '/en/puzzlers');

        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('[data-testid="community-search-row"]');
        self::assertSelectorNotExists('#players-search-input');
        // The one button beside the title, the player's own country is the sheet's second row
        self::assertSame('/native/en/community/scope', $crawler->filter('.community-header-line a[data-testid="community-scope-button"]')->attr('href'));
        self::assertCount(1, $crawler->filter('.community-header a[href*="scope"]'));
        // 48 dp to the finger
        self::assertSelectorExists('.filter-pills--android > [data-testid="community-scope-button"]');
        self::assertSelectorExists('.community-period.seg-switch--android[role="tablist"]');

        // A pushed country screen tells the sheet, so another country replaces it
        $crawler = $browser->request('GET', '/en/puzzlers?scope=de');
        self::assertSame('/native/en/community/scope?from=de', $crawler->filter('a[data-testid="community-scope-button"]')->attr('href'));
        self::assertSelectorTextSame('.community-scope-button-name', 'Germany');
    }

    public function testAppShellsWithoutTheTopBarOrTheNativeSearchKeepAWayToSearch(): void
    {
        $browser = self::createClient(server: ['HTTP_USER_AGENT' => self::ANDROID_WITHOUT_TOP_BAR]);
        $browser->request('GET', '/en/puzzlers');
        self::assertSelectorExists('[data-testid="community-search-row"]');

        $browser->setServerParameter('HTTP_USER_AGENT', self::IOS_WITHOUT_SEARCH);
        $browser->request('GET', '/en/puzzlers');
        self::assertSelectorExists('#players-search-input');
        self::assertSelectorNotExists('[data-testid="community-search-row"]');
    }

    public function testASearchLinkListsItsResultsInTheAppsToo(): void
    {
        $browser = self::createClient(server: ['HTTP_USER_AGENT' => self::IOS]);
        $browser->request('GET', '/en/puzzlers?search=John');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.players-search-results', 'John Doe');
        self::assertSelectorExists('.community-search-clear[href="/en/puzzlers"]');
    }
}
