<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Results\CatalogueNumbers;
use SpeedPuzzling\Web\Services\CatalogueNumbersProvider;
use SpeedPuzzling\Web\Services\CommunityShowcase;
use SpeedPuzzling\Web\Tests\CommunityShowcaseScenario;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Contracts\Cache\CacheInterface;

final class HomepageControllerTest extends WebTestCase
{
    public function testAnonymousUserGetsMarketingHomepageAtDomainRoot(): void
    {
        $browser = self::createClient();

        $browser->request('GET', '/');

        // The domain root is a real 200 marketing page (not a redirect):
        // required for Google's site-name system and the hreflang x-default anchor.
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('h1', 'Your puzzles, all in one place');
        // The page title keeps the keyword (Jan 2026-12-07: keep the title), and so does the "What is" section
        $this->assertSelectorTextContains('title', 'Speed Puzzling');
        $this->assertSelectorTextContains('.home-about h2', 'What Is Speed Puzzling?');
        // Today in the community is server-rendered right under the hero, with the all-time numbers
        $this->assertSelectorExists('.home-today [data-testid="community-today"] .community-today-alltime');
        // A guest: create an account first, sign in second, browse without an account under them
        $this->assertSelectorExists('a[data-testid="homepage-register"][href="/register"]');
        $this->assertSelectorExists('a[data-testid="homepage-sign-in"][href="/login"]');
        $this->assertSelectorExists('a[data-testid="homepage-browse"][href="/en/puzzle"]');
        $this->assertSelectorNotExists('[data-testid="homepage-add-puzzle"]');
    }

    public function testAGuestSeesFiveRowsOfTheWallWithoutRepeatingTheFirst(): void
    {
        $browser = self::createClient();
        $connection = self::getContainer()->get(Connection::class);
        CommunityShowcaseScenario::coversOnSolvedPuzzles($connection);
        /** @var list<string> $covers */
        $covers = $connection->fetchFirstColumn(
            'SELECT puzzle.image FROM puzzle_statistics INNER JOIN puzzle ON puzzle.id = puzzle_statistics.puzzle_id
             WHERE puzzle_statistics.solved_times_count > 0 AND puzzle.approved = true',
        );
        self::assertGreaterThanOrEqual(CommunityShowcase::WALL_MINIMUM, count($covers), 'No canary: too few covers in the fixtures for a wall.');

        $crawler = $browser->request('GET', '/');

        self::assertResponseIsSuccessful();
        $wall = $crawler->filter('.home-hero [data-testid="cover-wall"]');
        self::assertCount(1, $wall);
        self::assertSame('true', $wall->attr('aria-hidden'));
        $rows = $wall->filter('.cover-wall-row');
        self::assertCount(5, $rows);
        // Each row's six covers six times over (wide screens)
        self::assertCount(5 * 6 * 6, $wall->filter('img'));
        self::assertCount(1, $wall->filter('.cover-wall-row--last'));

        $rowCovers = $rows->each(static fn (Crawler $row): array => array_slice(
            $row->filter('img')->each(static fn (Crawler $image): string => (string) $image->attr('src')),
            0,
            CommunityShowcase::COVERS_PER_ROW,
        ));
        self::assertNotSame($rowCovers[0], $rowCovers[4], 'The fifth row repeats the first.');

        // Every cover of the catalogue is on the wall (there are fewer than the wall's 30 tiles in the fixtures)
        $html = $wall->html();
        foreach ($covers as $cover) {
            self::assertStringContainsString('/plain/' . $cover, $html);
        }
    }

    public function testTodayInTheCommunityHidesASecretPuzzleAndAHeldBackImageAndShowsAnUnapprovedPuzzlesCover(): void
    {
        $browser = self::createClient();
        CommunityShowcaseScenario::todaysSolves(self::getContainer()->get(Connection::class));

        $crawler = $browser->request('GET', '/');

        self::assertResponseIsSuccessful();
        CommunityShowcaseScenario::assertTodayShowsOnlyPublicCovers($crawler->filter('.home-today [data-testid="community-today"]'));
    }

    /**
     * A hide holds whether the puzzle is approved or not: with nothing approved the card is the same
     */
    public function testTodayInTheCommunityKeepsUnapprovedPuzzlesHiddenToo(): void
    {
        $browser = self::createClient();
        $connection = self::getContainer()->get(Connection::class);
        CommunityShowcaseScenario::todaysSolves($connection);
        $connection->executeStatement('UPDATE puzzle SET approved = false');

        $crawler = $browser->request('GET', '/');

        self::assertResponseIsSuccessful();
        CommunityShowcaseScenario::assertTodayShowsOnlyPublicCovers($crawler->filter('.home-today [data-testid="community-today"]'));
    }

    /**
     * Every internal link the old SEO sections carried stays on the page (docs/features/homepage.md)
     */
    public function testTheHomepageKeepsItsInternalLinks(): void
    {
        $browser = self::createClient();

        $crawler = $browser->request('GET', '/');

        $this->assertResponseIsSuccessful();
        $router = $browser->getContainer()->get('router');
        $expected = [
            $router->generate('stopwatch'),
            $router->generate('puzzle_tracker_app'),
            $router->generate('ladder_solo_500_pieces'),
            $router->generate('msp_rating_ladder'),
            $router->generate('events'),
            $router->generate('puzzles'),
            $router->generate('brand_puzzles', ['slug' => 'ravensburger']),
            $router->generate('brand_puzzles', ['slug' => 'schmidt']),
            $router->generate('brand_puzzles', ['slug' => 'trefl']),
            $router->generate('guide_what_is_speed_puzzling'),
            $router->generate('recent_activity'),
        ];
        $hrefs = $crawler->filter('main a')->each(static fn (Crawler $link): string => (string) $link->attr('href'));

        foreach ($expected as $href) {
            self::assertContains($href, $hrefs, $href);
        }

        // The search field sends the visitor to the puzzle list's own search
        self::assertSame('/en/puzzle', $crawler->filter('form[role="search"]')->attr('action'));
        self::assertCount(1, $crawler->filter('form[role="search"] input[name="search"]'));
    }

    public function testASignedInVisitorOnALocalePathGetsTheirOwnButtons(): void
    {
        $browser = self::createClient();

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $browser->request('GET', '/de');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorExists('[data-testid="homepage-add-puzzle"]');
        $this->assertSelectorNotExists('[data-testid="homepage-register"]');
        $this->assertSelectorNotExists('[data-testid="homepage-browse"]');
    }

    public function testLoggedInUserIsRedirectedFromDomainRootToHub(): void
    {
        $browser = self::createClient();

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $browser->request('GET', '/');

        $this->assertResponseRedirects('/en/hub');

        $browser->followRedirect();

        $this->assertResponseIsSuccessful();
    }

    public function testAnonymousUserCanAccessCzechHomepage(): void
    {
        $browser = self::createClient();

        $browser->request('GET', '/cs');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('h1', 'Tvoje puzzle na jednom místě');
    }

    public function testAnonymousUserCanAccessGermanHomepage(): void
    {
        $browser = self::createClient();

        $browser->request('GET', '/de');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('h1', 'Deine Puzzles an einem Ort');
    }

    public function testLoggedInUserCanAccessLocalizedHomepage(): void
    {
        $browser = self::createClient();

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $browser->request('GET', '/cs');

        $this->assertResponseIsSuccessful();
    }

    public function testDatabaseSectionQuotesTheCatalogueNumbers(): void
    {
        $browser = self::createClient();

        $cache = $browser->getContainer()->get(CacheInterface::class);
        $cache->delete(CatalogueNumbersProvider::CACHE_KEY);
        $cache->get(CatalogueNumbersProvider::CACHE_KEY, static fn (): CatalogueNumbers => new CatalogueNumbers(
            puzzles: 49364,
            brands: 2475,
            puzzlesWithEan: 30905,
            solveTimes: 625048,
        ));

        try {
            $crawler = $browser->request('GET', '/');

            $this->assertResponseIsSuccessful();

            // "Find your next puzzle": the exact count in the text, the brands in the "All brands" chip, no EAN count
            $section = $crawler->filter('[data-testid="homepage-database"]');
            self::assertStringContainsString('49364 jigsaw puzzles', $section->text());
            self::assertStringNotContainsString('EAN barcode', $section->filter('p')->text());
            self::assertStringNotContainsString('30905', $section->text());

            // The hero rounds down like the store listings: "Browse 49 000+ puzzles"
            self::assertStringContainsString("49\u{a0}000+", $crawler->filter('[data-testid="homepage-browse"]')->text());
        } finally {
            $cache->delete(CatalogueNumbersProvider::CACHE_KEY);
        }
    }
}
