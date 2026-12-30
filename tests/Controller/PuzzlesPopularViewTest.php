<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Component\PuzzleSearch;
use SpeedPuzzling\Web\Results\PopularMove;
use SpeedPuzzling\Web\Results\UserPuzzleStatuses;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\PopularPuzzlesSeeding;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Tests\LiveComponentBrowserRequests;
use SpeedPuzzling\Web\Value\PopularWindow;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;
use Symfony\UX\LiveComponent\Test\TestLiveComponent;
use Twig\Environment;

/**
 * The puzzle database's starting view (docs/features/puzzle-overview/popular-puzzles.md "UI"): the strips on top, the
 * window switch, 10 rows of the week + "Show more" through puzzle_search_items, the thin-window fallback - and a search or a filter
 * behaving exactly as before (`period` ignored).
 */
final class PuzzlesPopularViewTest extends WebTestCase
{
    use InteractsWithLiveComponents;
    use LiveComponentBrowserRequests;
    use PopularPuzzlesSeeding;

    private const string ANDROID = 'Mozilla/5.0 (Linux; Android 15; Pixel 8) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Mobile Safari/537.36 MySpeedPuzzling Android/1.0.0; build/1200; Hotwire Native Android; bridge-components: []';
    private const string IOS = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Mobile/15E148 MySpeedPuzzling iOS/1.0.0; build/1200; Hotwire Native iOS; bridge-components: []';

    private KernelBrowser $browser;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        self::quietFixtures();
        self::clearPopularCache();
    }

    protected function tearDown(): void
    {
        self::clearPopularCache();
        parent::tearDown();
    }

    public function testTheStartingViewIsThisWeeksTenRowsWithTheirChipsAndTheStrips(): void
    {
        $week = self::seedPopularWeek();

        $crawler = $this->browser->request('GET', '/en/puzzle');
        self::assertResponseIsSuccessful();

        // Rendered with the page (crawlable), not deferred
        self::assertSame('week', $this->markedPeriod($crawler));
        self::assertSame('/en/puzzle', $crawler->filter('[data-testid="popular-switch"] [data-period="week"]')->attr('href'), 'The default week links the plain page');
        self::assertSame('/en/puzzle?period=month', $crawler->filter('[data-testid="popular-switch"] [data-period="month"]')->attr('href'));

        $rows = $crawler->filter('[data-popular-window="week"] [id^="puzzle-list-item-"]');
        self::assertCount(PuzzleSearch::POPULAR_FIRST_PAGE, $rows);
        self::assertSame('', $crawler->filter('#puzzle-search-count[role="status"]')->text(), 'Empty, but there: it speaks the number of the first search');
        self::assertSame('puzzle-list-item-' . $week['puzzles'][0], $rows->first()->attr('id'), 'Most puzzlers first; rows keyed by the puzzle id');
        self::assertSame('23 puzzlers', trim($crawler->filter('#puzzle-list-item-' . $week['puzzles'][0] . ' [data-popular-puzzlers]')->text()));

        // Chart rows: the place and the movement against the week before in one pill (nobody then: every row is new), the
        // actions behind a quiet ⋯
        self::assertSame(array_map(static fn (int $place): string => $place . ' New', range(1, 10)), $rows->filter('.popular-row-place')->each($this->pill(...)));
        self::assertCount(10, $rows->filter('.lb-move'), 'Said once: nothing behind "N puzzlers"');
        self::assertStringContainsString('not among the popular puzzles the week before', $rows->first()->filter('.lb-move-new')->text());
        self::assertCount(10, $rows->filter('.popular-row-menu .dropdown-menu a[href*="/puzzle-add/"]'));
        self::assertCount(10, $rows->filter('.popular-row-menu .bi-three-dots'));
        self::assertCount(10, $rows->filter('.puzzle-row-picture > .popular-row-place'), 'The place sits on the picture');
        self::assertCount(0, $rows->filter('.puzzle-solved-times'), 'Week and month count people, in words - never "×"');
        self::assertCount(0, $rows->filter('.puzzle-row-disc'), 'A guest has no tick and no heart');

        // The event chip: the event's name, linked to its page
        $chip = $crawler->filter('#puzzle-list-item-' . $week['puzzles'][0] . ' [data-popular-chip="event"]');
        self::assertSame($week['eventName'], trim($chip->text()));
        self::assertStringStartsWith('/en/events/popular-', (string) $chip->attr('href'));

        // "Show more" asks for the week's next rows; no number of puzzles in a popular window
        self::assertStringContainsString('period=week', (string) $crawler->filter('[data-puzzle-load-more-target="button"]')->attr('data-next-url'));
        self::assertStringContainsString('offset=10', (string) $crawler->filter('[data-puzzle-load-more-target="button"]')->attr('data-next-url'));
        self::assertSame('', $crawler->filter('#puzzle-search-count')->text());

        // The strips, server-rendered, keyed rows - on top: Trending, then At events this week, then "Popular"
        foreach (['trending', 'events'] as $strip) {
            self::assertCount(1, $crawler->filter('[data-testid="popular-strip-' . $strip . '"]'), $strip);
        }
        self::assertCount(2, $crawler->filter('.popular-strip'), 'No other strip.');
        self::assertCount(1, $crawler->filter('#popular-event-competition-' . $week['eventId']));
        self::assertSame(
            ['popular-strip-trending', 'popular-strip-events', 'puzzle-search-popular-head', 'puzzle-search-results'],
            $crawler->filter('#popular-strip-trending, #popular-strip-events, #puzzle-search-popular-head, #puzzle-search-results')->each(static fn (Crawler $node): string => (string) $node->attr('id')),
            'In page order.',
        );
        self::assertSame('Trending', trim($crawler->filter('#popular-strip-trending-title')->text()));

        // A tile says why: nobody before = "N puzzlers · new" (puzzle 11: 13 players)
        self::assertSame('13 puzzlers · new', trim($crawler->filter('#popular-strip-trending .popular-card:first-child [data-popular-reason]')->text()));

        // The events card: the initials without a logo, the whole card links the event, its puzzlers this week
        $card = $crawler->filter('#popular-event-competition-' . $week['eventId']);
        self::assertSame('PO', trim($card->filter('.popular-event-initials')->text()));
        self::assertStringStartsWith('/en/events/popular-', (string) $card->filter('a.popular-event-link')->attr('href'));
        self::assertStringContainsString('puzzlers this week', $card->filter('.popular-event-figure')->text());
        self::assertCount(3, $card->filter('.popular-event-puzzle'), 'Three covers at most.');

        // Trending never repeats the list's first 10 rows; its first 4 pictures load at once (the page's first content)
        self::assertSame(array_slice($week['puzzles'], 10), $this->cardIds($crawler, 'trending'));
        self::assertCount(4, $crawler->filter('#popular-strip-trending img[loading="eager"]'));
        self::assertCount(1, $crawler->filter('img[fetchpriority="high"]'), 'One LCP hint.');
        self::assertCount(1, $crawler->filter('#popular-strip-trending .popular-card:first-child img[fetchpriority="high"]'));
        self::assertCount(0, $crawler->filter('[data-popular-window] img[loading="eager"]'), 'The rows are under the strips.');

        // The row's event chip says where it was used - no "Used at N competitions" under it; no sort in a popular window
        self::assertCount(0, $crawler->filter('[data-popular-window] [data-puzzle-used-at-count]'));
        self::assertCount(0, $crawler->filter('.filter-sort'));
    }

    /**
     * A row without an event: "Trending" (players this week >= 10 and >= 3 x its usual week), "New this week" with nobody
     * before
     */
    public function testATrendingRowSaysTrending(): void
    {
        $week = self::seedPopularWeek();
        $players = self::seedPopularPlayers(19);

        $trending = self::seedPopularPuzzle('Lighthouse At Dusk');
        self::seedPopularResults($trending, array_slice($players, 0, 10));
        self::seedPopularResults($trending, array_slice($players, 10, 9), trackedAgo: '-20 days', finishedAgo: '-20 days');
        $fresh = self::seedPopularPuzzle('Orchard In Bloom');
        self::seedPopularResults($fresh, array_slice($players, 0, 10));

        $rows = new Crawler($this->items('/en/puzzle-search-items?period=week&offset=10')['html']);

        self::assertSame('Trending', trim($rows->filter('#puzzle-list-item-' . $trending . ' [data-popular-chip="trending"]')->text()));
        self::assertSame('New this week', trim($rows->filter('#puzzle-list-item-' . $fresh . ' [data-popular-chip="new-this-week"]')->text()));
        self::assertNotContains($trending, $week['puzzles']);
    }

    /**
     * A long event name: the chip shows the event's shortcut, the full name in `title`
     */
    public function testAnEventChipShowsTheShortcut(): void
    {
        $week = self::seedPopularWeek();
        self::getContainer()->get(Connection::class)->executeStatement("UPDATE competition SET shortcut = 'PWO' WHERE id = :id", ['id' => $week['eventId']]);

        $chip = $this->browser->request('GET', '/en/puzzle')->filter('#puzzle-list-item-' . $week['puzzles'][0] . ' [data-popular-chip="event"]');
        self::assertSame('PWO', trim($chip->text()));
        self::assertSame($week['eventName'], $chip->attr('title'));
    }

    /**
     * @return list<string> the puzzle ids of a strip's cards, in order
     */
    private function cardIds(Crawler $crawler, string $strip): array
    {
        return $crawler->filter("#popular-strip-{$strip} .popular-card")->each(
            static fn (Crawler $card): string => substr((string) $card->attr('id'), strlen("popular-{$strip}-")),
        );
    }

    /**
     * The apps refresh the page after Back by its address: opened without a filter, it has one by then. The list is found by
     * its id, so another one there emptied the list and lost the place (NativePageRefreshScriptTest)
     */
    public function testTheListHasOneIdWhateverTheAddressSays(): void
    {
        foreach (['' => false, '?period=month' => false, '?pieces=495-505' => true, '?search=Popular' => true] as $query => $comesLater) {
            $crawler = $this->browser->request('GET', '/en/puzzle' . $query);
            self::assertResponseIsSuccessful();
            $list = $crawler->filter('[data-live-name-value="PuzzleSearch"]');

            self::assertSame(['puzzle-search'], $list->extract(['id']), $query);
            self::assertSame($comesLater, str_contains((string) $list->attr('data-action'), 'live:connect->live#$render'), $query);
            self::assertCount(1, $crawler->filter('#puzzle-search'), $query);
        }
    }

    /**
     * Turbo scrolls to the old place as soon as the page is there: a list that came after it was still empty then
     */
    public function testBackToAFilteredListBringsItsRowsWithThePage(): void
    {
        foreach (['?pieces=500', '?search=Puzzle'] as $query) {
            $rows = fn (Crawler $crawler): array => $crawler->filter('#puzzle-search [id^="puzzle-list-item-"]')->extract(['id']);

            $first = $this->browser->request('GET', '/en/puzzle' . $query);
            self::assertSame([], $rows($first), 'A new visit: the page first');

            // The list's own word about itself, as Back sends it (assets/kept_rows.js)
            $shown = $this->browserLiveRequest($this->browser, $first->filter('#puzzle-search'));
            $kept = (string) $shown->filter('#puzzle-search')->attr('data-kept-rows');
            self::assertNotSame([], $rows($shown));

            $back = $this->browser->request('GET', '/en/puzzle' . $query, server: [
                'HTTP_X_KEPT_ROWS' => rawurlencode('[' . $kept . ']'),
            ]);
            self::assertResponseIsSuccessful();
            self::assertSame($rows($shown), $rows($back), $query);
            self::assertCount(0, $back->filter('[data-testid="remembered-note"]'));
        }

        $this->browser->request('GET', '/en/puzzle');
        self::assertNull($this->browser->getCrawler()->filter('#puzzle-search')->attr('data-kept-rows'), 'The starting view comes with its rows anyway.');
    }

    public function testAPickedWindowRendersWithThePageAndAllTimeIsTheMostSolvedList(): void
    {
        self::seedPopularWeek();

        $crawler = $this->browser->request('GET', '/en/puzzle?period=month');
        self::assertResponseIsSuccessful();
        self::assertSame('month', $this->markedPeriod($crawler));
        self::assertCount(PuzzleSearch::POPULAR_FIRST_PAGE, $crawler->filter('[data-popular-window="month"] [id^="puzzle-list-item-"]'), '`period` alone keeps the first render (no loading="defer")');
        self::assertStringContainsString('period=month', (string) $crawler->filter('[data-puzzle-load-more-target="button"]')->attr('data-next-url'));

        $crawler = $this->browser->request('GET', '/en/puzzle?period=all-time');
        self::assertResponseIsSuccessful();
        self::assertSame('all-time', $this->markedPeriod($crawler));
        self::assertGreaterThan(0, $crawler->filter('[id^="puzzle-list-item-"]')->count());
        self::assertCount(0, $crawler->filter('[data-popular-puzzlers]'), 'All time keeps the solved count');
        self::assertSame('1', trim($crawler->filter('[id^="puzzle-list-item-"] .popular-row-place')->first()->text()), 'All time: the same chart rows');
        self::assertCount(0, $crawler->filter('[id^="puzzle-list-item-"] .lb-move'), 'All time: no movement');
        self::assertMatchesRegularExpression('/^\d+ puzzles$/', $crawler->filter('#puzzle-search-count')->text());
        self::assertStringNotContainsString('period=', (string) $crawler->filter('[data-puzzle-load-more-target="button"]')->attr('data-next-url'), 'All time appends the most-solved pages as always');
        self::assertCount(1, $crawler->filter('[data-testid="popular-strip-trending"]'), 'The strips stay in every window');
        self::assertCount(1, $crawler->filter('.filter-sort'), 'All time keeps its sort');
        self::assertCount(1, $crawler->filter('a[href="#top"]'), 'A long list ends with the way back up');
        self::assertCount(0, $crawler->filter('[data-puzzle-load-more-target="footer"] a[href="#top"]'), 'Not in the footer: it is emptied with the last page');

        // A term or a filter: deferred as before, the window ignored
        $crawler = $this->browser->request('GET', '/en/puzzle?period=month&search=Popular');
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('[id^="puzzle-list-item-"]'), 'A search deep link stays deferred');
    }

    public function testPickingTheDefaultWeekLeavesNoPeriodInTheUrl(): void
    {
        self::seedPopularWeek();
        $component = $this->component(['period' => 'month']);
        $component->render();
        self::assertSame('month', $this->props($component)->period);

        // The library builds the URL from the props (http_build_query drops null): a week pick is no `period`
        $this->browser->setServerParameter('HTTP_X_LIVE_URL', '/en/puzzle?period=month');
        $component->call('changePeriod', ['period' => 'week']);
        self::assertNull($this->props($component)->period);
        self::assertSame('/en/puzzle', $component->response()->headers->get('X-Live-Url'));
        self::assertSame('week', $this->markedPeriod(new Crawler($component->render()->toString())));

        $component->call('changePeriod', ['period' => 'all-time']);
        self::assertSame('all-time', $this->props($component)->period);
        self::assertSame('/en/puzzle?period=all-time', $component->response()->headers->get('X-Live-Url'));

        // An unknown window is no pick
        $component->call('changePeriod', ['period' => 'fortnight']);
        self::assertNull($this->props($component)->period);
    }

    public function testASearchOrAFilterIgnoresTheWindow(): void
    {
        self::seedPopularWeek();

        foreach ([['search' => 'Popular Week'], ['pieces' => '1000'], ['brandId' => '018d0009-5d9f-7e70-9d8b-7f4a6a4f0d8f']] as $filter) {
            $component = $this->component($filter + ['period' => 'month']);
            $crawler = new Crawler($component->refresh()->render()->toString());

            self::assertNull($this->props($component)->period, 'The window means nothing under ' . array_key_first($filter));
            self::assertCount(0, $crawler->filter('[data-testid="popular-switch"]'));
            self::assertCount(0, $crawler->filter('[data-popular-puzzlers]'));
            self::assertCount(0, $crawler->filter('.popular-strip'));
        }

        // The filtered list as before: the catalogue's count and its own paging (SQL-seeded puzzles carry no search keys -
        // a pieces filter instead of a term)
        $crawler = new Crawler($this->component(['pieces' => '1000', 'period' => 'week'])->refresh()->render()->toString());
        self::assertGreaterThan(0, $crawler->filter('[id^="puzzle-list-item-"]')->count());
        self::assertMatchesRegularExpression('/^\d+ puzzles?$/', $crawler->filter('#puzzle-search-count')->text());
        self::assertStringNotContainsString('period=', (string) $crawler->filter('[data-puzzle-load-more-target="button"]')->attr('data-next-url'));
    }

    public function testThePlaceAndItsChangeAreOnePill(): void
    {
        $week = PopularWindow::Week;
        $pill = fn (int $place, null|PopularMove $move): Crawler => new Crawler(self::getContainer()->get(Environment::class)->render('puzzle/_row_picture.html.twig', [
            'puzzle_id' => PuzzleFixture::PUZZLE_500_01,
            'name' => 'Puzzle',
            'brand' => null,
            'image' => null,
            'ratio' => null,
            'statuses' => UserPuzzleStatuses::empty(),
            'with_difficulty' => false,
            'tier' => null,
            'place' => $place,
            'move' => $move,
        ]))->filter('.puzzle-row-place');

        self::assertSame("3 ▲\u{a0}2", $this->pill($pill(3, PopularMove::between(3, 5, $week))));
        self::assertSame("12 ▼\u{a0}2", $this->pill($pill(12, PopularMove::between(12, 10, $week))));
        self::assertSame('100 New', $this->pill($pill(100, PopularMove::between(100, null, $week))));

        // The same place: the number alone, the sentence for screen readers only
        $same = $pill(4, PopularMove::between(4, 4, $week));
        self::assertSame('4', $this->pill($same));
        self::assertSame('Same place as the week before', $same->filter('.visually-hidden')->text());
        self::assertSame('puzzle-row-place popular-row-place', $same->attr('class'));
        self::assertSame('4', trim($pill(4, null)->text()));
    }

    /**
     * What the morph between the views leans on (the library pairs elements by id; it never removes a `data-live-ignore`
     * element, and replaces an element's content when its id changed): the strips sit in wrappers whose id says starting
     * view or search - else they stayed over a filter's results - and every view's list sits in `#puzzle-search-results`
     * (else a month → All time switch kept rows of the other list)
     */
    public function testTheViewsKeepTheIdsTheirMorphNeeds(): void
    {
        self::seedPopularWeek();

        foreach ([[], ['period' => 'month'], ['period' => 'all-time']] as $data) {
            $crawler = new Crawler($this->component($data)->render()->toString());
            self::assertCount(1, $crawler->filter('#puzzle-search-results'));
            self::assertCount(1, $crawler->filter('#puzzle-search-strips-on > #popular-strip-trending'));
            self::assertCount(1, $crawler->filter('#puzzle-search-events-strip-on > #popular-strip-events'));
        }

        $crawler = new Crawler($this->component(['pieces' => '1000'])->render()->toString());
        self::assertCount(1, $crawler->filter('#puzzle-search-results'));
        self::assertCount(1, $crawler->filter('#puzzle-search-events-strip-off'));
        self::assertCount(1, $crawler->filter('#puzzle-search-strips-off'));
        self::assertCount(0, $crawler->filter('#puzzle-search-strips-on, #puzzle-search-events-strip-on'));
    }

    public function testShowMoreAppendsTheWindowsNextRowsThenOffersTheWholeCatalogue(): void
    {
        $week = self::seedPopularWeek(35);

        $first = $this->items('/en/puzzle-search-items?period=week&offset=10');
        self::assertTrue($first['hasMore']);
        self::assertSame('/en/puzzle-search-items?period=week&offset=30', $first['nextUrl']);
        self::assertNull($first['endHtml'] ?? null);
        $rows = new Crawler($first['html'])->filter('[id^="puzzle-list-item-"]');
        self::assertCount(20, $rows->filter('[data-popular-puzzlers]'));
        self::assertSame('puzzle-list-item-' . $week['puzzles'][10], $rows->first()->attr('id'));
        self::assertSame('11 New', $this->pill($rows->first()->filter('.popular-row-place')), 'The places go on from the offset.');

        $last = $this->items((string) $first['nextUrl']);
        self::assertFalse($last['hasMore']);
        self::assertNull($last['nextUrl']);
        self::assertCount(5, new Crawler($last['html'])->filter('[id^="puzzle-list-item-"]'));
        self::assertSame('/en/puzzle?period=all-time', new Crawler((string) ($last['endHtml'] ?? ''))->filter('[data-testid="popular-browse-all"]')->attr('href'));

        // A term or a filter: the search's own next page, the window ignored
        $filtered = $this->items('/en/puzzle-search-items?period=week&offset=20&pieces=1000');
        self::assertArrayNotHasKey('endHtml', $filtered);
        self::assertGreaterThan(0, new Crawler($filtered['html'])->filter('[id^="puzzle-list-item-"]')->count());
        self::assertCount(0, new Crawler($filtered['html'])->filter('[data-popular-puzzlers]'));
        self::assertCount(0, new Crawler($filtered['html'])->filter('.popular-row'), 'A filter keeps the cards.');

        // All time's next page on the starting view: chart rows numbered on from the offset
        $allTime = new Crawler($this->items('/en/puzzle-search-items?offset=20')['html']);
        self::assertSame('21', trim($allTime->filter('.popular-row-place')->first()->text()));
        self::assertStringNotContainsString('period=', (string) $filtered['nextUrl']);
    }

    public function testAWeekShorterThanTenRowsShowsAllOfItInOnePage(): void
    {
        // 10 rows exactly: no "Show more", the end link at once
        self::seedPopularWeek(10);

        $crawler = $this->browser->request('GET', '/en/puzzle');
        self::assertSame('week', $this->markedPeriod($crawler));
        self::assertCount(0, $crawler->filter('[data-puzzle-load-more-target="button"]'));
        self::assertCount(1, $crawler->filter('[data-puzzle-load-more-target="footer"] [data-testid="popular-browse-all"]'));
    }

    public function testAThinWeekFallsBackToTheMonthAndAPickedEmptyWeekSaysSo(): void
    {
        // 12 puzzles solved 10 days ago: nothing this week, the month has them all
        $players = self::seedPopularPlayers(5);

        for ($i = 1; $i <= 12; $i++) {
            $puzzleId = self::seedPopularPuzzle(sprintf('Last Month Puzzle %02d', $i));
            self::seedPopularResults($puzzleId, $players, trackedAgo: '-10 days', finishedAgo: '-10 days');
        }

        $crawler = $this->browser->request('GET', '/en/puzzle');
        self::assertSame('month', $this->markedPeriod($crawler), 'The switch marks the window shown');
        self::assertCount(10, $crawler->filter('[data-popular-window="month"] [id^="puzzle-list-item-"]'));

        // The week picked: one line and the offer of the month; kept in the URL (it is not what the default shows)
        $component = $this->component(['period' => 'week']);
        $crawler = new Crawler($component->render()->toString());
        self::assertSame('week', $this->props($component)->period);
        self::assertSame('week', $this->markedPeriod($crawler));
        self::assertStringContainsString('Nothing popular this week yet.', $crawler->filter('[data-testid="popular-empty"]')->text());
        self::assertSame('month', $crawler->filter('[data-testid="popular-empty"] [data-period]')->attr('data-period'));
        self::assertCount(0, $crawler->filter('[id^="puzzle-list-item-"]'));
        self::assertCount(0, $crawler->filter('.alert-warning'), 'Not the search\'s "no puzzle matches"');
    }

    public function testTheViewersOwnTimesAndStatusesStayOnThePopularRows(): void
    {
        $week = self::seedPopularWeek();
        self::seedPopularResults($week['puzzles'][0], [PlayerFixture::PLAYER_REGULAR]);
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $this->browser->request('GET', '/en/puzzle');
        self::assertResponseIsSuccessful();
        $row = $crawler->filter('#puzzle-list-item-' . $week['puzzles'][0]);
        self::assertMatchesRegularExpression('/^You \d/', trim($row->filter('.puzzle-times-info .puzzle-row-fact-mine')->text()), 'His best time on the row');
        self::assertCount(0, $row->filter('.puzzle-row-fact-usual'), '… instead of the usual time');
        self::assertSame('solved', $row->filter('.puzzle-mark-' . $week['puzzles'][0] . ' .puzzle-row-disc')->attr('data-mark'), 'The tick on the picture');
        self::assertCount(1, $row->filter('.puzzle-row-badges [data-status="solved"]'), 'The pill the styles hide while the tick says it');
    }

    /**
     * All time: the usual solo time, then the count as a number with ×; both also in words. A single solo time is
     * somebody's own, never "usual".
     */
    public function testAllTimeRowsSayTheUsualTimeAndTheSolves(): void
    {
        self::seedPopularWeek();
        $connection = self::getContainer()->get(Connection::class);
        $rowOf = fn (): Crawler => $this->browser->request('GET', '/en/puzzle?period=all-time')->filter('#puzzle-list-item-' . PuzzleFixture::PUZZLE_500_01);
        $seed = static function (int $median, int $fastest) use ($connection): void {
            $connection->executeStatement(
                'INSERT INTO puzzle_statistics (puzzle_id, solved_times_count, solved_times_solo_count, median_time_solo, fastest_time_solo)
                VALUES (:puzzle, 12459, 12000, :median, :fastest)
                ON CONFLICT (puzzle_id) DO UPDATE SET solved_times_count = 12459, median_time_solo = :median, fastest_time_solo = :fastest',
                ['puzzle' => PuzzleFixture::PUZZLE_500_01, 'median' => $median, 'fastest' => $fastest],
            );
            self::getContainer()->get('popular_puzzles_cache')->clear();
        };

        $seed(4380, 2900);
        $row = $rowOf();
        self::assertSame('Usual solo time: 1 h 13', self::plain($row->filter('.puzzle-row-fact-usual')->attr('title')));
        self::assertSame('1 h 13', self::plain($row->filter('.puzzle-row-fact-usual > span[aria-hidden]')->text()));
        self::assertSame('12459×', self::plain($row->filter('.puzzle-solved-times > span[aria-hidden]')->text()));
        self::assertStringContainsString('12459', self::plain($row->filter('.puzzle-solved-times > .visually-hidden')->text()));

        $seed(4380, 4380);
        self::assertCount(0, $rowOf()->filter('.puzzle-row-fact-usual'), 'One solo time only');
    }

    /**
     * An action of the ⋯ menu changes the picture's heart in every list of the page, without a reload.
     */
    public function testTheWishlistSetsAndClearsTheHeartOnThePicture(): void
    {
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $connection = self::getContainer()->get(Connection::class);
        $puzzle = $connection->fetchOne(
            'SELECT p.id FROM puzzle p WHERE p.approved = true AND p.hide_until IS NULL
                AND NOT EXISTS (SELECT 1 FROM wish_list_item w WHERE w.puzzle_id = p.id AND w.player_id = :player)
                AND NOT EXISTS (SELECT 1 FROM puzzle_solving_time t WHERE t.puzzle_id = p.id AND (t.player_id = :player OR t.team::text LIKE :like))
            ORDER BY p.id LIMIT 1',
            ['player' => PlayerFixture::PLAYER_WITH_STRIPE, 'like' => '%' . PlayerFixture::PLAYER_WITH_STRIPE . '%'],
        );
        self::assertIsString($puzzle);

        $mark = function (string $path) use ($puzzle): Crawler {
            $this->browser->request('POST', $path, server: [
                'HTTP_TURBO_FRAME' => 'modal-frame',
                'HTTP_ACCEPT' => 'text/vnd.turbo-stream.html, text/html',
            ]);
            self::assertResponseIsSuccessful();
            $stream = new Crawler((string) $this->browser->getResponse()->getContent())->filter("turbo-stream[targets=\".puzzle-mark-{$puzzle}\"]");
            self::assertCount(1, $stream);
            self::assertSame('update', $stream->attr('action'));

            return $stream;
        };

        self::assertStringContainsString('data-mark="wishlist"', $mark("/en/wishlist/{$puzzle}/add")->html());
        self::assertStringNotContainsString('data-mark', $mark("/en/remove-from-wish-list/{$puzzle}")->html());
    }

    public function testEachPlatformGetsItsOwnSwitch(): void
    {
        self::seedPopularWeek();

        $crawler = $this->browser->request('GET', '/en/puzzle');
        self::assertCount(1, $crawler->filter('.seg-switch.popular-switch:not(.seg-switch--android) .popular-switch-option.active[aria-current="true"][data-period="week"]'));

        $crawler = $this->browser->request('GET', '/en/puzzle', server: ['HTTP_USER_AGENT' => self::IOS]);
        self::assertCount(1, $crawler->filter('.seg-switch.popular-switch:not(.seg-switch--android) .popular-switch-option.active[data-period="week"]'));
        self::assertCount(0, $crawler->filter('.popular-switch .btn'));

        $crawler = $this->browser->request('GET', '/en/puzzle', server: ['HTTP_USER_AGENT' => self::ANDROID]);
        self::assertCount(1, $crawler->filter('.seg-switch--android.popular-switch .popular-switch-option.active[data-period="week"]'));
    }

    /**
     * @param array<string, mixed> $data
     */
    private function component(array $data): TestLiveComponent
    {
        $component = $this->createLiveComponent('PuzzleSearch', $data, $this->browser);
        $component->setRouteLocale('en');

        return $component;
    }

    private function props(TestLiveComponent $component): PuzzleSearch
    {
        $puzzleSearch = $component->component();
        self::assertInstanceOf(PuzzleSearch::class, $puzzleSearch);

        return $puzzleSearch;
    }

    /**
     * What is seen in the pill on the picture: the place, then its change (the sentence behind it is for screen readers)
     */
    private function pill(Crawler $pill): string
    {
        $change = $pill->filter('.lb-move > [aria-hidden="true"]');

        return trim((string) $pill->getNode(0)?->firstChild?->textContent) . ($change->count() === 0 ? '' : ' ' . $change->text());
    }

    private function markedPeriod(Crawler $crawler): null|string
    {
        $marked = $crawler->filter('[data-testid="popular-switch"] [aria-current="true"]');

        return $marked->count() === 1 ? $marked->attr('data-period') : null;
    }

    /**
     * @return array{html: string, hasMore: bool, nextUrl: null|string, countLabel: string, endHtml?: null|string}
     */
    private function items(string $url): array
    {
        $this->browser->request('GET', $url);
        self::assertResponseIsSuccessful();

        /** @var array{html: string, hasMore: bool, nextUrl: null|string, countLabel: string, endHtml?: null|string} $data */
        $data = json_decode((string) $this->browser->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);

        return $data;
    }

    private static function plain(null|string $text): string
    {
        return trim((string) preg_replace('/[\s\x{00A0}\x{202F}]+/u', ' ', (string) $text));
    }
}
