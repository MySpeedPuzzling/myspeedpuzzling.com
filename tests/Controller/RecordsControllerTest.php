<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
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
        self::assertSame('Records', trim($crawler->filter('nav.leaderboards-nav a.page-tab.active')->text()));
        // What the page is for is said under the list, not above it
        self::assertCount(1, $crawler->filter('[data-live-name-value="LadderTable"] ~ [data-testid="records-about"]'));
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
        $ownRows = $crawler->filter('tr.is-own');
        self::assertGreaterThan(0, $ownRows->count());
        self::assertStringContainsString('/en/result/' . PuzzleSolvingTimeFixture::TIME_12, (string) $ownRows->first()->filter('.times-time a')->attr('href'));
        // After one's own name and, for a phone, before the facts: a look shows one of them (_times.scss)
        self::assertCount(1, $ownRows->first()->filter('.lb-player-you'));
        self::assertCount(1, $ownRows->first()->filter('.lb-player-you > a.lb-name + .label-pill--you'));
        self::assertCount(1, $ownRows->first()->filter('.times-facts > .times-pills > .times-you:first-child'));
    }

    public function testEveryRowKeepsACellForEveryColumnHead(): void
    {
        $browser = self::createClient();

        $table = $browser->request('GET', '/en/ladder/pairs/1000-pieces')->filter('.times-table');

        self::assertSame('table', $table->attr('role'));
        $heads = $table->filter('[role="columnheader"]')->each(static fn (Crawler $head): string => $head->attr('aria-label') ?? trim($head->text()));
        self::assertSame(['#', 'Name', 'Puzzle', 'Date', 'Details', 'Applause and comments', 'Behind the fastest', 'Behind the one above', 'Time'], $heads);

        $rows = $table->filter('tr.times-row');
        self::assertGreaterThan(0, $rows->count());
        $rows->each(static function (Crawler $row) use ($heads): void {
            self::assertCount(count($heads), $row->filter('[role="cell"]'));
            // The date never gives way: the first in its line, in every row
            self::assertCount(1, $row->filter('.times-under > .times-date:first-child time[datetime]'));
        });
    }

    public function testPeopleNobodyHasClaimedYetAreCountedNotShownWithoutAName(): void
    {
        $browser = self::createClient();
        $slot = static fn (int $number): array => ['player_id' => null, 'player_name' => null, 'anonymous_slot' => 'a:018d0000-0000-0000-0000-00000000000' . $number];
        self::getContainer()->get(Connection::class)->executeStatement(
            "UPDATE puzzle_solving_time SET puzzling_type = 'team', team = :team WHERE id = :id",
            [
                'id' => PuzzleSolvingTimeFixture::TIME_12,
                'team' => json_encode(['team_id' => null, 'puzzlers' => [['player_id' => PlayerFixture::PLAYER_REGULAR, 'player_name' => null], $slot(1), $slot(2)]], JSON_THROW_ON_ERROR),
            ],
        );

        $row = $browser->request('GET', '/en/ladder/groups/1000-pieces')->filter('tr.times-row');

        self::assertCount(1, $row);
        self::assertCount(1, $row->filter('.times-people .lb-name'));
        self::assertSame(PlayerFixture::PLAYER_REGULAR_NAME, $row->filter('.times-people .lb-name')->attr('title'), 'the whole name, where a narrow row cuts it');
        self::assertSame('+2', trim($row->filter('[data-testid="anonymous-more"]')->text()));
    }

    /**
     * @return iterable<string, array{string, non-empty-string, non-empty-string, non-empty-string}>
     */
    public static function provideRecordPages(): iterable
    {
        yield 'solo 1000' => [
            '/en/ladder/solo/1000-pieces',
            'Fastest 1000-Piece Puzzle Times – Solo Records',
            'Fastest 1000-piece puzzle times',
            "What's the fastest time to solve a 1000-piece jigsaw puzzle alone?",
        ];

        yield 'solo 500' => [
            '/en/ladder/solo/500-pieces',
            'Fastest 500-Piece Puzzle Times – Solo Records',
            'Fastest 500-piece puzzle times',
            "What's the fastest time to solve a 500-piece jigsaw puzzle alone?",
        ];

        yield 'solo 2000 (new preset)' => [
            '/en/ladder/solo/2000-pieces',
            'Fastest 2000-Piece Puzzle Times – Solo Records',
            'Fastest 2000-piece puzzle times',
            "What's the fastest time to solve a 2000-piece jigsaw puzzle alone?",
        ];

        yield 'pairs 1000' => [
            '/en/ladder/pairs/1000-pieces',
            'Fastest 1000-Piece Puzzle Times – Pair Records',
            'Fastest 1000-piece pair times',
            'How fast can two people solve a 1000-piece jigsaw puzzle?',
        ];

        yield 'teams 500' => [
            '/en/ladder/groups/500-pieces',
            'Fastest 500-Piece Puzzle Times – Team Records',
            'Fastest 500-piece team times',
            'How fast can a team solve a 500-piece jigsaw puzzle?',
        ];

        yield 'solo 1000 in a country' => [
            '/en/ladder/solo/1000-pieces/country/cz',
            'Fastest 1000-Piece Puzzle Times – Solo Records (Czechia)',
            '1000-piece records · Czechia',
            'Czechia: the fastest solo 1000-piece jigsaw puzzle times',
        ];
    }

    /**
     * The heading is short (one line of a phone); the long words stay where the search engines read them
     *
     * @param non-empty-string $expectedTitle
     * @param non-empty-string $expectedHeading
     * @param non-empty-string $expectedDescriptionStart
     */
    #[DataProvider('provideRecordPages')]
    public function testRecordPagesAreTitledForTheFastestTimeSearches(string $path, string $expectedTitle, string $expectedHeading, string $expectedDescriptionStart): void
    {
        $browser = self::createClient();

        $crawler = $browser->request('GET', $path);

        self::assertResponseIsSuccessful();
        self::assertSame($expectedTitle . ' – MySpeedPuzzling', $crawler->filter('title')->text());
        self::assertStringStartsWith($expectedDescriptionStart, $this->metaDescription($crawler));
        self::assertSame($expectedHeading, $crawler->filter('h1')->text());
        self::assertSame('http://localhost' . $path, $crawler->filter('link[rel="canonical"]')->attr('href'));
    }

    public function testCountryNameFollowsThePageLanguage(): void
    {
        $browser = self::createClient();

        $crawler = $browser->request('GET', '/de/rangliste/einzelspieler/1000-teile/land/cz');

        self::assertResponseIsSuccessful();
        self::assertSame('Schnellste Zeiten für 1000-Teile-Puzzles – Solo-Rekorde (Tschechien) – MySpeedPuzzling', $crawler->filter('title')->text());
        self::assertSame('Rekorde, 1000 Teile · Tschechien', $crawler->filter('h1')->text());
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
        self::assertSame('Fastest 1200-piece puzzle times', $crawler->filter('h1')->text());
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
        self::assertSame('500-piece records · 12 months', $crawler->filter('h1')->text());
        $period = $crawler->filter('#filter-period-on');
        self::assertSame('Last 12 months', trim($period->filter('.filter-pill-words')->text()));
        self::assertSame('/en/ladder/solo/500-pieces', $period->filter('a.filter-pill-remove')->attr('href'));
        self::assertCount(1, $crawler->filter('#records-period-last-12-months[checked]'));
        // The board's reveal forms carry the period on
        self::assertStringContainsString('period=last-12-months', (string) $browser->getResponse()->getContent());
        self::assertCount(0, $crawler->filter('[data-testid="records-locked-note"]'));
    }

    /**
     * What an empty board says and offers: the way out of its filters, or a time where none is on
     */
    public function testAnEmptyBoardOffersTheWayOn(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $noFilters = '/en/records?type=solo&pieces=1200';

        $boards = [
            '' => ['No times yet.', 'Add a solve', '/en/puzzle-add'],
            '&country=nz' => ['No times yet: New Zealand', 'Clear all', $noFilters],
            '&first_try=1' => ['Nobody fits this filter', 'Clear all', $noFilters],
            '&country=nz&unboxed=1' => ['Nobody fits both filters', 'Clear all', $noFilters],
        ];

        foreach ($boards as $filters => [$title, $button, $href]) {
            $page = $browser->request('GET', $noFilters . $filters);
            $board = $page->filter('[data-live-name-value="LadderTable"]');
            self::assertCount(1, $page->filter('[data-live-name-value="LadderTable"] ~ [data-testid="records-about"]'), $filters);

            self::assertStringStartsWith($title, $board->filter('.nothing-here-title')->text(), $filters);
            self::assertSame($button, trim($board->filter('.nothing-here-button')->text()), $filters);
            self::assertSame($href, $board->filter('.nothing-here-button')->attr('href'), $filters);
            self::assertCount(0, $board->filter('[data-testid="lb-not-on-board"]'), $filters);
        }
    }

    public function testMembersFiltersAreLocksForEverybodyElse(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', '/en/ladder/solo/500-pieces?first_try=1&unboxed=1&country=cz&period=custom&from=2025-01-01&to=2025-12-31');

        self::assertResponseIsSuccessful();
        // The board without them, and a line saying so
        self::assertCount(1, $crawler->filter('[data-testid="records-locked-note"]'));
        $filters = $crawler->filter('[data-testid="records-filters"]');
        self::assertCount(4, $filters->filter('.filter-line[data-bs-target="#membersExclusiveModal"]'));
        // Only the period is theirs: no pill, field or value of the others
        self::assertSame(['', 'period'], $filters->filter('[data-filter-opens]')->each(static fn (Crawler $pill): string => (string) $pill->attr('data-filter-opens')));
        self::assertCount(0, $filters->filter('.filter-pill--chosen, [name="country"], [name="first_try"], [name="unboxed"], [name="from"], [value="custom"]'));
        self::assertCount(1, $filters->filter('#records-period-all[checked]'));
    }

    public function testAMemberFiltersByFirstTriesAndDates(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $crawler = $browser->request('GET', '/en/ladder/solo/500-pieces?first_try=1&period=custom&from=2020-01-01&to=2030-12-31');

        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('[data-testid="records-locked-note"]'));
        self::assertSame('true', $crawler->filter('a#filter-first_try')->attr('aria-current'));
        self::assertStringNotContainsString('first_try', (string) $crawler->filter('a#filter-first_try')->attr('href'));
        self::assertSame('1 Jan 2020 – 31 Dec 2030', trim($crawler->filter('#filter-period-on .filter-pill-words')->text()));
        self::assertCount(1, $crawler->filter('#records-period-custom[checked]'));
        self::assertCount(1, $crawler->filter('#records-filters input[name="from"][value="2020-01-01"]'));
        // Toggling a filter off is a link that keeps the others
        $unboxedLink = (string) $crawler->filter('a#filter-unboxed:not([aria-current]):not([role])')->attr('href');
        self::assertStringContainsString('first_try=1', $unboxedLink);
        self::assertStringContainsString('unboxed=1', $unboxedLink);
    }

    public function testTheCountryHasOneNameInThePagesLanguage(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $crawler = $browser->request('GET', '/de/rangliste/einzelspieler/500-teile?country=cz');
        self::assertSame('Rekorde, 500 Teile · Tschechien', $crawler->filter('h1')->text());
        self::assertSame('Tschechien', trim($crawler->filter('#filter-country-on .filter-pill-words')->text()));
        self::assertMatchesRegularExpression('/^Tschechien \(\d+\)$/', trim($crawler->filter('#records-country option[selected]')->text()));

        // By that name, not by the English one or the number of players
        $names = $crawler->filter('#records-country option:not([value=""])')->each(static fn ($option): string => (string) preg_replace('/ \(\d+\)$/', '', trim($option->text())));
        $sorted = $names;
        (new \Collator('de'))->sort($sorted);
        self::assertGreaterThan(2, count($names));
        self::assertSame($sorted, $names);

        // Nobody of this country is there: still its German name
        $crawler = $browser->request('GET', '/de/rangliste/einzelspieler/500-teile?country=no');
        self::assertSame('Norwegen', trim($crawler->filter('#filter-country-on .filter-pill-words')->text()));
        self::assertSame('Norwegen', trim($crawler->filter('#records-country option[selected]')->text()));
    }

    public function testAMemberPicksTheCountryInTheSheetAndTakesItAwayWithTheCross(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $crawler = $browser->request('GET', '/en/ladder/solo/500-pieces');
        $form = $crawler->filter('#records-filters form');
        self::assertSame('/en/records', $form->attr('action'));

        // The form sends every field, the empty ones too: the board's own path comes out of it
        $browser->submit($form->form(), ['country' => 'cz']);
        self::assertResponseRedirects('/en/ladder/solo/500-pieces/country/cz');

        $crawler = $browser->followRedirect();
        self::assertSame('cz', $crawler->filter('#records-country option[selected]')->attr('value'));
        self::assertSame('/en/ladder/solo/500-pieces', $crawler->filter('#filter-country-on a.filter-pill-remove')->attr('href'));
        self::assertSame('/en/ladder/solo/500-pieces', $crawler->filter('.filter-bar a.filter-clear')->attr('href'));

        $browser->submit($crawler->filter('#records-filters form')->form(), ['period' => 'last-12-months', 'unboxed' => '1']);
        self::assertResponseRedirects('/en/ladder/solo/500-pieces/country/cz?period=last-12-months&unboxed=1');
    }

    public function testACountrysOwnPageStaysThatCountryWhenAGuestClearsThePeriod(): void
    {
        $browser = self::createClient();

        $crawler = $browser->request('GET', '/en/ladder/solo/500-pieces/country/cz?period=last-12-months');

        self::assertResponseIsSuccessful();
        self::assertSame('/en/ladder/solo/500-pieces/country/cz', $crawler->filter('.filter-bar a.filter-clear')->attr('href'));
        self::assertSame('500-piece records · Czechia · 12 months', $crawler->filter('h1')->text());
    }

    private function metaDescription(Crawler $crawler): string
    {
        return (string) $crawler->filter('meta[name="description"]')->attr('content');
    }
}
