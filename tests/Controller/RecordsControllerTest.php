<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use PHPUnit\Framework\Attributes\DataProvider;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleSolvingTimeFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Records (docs/features/leaderboards.md "Records"): the preset boards keep their indexed paths and titles, every other
 * filter is a noindex URL, and members' filters are locks for everybody else.
 */
final class RecordsControllerTest extends WebTestCase
{
    public function testAnonymousUserCanAccessPage(): void
    {
        $browser = self::createClient();

        $crawler = $browser->request('GET', '/en/ladder/solo/500-pieces');

        self::assertResponseIsSuccessful();
        self::assertNotSame('noindex, follow', $browser->getResponse()->headers->get('X-Robots-Tag'));
        self::assertCount(1, $crawler->filter('[data-testid="records-filters"]'));
        // The active tab of the leaderboards
        self::assertSame('Records', trim($crawler->filter('nav.leaderboards-nav a.player-tab.active')->text()));
    }

    /**
     * The "Other" count submitted empty (Jan 2026-12-11: the arrow showed an error page) and hand-edited values read
     * as the defaults - never a 400
     */
    public function testOddQueryValuesReadAsTheDefaults(): void
    {
        $browser = self::createClient();

        $browser->request('GET', '/en/records?type=solo&pieces=');
        self::assertResponseRedirects('/en/ladder/solo/500-pieces');

        $browser->request('GET', '/en/records?type=solo&pieces=abc&first_try=maybe&period[]=x&country=');
        self::assertResponseRedirects('/en/ladder/solo/500-pieces');

        $browser->request('GET', '/en/records?type=solo&pieces=750&unboxed=nope');
        self::assertResponseIsSuccessful();
    }

    public function testLoggedInUserCanAccessPage(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $browser->request('GET', '/en/ladder/solo/500-pieces');

        self::assertResponseIsSuccessful();
    }

    public function testPairRowIsHighlightedForAMemberWhoDidNotTrackTheTime(): void
    {
        // TIME_12 was tracked by PLAYER_REGULAR, PLAYER_PRIVATE solved it with them
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_PRIVATE);

        $crawler = $browser->request('GET', '/en/ladder/pairs/1000-pieces');

        self::assertResponseIsSuccessful();
        $ownRows = $crawler->filter('tr.table-active-player');
        self::assertGreaterThan(0, $ownRows->count());
        self::assertStringContainsString('/en/result/' . PuzzleSolvingTimeFixture::TIME_12, (string) $ownRows->first()->filter('a.ps-time-value')->attr('href'));
    }

    /**
     * @return iterable<string, array{string, non-empty-string, non-empty-string}>
     */
    public static function provideRecordPages(): iterable
    {
        yield 'solo 1000' => [
            '/en/ladder/solo/1000-pieces',
            'Fastest 1000-Piece Puzzle Times – Solo Records',
            "What's the fastest time to solve a 1000-piece jigsaw puzzle alone?",
        ];

        yield 'solo 500' => [
            '/en/ladder/solo/500-pieces',
            'Fastest 500-Piece Puzzle Times – Solo Records',
            "What's the fastest time to solve a 500-piece jigsaw puzzle alone?",
        ];

        yield 'solo 2000 (new preset)' => [
            '/en/ladder/solo/2000-pieces',
            'Fastest 2000-Piece Puzzle Times – Solo Records',
            "What's the fastest time to solve a 2000-piece jigsaw puzzle alone?",
        ];

        yield 'pairs 1000' => [
            '/en/ladder/pairs/1000-pieces',
            'Fastest 1000-Piece Puzzle Times – Pair Records',
            'How fast can two people solve a 1000-piece jigsaw puzzle?',
        ];

        yield 'teams 500' => [
            '/en/ladder/groups/500-pieces',
            'Fastest 500-Piece Puzzle Times – Team Records',
            'How fast can a team solve a 500-piece jigsaw puzzle?',
        ];

        yield 'solo 1000 in a country' => [
            '/en/ladder/solo/1000-pieces/country/cz',
            'Fastest 1000-Piece Puzzle Times – Solo Records (Czechia)',
            'Czechia: the fastest solo 1000-piece jigsaw puzzle times',
        ];
    }

    /**
     * @param non-empty-string $expectedTitle
     * @param non-empty-string $expectedDescriptionStart
     */
    #[DataProvider('provideRecordPages')]
    public function testRecordPagesAreTitledForTheFastestTimeSearches(string $path, string $expectedTitle, string $expectedDescriptionStart): void
    {
        $browser = self::createClient();

        $crawler = $browser->request('GET', $path);

        self::assertResponseIsSuccessful();
        self::assertSame($expectedTitle . ' – MySpeedPuzzling', $crawler->filter('title')->text());
        self::assertStringStartsWith($expectedDescriptionStart, $this->metaDescription($crawler));
        self::assertStringStartsWith($expectedTitle, trim($crawler->filter('h1')->text()));
        self::assertSame('http://localhost' . $path, $crawler->filter('link[rel="canonical"]')->attr('href'));
    }

    public function testCountryNameFollowsThePageLanguage(): void
    {
        $browser = self::createClient();

        $crawler = $browser->request('GET', '/de/rangliste/einzelspieler/1000-teile/land/cz');

        self::assertResponseIsSuccessful();
        self::assertSame('Schnellste Zeiten für 1000-Teile-Puzzles – Solo-Rekorde (Tschechien) – MySpeedPuzzling', $crawler->filter('title')->text());
    }

    public function testAPresetAskedThroughTheRecordsPageMovesToItsOwnPath(): void
    {
        $browser = self::createClient();

        $browser->request('GET', '/en/records?type=pairs&pieces=1000');

        self::assertResponseRedirects('/en/ladder/pairs/1000-pieces');
    }

    public function testAnyPieceCountIsABoardThatIsNotIndexed(): void
    {
        $browser = self::createClient();

        $crawler = $browser->request('GET', '/en/records?type=solo&pieces=1200');

        self::assertResponseIsSuccessful();
        self::assertSame('noindex, follow', $browser->getResponse()->headers->get('X-Robots-Tag'));
        self::assertStringStartsWith('Fastest 1200-Piece Puzzle Times', trim($crawler->filter('h1')->text()));
        self::assertSame('http://localhost/en/records?type=solo&pieces=1200', $crawler->filter('link[rel="canonical"]')->attr('href'));
        self::assertCount(1, $crawler->filter('.records-chip-form.active input[value="1200"]'));
    }

    public function testAPeriodIsOpenToEverybodyAndNotIndexed(): void
    {
        $browser = self::createClient();

        $crawler = $browser->request('GET', '/en/ladder/solo/500-pieces?period=last-12-months');

        self::assertResponseIsSuccessful();
        self::assertSame('noindex, follow', $browser->getResponse()->headers->get('X-Robots-Tag'));
        // The canonical page is the board without its filters
        self::assertSame('http://localhost/en/ladder/solo/500-pieces', $crawler->filter('link[rel="canonical"]')->attr('href'));
        self::assertSame('Last 12 months', trim($crawler->filter('a.records-chip.active[aria-current="page"]')->eq(1)->text()));
        // The board's reveal forms carry the period on
        self::assertStringContainsString('period=last-12-months', (string) $browser->getResponse()->getContent());
        self::assertCount(0, $crawler->filter('[data-testid="records-locked-note"]'));
    }

    public function testMembersFiltersAreLocksForEverybodyElse(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', '/en/ladder/solo/500-pieces?first_try=1&unboxed=1&country=cz&period=custom&from=2025-01-01&to=2025-12-31');

        self::assertResponseIsSuccessful();
        // The board without them, and a line saying so
        self::assertCount(1, $crawler->filter('[data-testid="records-locked-note"]'));
        self::assertCount(4, $crawler->filter('button.records-chip-locked[data-bs-target="#membersExclusiveModal"]'));
        self::assertCount(0, $crawler->filter('.records-toggle'));
        self::assertSame('All time', trim($crawler->filter('a.records-chip.active[aria-current="page"]')->eq(1)->text()));
    }

    public function testAMemberFiltersByFirstTriesAndDates(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $crawler = $browser->request('GET', '/en/ladder/solo/500-pieces?first_try=1&period=custom&from=2020-01-01&to=2030-12-31');

        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('[data-testid="records-locked-note"]'));
        self::assertSame('true', $crawler->filter('.records-toggle.active')->attr('aria-pressed'));
        self::assertCount(1, $crawler->filter('details.records-custom[open] input[name="from"][value="2020-01-01"]'));
        // Toggling a filter off is a link that keeps the others
        $unboxedLink = (string) $crawler->filter('.records-toggle:not(.active)')->attr('href');
        self::assertStringContainsString('first_try=1', $unboxedLink);
        self::assertStringContainsString('unboxed=1', $unboxedLink);
    }

    public function testMemberPicksTheCountryFromATypeaheadWhoseOptionsOpenTheRecordsOfThatCountry(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $crawler = $browser->request('GET', '/en/ladder/solo/500-pieces/country/cz');

        self::assertResponseIsSuccessful();

        $select = $crawler->filter('select[data-controller~="country-typeahead"][data-controller~="select-navigate"]');
        self::assertCount(1, $select);

        $options = $select->filter('option');
        self::assertSame('/en/ladder/solo/500-pieces', $options->eq(0)->attr('value'));
        self::assertSame('All countries', trim($options->eq(0)->text()));

        $selected = $select->filter('option[selected]');
        self::assertCount(1, $selected);
        self::assertSame('/en/ladder/solo/500-pieces/country/cz', $selected->attr('value'));
    }

    private function metaDescription(Crawler $crawler): string
    {
        return (string) $crawler->filter('meta[name="description"]')->attr('content');
    }
}
