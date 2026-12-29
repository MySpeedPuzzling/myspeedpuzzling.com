<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Leagues;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Query\GetCompetitionStandingsPresence;
use SpeedPuzzling\Web\Query\GetLeaguePublicHead;
use SpeedPuzzling\Web\Results\League\LeagueWeekCell;
use SpeedPuzzling\Web\Services\CompetitionToolkit\CompetitionStandingsLiveUpdates;
use SpeedPuzzling\Web\Services\Leagues\LeagueSnapshots;
use SpeedPuzzling\Web\Tests\DataFixtures\OrganizationFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\League\LeagueCellStatus;
use SpeedPuzzling\Web\Value\League\LeagueSeasonWord;
use SpeedPuzzling\Web\Value\League\LeagueValueFormat;
use Twig\Environment;
use SpeedPuzzling\Web\Services\Leagues\LeagueLiveUpdates;
use SpeedPuzzling\Web\Tests\DataFixtures\LeagueFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\Cache\Adapter\TraceableAdapter;
use Symfony\Component\DomCrawler\Crawler;

/**
 * The public league surfaces (leagues PUB, docs/features/leagues/README.md "Public") on LeagueFixture's pairs league:
 * the page, the `league_table` fragment, the public JSON and the embed - the same tables for a guest, 404 for a league
 * that is not public, no puzzle anywhere, the links from the home and the events, the sitemap and the live signal.
 */
final class LeaguePublicPagesTest extends WebTestCase
{
    private const string PAGE = '/en/leagues/' . LeagueFixture::LEAGUE_PAIRS_SLUG;
    private const string FRAGMENT = '/en/league-table/' . LeagueFixture::LEAGUE_PAIRS;
    private const string JSON = '/api/leagues/' . LeagueFixture::LEAGUE_PAIRS;
    private const string EMBED = '/embed/league/' . LeagueFixture::LEAGUE_PAIRS;

    public function testThePageShowsBothDivisionsWithTheirTablesSidesAndRules(): void
    {
        $browser = self::createClient();
        $crawler = $browser->request('GET', self::PAGE);

        self::assertResponseIsSuccessful();
        self::assertSame(LeagueFixture::LEAGUE_PAIRS_NAME, trim($crawler->filter('[data-league-title]')->text()));
        self::assertSame(['Events', LeagueFixture::SERIES_BROOKFIELD_NAME], $crawler->filter('.page-crumbs-trail a')->each(static fn (Crawler $node): string => $node->text()));
        self::assertCount(2, $crawler->filter('[data-league-table]'));
        // The organiser's division names alone do not say what they are: "Division: …" on each table, "Divisions" is the choice's name
        self::assertSame(['Division: ' . LeagueFixture::DIVISION_COMPETITIVE_NAME, 'Division: ' . LeagueFixture::DIVISION_RELAXED_NAME], $crawler->filter('[data-league-division]')->each(static fn (Crawler $node): string => $node->text()));
        self::assertSame('Divisions', $crawler->filter('.lg-choice > .seg-switch')->attr('aria-label'));
        self::assertSame('Division: ' . LeagueFixture::DIVISION_RELAXED_NAME . ', 3 pairs', $crawler->filter('[data-league-tab-input]')->last()->attr('aria-label'));
        self::assertSame('Division: ' . LeagueFixture::DIVISION_COMPETITIVE_NAME, $crawler->filter('[data-league-grid]')->first()->attr('aria-label'));
        // Weeks 1-4 are published, week 5 recorded only: 4 of 5 weeks counted, a notice for week 5 - nothing provisional
        self::assertCount(2, $crawler->filter('[data-league-state="running"]'));
        self::assertStringContainsString('4 of 5 weeks counted', $crawler->filter('[data-league-progress]')->first()->text());
        self::assertStringNotContainsString('Provisional', (string) $browser->getResponse()->getContent());
        self::assertStringContainsString('Week 5 was played on', $crawler->filter('[data-league-pending]')->first()->text());
        self::assertStringContainsString('once the results of the night are published', $crawler->filter('[data-league-pending]')->first()->text());
        self::assertCount(0, $crawler->filter('[data-league-next-night]'), 'every night is over');
        // The chips: each strategy's own words for this division's season, never a key
        self::assertSame(['Lowest total time wins', 'Best 4 of 5 weeks', 'Missed weeks are dropped before played ones'], $crawler->filter('[data-league-rules]')->first()->filter('li')->each(static fn (Crawler $chip): string => $chip->text()));
        self::assertStringNotContainsString('total_time', $crawler->filter('[data-league-rules]')->text());
        // How scoring works: best N of M once, in plain words
        self::assertStringContainsString('Of the 5 weeks of the season, the best 4 count.', $crawler->filter('[data-league-how-count]')->first()->text());
        self::assertStringNotContainsString('best 4 weeks count', $crawler->filter('[data-league-how]')->first()->text(), 'best N of M is explained once');
        self::assertStringContainsString('During the season, a pair that missed a week is not ranked yet. At the end, 4 weeks played are enough to be ranked', $crawler->filter('[data-league-how]')->first()->text());
        // Division tabs without JavaScript: a radio each, the first checked, the count of its rows
        self::assertCount(2, $crawler->filter('[data-league-tab-input]'));
        self::assertNotNull($crawler->filter('[data-league-tab-input]')->first()->attr('checked'));
        self::assertNull($crawler->filter('[data-league-tab-input]')->last()->attr('checked'));
        self::assertSame(['Competitive 5', 'Relaxed 3'], $crawler->filter('[data-league-choice]')->each(static fn (Crawler $node): string => $node->text()));
        self::assertSame('Pair', $crawler->filter('.lg-col-team')->first()->text());
        // The season facts: the teams not removed (Paper Moons is) in the divisions, the home
        self::assertStringContainsString('8 pairs in 2 divisions', $crawler->filter('[data-league-fact="teams"]')->text());
        $dates = $crawler->filter('[data-league-fact="dates"]')->text();
        self::assertStringContainsString('5 weeks', $dates);
        self::assertSame(1, preg_match_all('/\b20\d\d\b/', $dates), 'The year stands once: "9 Sept – 7 Oct 2026"');
        self::assertStringContainsString(LeagueFixture::SERIES_BROOKFIELD_NAME, $crawler->filter('[data-league-fact="home"]')->text());
        // Every row once in the grid and once as a phone row (a season of up to 8 weeks)
        self::assertCount(2, $crawler->filter('[data-league-phone-rows]'));
        self::assertCount(8, $crawler->filter('[data-league-phone-row]'));
        self::assertStringContainsString('d-none d-sm-block', (string) $crawler->filter('[data-league-grid]')->first()->attr('class'));
        // Sides in the Competitive division only, with each side's top 3
        self::assertCount(1, $crawler->filter('[data-league-sides]'));
        self::assertCount(2, $crawler->filter('[data-league-side-top]'));
        // Ranks are the table's own (shared places possible), the team names the organiser's
        self::assertStringContainsString('Tea &amp; Tiles', (string) $browser->getResponse()->getContent());
        self::assertGreaterThan(0, $crawler->filter('[data-league-row][data-league-rank="1"]')->count());
        self::assertCount(0, $crawler->filter('meta[name="robots"][content^="noindex"]'), 'a week counts - the page is indexable');
    }

    public function testTheTitleSaysOneNameOnceWhenTheLeagueAndItsHomeShareIt(): void
    {
        $browser = self::createClient();
        $both = LeagueFixture::LEAGUE_PAIRS_NAME . ' - ' . LeagueFixture::SERIES_BROOKFIELD_NAME . ' – MySpeedPuzzling';
        self::assertSame($both, $browser->request('GET', self::PAGE)->filter('title')->text());

        self::getContainer()->get(Connection::class)->update('competition_series', ['name' => LeagueFixture::LEAGUE_PAIRS_NAME], ['id' => LeagueFixture::SERIES_BROOKFIELD]);
        self::assertSame(LeagueFixture::LEAGUE_PAIRS_NAME . ' – MySpeedPuzzling', $browser->request('GET', self::PAGE)->filter('title')->text());
    }

    public function testAnEnglishNameThatSaysPairsGetsNoPillInAnotherLanguage(): void
    {
        $crawler = self::createClient()->request('GET', '/de/ligen/' . LeagueFixture::LEAGUE_PAIRS_SLUG);

        self::assertResponseIsSuccessful();
        self::assertSame(LeagueFixture::LEAGUE_PAIRS_NAME, trim($crawler->filter('[data-league-title]')->text()));
    }

    public function testFragmentJsonAndEmbedShowTheSameTableAsThePageForAGuest(): void
    {
        $browser = self::createClient();
        $page = $browser->request('GET', self::PAGE);
        $rows = static fn (Crawler $crawler): array => $crawler->filter('[data-league-row]')->each(static fn (Crawler $row): string => $row->attr('data-league-rank') . ' ' . $row->filter('[data-league-team]')->text());
        $expected = $rows($page);

        $fragment = $browser->request('GET', self::FRAGMENT);
        self::assertResponseIsSuccessful();
        self::assertSame($expected, $rows($fragment));
        self::assertResponseHeaderSame('X-Robots-Tag', 'noindex, nofollow');
        self::assertStringContainsString('<turbo-frame id="standing-table"', (string) $browser->getResponse()->getContent());

        $embed = $browser->request('GET', self::EMBED);
        self::assertResponseIsSuccessful();
        self::assertSame($expected, $rows($embed));

        // The calm tables are our own page's (and its live updates'): on other sites the league keeps its look
        foreach ([$page, $fragment] as $own) {
            self::assertCount(1, $own->filter('.lg-board--calm'));
            self::assertGreaterThan(0, $own->filter('[data-league-sides] .small-table')->count());
        }

        self::assertCount(0, $embed->filter('.lg-board--calm, .small-table, .small-table-card, .lg-person'));
        self::assertGreaterThan(0, $embed->filter('[data-league-sides] > .table')->count());
        self::assertResponseHeaderSame('Content-Security-Policy', 'frame-ancestors *');
        self::assertFalse($browser->getResponse()->headers->has('X-Frame-Options'));

        $browser->request('GET', self::JSON . '?locale=cs');
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Access-Control-Allow-Origin', '*');
        /** @var array{league: array{url: string}, generatedAtMs: mixed, tables: list<array{rows: list<array{rank: null|int, name: string}>}>} $json */
        $json = json_decode((string) $browser->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('http://localhost/ligy/' . LeagueFixture::LEAGUE_PAIRS_SLUG, $json['league']['url']);
        self::assertIsInt($json['generatedAtMs']);
        $jsonRows = [];
        foreach ($json['tables'] as $table) {
            foreach ($table['rows'] as $row) {
                $jsonRows[] = $row['rank'] . ' ' . $row['name'];
            }
        }
        self::assertSame($expected, $jsonRows);
    }

    public function testTheJsonAnswersANotModifiedWhileNothingChanged(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        self::getContainer()->set('competition_standings_cache', new TraceableAdapter(new FilesystemAdapter('lg_' . bin2hex(random_bytes(6)), 0, sys_get_temp_dir() . '/league-public-test')));

        $browser->request('GET', self::JSON);
        $etag = (string) $browser->getResponse()->headers->get('ETag');
        $body = (string) $browser->getResponse()->getContent();
        self::assertNotSame('', $etag);

        $browser->request('GET', self::JSON);
        self::assertSame($body, (string) $browser->getResponse()->getContent(), 'cached with its generatedAtMs - the same body');

        $browser->request('GET', self::JSON, server: ['HTTP_IF_NONE_MATCH' => $etag]);
        self::assertResponseStatusCodeSame(304);

        // A league write starts a new generation: the next answer is computed again
        self::getContainer()->get(LeagueLiveUpdates::class)->changed(LeagueFixture::LEAGUE_PAIRS);
        self::getContainer()->get(Connection::class)->executeStatement('UPDATE league_entrant SET name = :name WHERE id = :id', ['name' => 'Renamed Tiles', 'id' => LeagueFixture::ENTRANT_TEA_AND_TILES]);
        self::getContainer()->get(LeagueLiveUpdates::class)->changed(LeagueFixture::LEAGUE_PAIRS);
        $browser->request('GET', self::JSON);
        self::assertStringContainsString('Renamed Tiles', (string) $browser->getResponse()->getContent());
    }

    /**
     * The cells never name their puzzle (J15) - the JSON and the embed name no puzzle at all; the page and the fragment
     * name the season's puzzles only in "Puzzles this season" (league-division-puzzles, LeaguePuzzlesPagesTest).
     */
    public function testNoPuzzleIsNamedOnAnyPublicSurface(): void
    {
        $browser = self::createClient();
        /** @var list<string> $puzzleNames */
        $puzzleNames = self::getContainer()->get(Connection::class)->fetchFirstColumn(
            'SELECT DISTINCT p.name FROM competition_round_puzzle crp INNER JOIN puzzle p ON p.id = crp.puzzle_id INNER JOIN competition_round r ON r.id = crp.round_id WHERE r.competition_id IN (:a, :b)',
            ['a' => LeagueFixture::VENUE_A, 'b' => LeagueFixture::VENUE_B],
        );
        /** @var list<string> $puzzleIds */
        $puzzleIds = self::getContainer()->get(Connection::class)->fetchFirstColumn(
            'SELECT DISTINCT crp.puzzle_id FROM competition_round_puzzle crp INNER JOIN competition_round r ON r.id = crp.round_id WHERE r.competition_id IN (:a, :b)',
            ['a' => LeagueFixture::VENUE_A, 'b' => LeagueFixture::VENUE_B],
        );
        self::assertNotSame([], $puzzleNames, 'No canary: the league\'s rounds have no puzzle.');

        foreach ([self::PAGE, self::FRAGMENT, self::JSON, self::EMBED] as $url) {
            $browser->request('GET', $url);
            self::assertResponseIsSuccessful();
            $content = (string) $browser->getResponse()->getContent();

            if (in_array($url, [self::PAGE, self::FRAGMENT], true)) {
                self::assertStringContainsString('data-league-puzzles', $content, $url . ' shows the puzzles of the season');
                // The block holds no <div> of its own - everything outside it still names no puzzle
                $content = (string) preg_replace('~<div class="lg-puzzles" data-league-puzzles>.*?</div>~s', '', $content);
            }

            foreach ([...$puzzleNames, ...$puzzleIds] as $needle) {
                self::assertStringNotContainsString($needle, $content, $url . ' names a puzzle of a cell');
            }

            foreach ([LeagueFixture::TICKET_CORNER_CREW, LeagueFixture::ENTRANT_CORNER_CREW] as $needle) {
                self::assertStringNotContainsString($needle, $content, $url . ' shows a ticket or an id');
            }
        }
    }

    public function testALeagueThatIsNotPublicIsNotFoundEverywhere(): void
    {
        $browser = self::createClient();

        // Riverbend: unpublished; Quiet Pines: published, its home series a draft
        foreach ([[LeagueFixture::LEAGUE_RIVERBEND, LeagueFixture::LEAGUE_RIVERBEND_SLUG], [LeagueFixture::LEAGUE_QUIET_PINES, LeagueFixture::LEAGUE_QUIET_PINES_SLUG]] as [$id, $slug]) {
            foreach (['/en/leagues/' . $slug, '/en/league-table/' . $id, '/api/leagues/' . $id, '/embed/league/' . $id] as $url) {
                $browser->request('GET', $url);
                self::assertResponseStatusCodeSame(404, $url);
            }

            // Its own organiser: the unpublished one is their preview (LeaguePreviewTest), the published one of a draft
            // home stays a 404; the other surfaces are 404 for both
            TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
            $browser->request('GET', '/en/leagues/' . $slug);
            self::assertResponseStatusCodeSame($id === LeagueFixture::LEAGUE_RIVERBEND ? 200 : 404);
            foreach (['/en/league-table/' . $id, '/api/leagues/' . $id, '/embed/league/' . $id] as $url) {
                $browser->request('GET', $url);
                self::assertResponseStatusCodeSame(404, $url);
            }
            $browser->restart();
        }

        $browser->request('GET', '/en/leagues/no-such-league');
        self::assertResponseStatusCodeSame(404);
        $browser->request('GET', '/api/leagues/018d0060-0000-0000-0000-0000000009ff');
        self::assertResponseStatusCodeSame(404);
        self::assertSame(['error' => 'not_found'], json_decode((string) $browser->getResponse()->getContent(), true));
    }

    public function testTheHomeAndTheEventsLinkThePublicLeagueOnly(): void
    {
        $browser = self::createClient();
        $link = 'href="/en/leagues/' . LeagueFixture::LEAGUE_PAIRS_SLUG . '"';

        $browser->request('GET', '/en/series/' . LeagueFixture::SERIES_BROOKFIELD_SLUG);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString($link, (string) $browser->getResponse()->getContent());

        /** @var string $slug */
        $slug = self::getContainer()->get(Connection::class)->fetchOne('SELECT slug FROM competition WHERE id = :id', ['id' => LeagueFixture::VENUE_A]);
        $browser->request('GET', '/en/series/' . LeagueFixture::SERIES_BROOKFIELD_SLUG . '/' . $slug);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString($link, (string) $browser->getResponse()->getContent());

        // Unpublished: no link at all
        self::getContainer()->get(Connection::class)->executeStatement('UPDATE league SET published_at = NULL WHERE id = :id', ['id' => LeagueFixture::LEAGUE_PAIRS]);
        $browser->request('GET', '/en/series/' . LeagueFixture::SERIES_BROOKFIELD_SLUG);
        self::assertStringNotContainsString('data-league-links', (string) $browser->getResponse()->getContent());
        $browser->request('GET', '/en/series/' . LeagueFixture::SERIES_BROOKFIELD_SLUG . '/' . $slug);
        self::assertStringNotContainsString('data-league-links', (string) $browser->getResponse()->getContent());
    }

    public function testTheSitemapListsALeagueWithACountedWeekOnly(): void
    {
        $browser = self::createClient();
        $browser->request('GET', '/sitemap-events.xml');
        $sitemap = (string) $browser->getResponse()->getContent();
        self::assertStringContainsString('/en/leagues/' . LeagueFixture::LEAGUE_PAIRS_SLUG . '<', $sitemap);
        self::assertStringContainsString('/ligy/' . LeagueFixture::LEAGUE_PAIRS_SLUG . '<', $sitemap);
        self::assertStringNotContainsString(LeagueFixture::LEAGUE_QUIET_PINES_SLUG, $sitemap);
        self::assertStringNotContainsString(LeagueFixture::LEAGUE_RIVERBEND_SLUG, $sitemap);

        // No week counts publicly any more: out of the sitemap, the page says noindex
        self::getContainer()->get(Connection::class)->executeStatement('UPDATE competition_round SET results_published_at = NULL WHERE competition_id IN (:a, :b)', ['a' => LeagueFixture::VENUE_A, 'b' => LeagueFixture::VENUE_B]);
        $browser->request('GET', '/sitemap-events.xml');
        self::assertStringNotContainsString(LeagueFixture::LEAGUE_PAIRS_SLUG, (string) $browser->getResponse()->getContent());
        $crawler = $browser->request('GET', self::PAGE);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('meta[name="robots"][content^="noindex"]'));
    }

    public function testARoundOfAPublishedLeagueCountsForTheLiveSignal(): void
    {
        self::bootKernel();
        $presence = self::getContainer()->get(GetCompetitionStandingsPresence::class);
        $database = self::getContainer()->get(Connection::class);
        /** @var string $roundId */
        $roundId = $database->fetchOne('SELECT lwr.round_id FROM league_week_round lwr INNER JOIN league_week w ON w.id = lwr.week_id WHERE w.league_id = :league LIMIT 1', ['league' => LeagueFixture::LEAGUE_PAIRS]);

        self::assertTrue($presence->ofRound($roundId)->inPublishedStanding);

        $database->executeStatement('UPDATE league SET published_at = NULL WHERE id = :id', ['id' => LeagueFixture::LEAGUE_PAIRS]);
        self::assertFalse($presence->ofRound($roundId)->inPublishedStanding);
    }

    public function testTheLiveHookNeverThrowsForALeagueThatIsGone(): void
    {
        self::bootKernel();
        self::getContainer()->get(LeagueLiveUpdates::class)->changed('018d0060-0000-0000-0000-0000000009ff');
        self::getContainer()->get(LeagueLiveUpdates::class)->changed('not-a-uuid');
        // Nothing threw
        $this->expectNotToPerformAssertions();
    }

    public function testThePageListensToTheLeagueAndItsPublicEvents(): void
    {
        $browser = self::createClient();
        $crawler = $browser->request('GET', self::PAGE);
        $topics = explode(' ', (string) $crawler->filter('[data-controller~="standing-live"]')->attr('data-standing-live-topic-value'));

        self::assertContains('/leagues/' . LeagueFixture::LEAGUE_PAIRS, $topics);
        self::assertContains('/competition-standings/' . LeagueFixture::VENUE_A, $topics);
        self::assertContains('/competition-standings/' . LeagueFixture::VENUE_B, $topics);
        self::assertSame('/en/league-table/' . LeagueFixture::LEAGUE_PAIRS, $crawler->filter('[data-controller~="standing-live"]')->attr('data-standing-live-url-value'));
    }

    /**
     * The live path end to end (plan-review #2, option c): a result of a league round goes through the event's own hook
     * (CompetitionStandingsLiveUpdates) and gives the guests' cache a new key - also when the event's round presence was
     * read while the league was still unpublished and the league was published afterwards.
     */
    public function testAResultOfALeagueRoundGivesTheGuestsANewKey(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $container->set('competition_standings_cache', new TraceableAdapter(new FilesystemAdapter('lgl_' . bin2hex(random_bytes(6)), 0, sys_get_temp_dir() . '/league-live-test')));
        $database = $container->get(Connection::class);
        /** @var string $roundId */
        $roundId = $database->fetchOne('SELECT lwr.round_id FROM league_week_round lwr INNER JOIN league_week w ON w.id = lwr.week_id INNER JOIN competition_round r ON r.id = lwr.round_id WHERE w.league_id = :league AND r.results_published_at IS NOT NULL LIMIT 1', ['league' => LeagueFixture::LEAGUE_PAIRS]);
        $key = static fn (): string => $container->get(LeagueSnapshots::class)->key($container->get(GetLeaguePublicHead::class)->byId(LeagueFixture::LEAGUE_PAIRS));
        $hook = $container->get(CompetitionStandingsLiveUpdates::class);

        $before = $key();
        $hook->resultsChanged($roundId);
        self::assertNotSame($before, $key(), 'A result of a published league round leaves the guests\' cached league.');

        // The presence read while the league was unpublished, then the league published through its own hook
        $database->executeStatement('UPDATE league SET published_at = NULL WHERE id = :id', ['id' => LeagueFixture::LEAGUE_PAIRS]);
        $hook->resultsChanged($roundId);
        $database->executeStatement('UPDATE league SET published_at = ' . TestClock::SQL_NOW . ' WHERE id = :id', ['id' => LeagueFixture::LEAGUE_PAIRS]);
        $container->get(LeagueLiveUpdates::class)->changed(LeagueFixture::LEAGUE_PAIRS);

        $before = $key();
        $hook->resultsChanged($roundId);
        self::assertNotSame($before, $key(), 'The presence cached before the league was published silences its results.');
    }

    /**
     * Every week published: the tables are final (Q24) and the week beyond the best 4 is struck through.
     */
    public function testOnceEveryWeekCountsTheTableIsFinalWithTheDroppedWeekStruckThrough(): void
    {
        $browser = self::createClient();
        self::getContainer()->get(Connection::class)->executeStatement('UPDATE competition_round SET results_published_at = ' . TestClock::SQL_NOW . ' WHERE results_published_at IS NULL AND competition_id IN (:a, :b)', ['a' => LeagueFixture::VENUE_A, 'b' => LeagueFixture::VENUE_B]);

        $crawler = $browser->request('GET', self::PAGE);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('[data-league-provisional]'));
        self::assertCount(2, $crawler->filter('[data-league-final]'));
        $dropped = $crawler->filter('[data-league-cell] [data-league-dropped]');
        self::assertGreaterThan(0, $dropped->count());
        self::assertStringContainsString('lg-struck', (string) $dropped->first()->attr('class'));
    }

    /**
     * A team with no week played yet is a row of the public grid from day one - without a place, listed last; the
     * organiser's page keeps naming it in its muted "Not played yet" group.
     */
    public function testATeamWithNoWeekPlayedIsARowWithoutAPlace(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        self::getContainer()->set('competition_standings_cache', new TraceableAdapter(new FilesystemAdapter('lg_' . bin2hex(random_bytes(6)), 0, sys_get_temp_dir() . '/league-public-test')));
        self::getContainer()->get(Connection::class)->executeStatement(
            "INSERT INTO league_entrant (id, name, source, created_at, league_id, division_id) VALUES ('018d0060-0000-0000-0000-000000009901', 'Fresh Starters', 'manual', " . TestClock::SQL_NOW . ', :league, :division)',
            ['league' => LeagueFixture::LEAGUE_PAIRS, 'division' => LeagueFixture::LEAGUE_DIVISION_RELAXED],
        );
        self::getContainer()->get(LeagueLiveUpdates::class)->changed(LeagueFixture::LEAGUE_PAIRS);

        $crawler = $browser->request('GET', self::PAGE);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('[data-league-not-played]'));
        $relaxed = $crawler->filter('[data-league-table]')->eq(1);
        $last = $relaxed->filter('[data-league-row]')->last();
        self::assertSame('Fresh Starters', $last->filter('[data-league-team]')->text());
        self::assertSame('', (string) $last->attr('data-league-rank'));
        self::assertSame('–', trim($last->filter('[data-league-total]')->text()));
        // The key says why, from the rules (best 4 at the end: every week counted so far - 4 of them)
        self::assertStringContainsString('Not ranked yet: fewer than 4 weeks played so far', $relaxed->filter('[data-league-legend-line="no_place"]')->text());

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $crawler = $browser->request('GET', '/en/manage-league/' . LeagueFixture::LEAGUE_PAIRS);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-league-not-played] [data-league-not-played-team="018d0060-0000-0000-0000-000000009901"]'));
        self::assertCount(0, $crawler->filter('[data-league-row="018d0060-0000-0000-0000-000000009901"]'));
    }

    /**
     * A team's people from day one (Jan 2026-12): before it has played, a team names its own participants of the
     * league's public events - as the event page lists them: going only (not the waitlist), a substitute link names
     * nobody, a linked player's profile linked (a public one); the same on the fragment, JSON and embed, and never an
     * e-mail.
     */
    public function testATeamNamesItsPeopleBeforeItHasPlayed(): void
    {
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);
        $database->executeStatement(
            "INSERT INTO league_entrant (id, name, source, created_at, league_id, division_id) VALUES ('018d0060-0000-0000-0000-000000009901', 'Fresh Starters', 'manual', " . TestClock::SQL_NOW . ', :league, :division)',
            ['league' => LeagueFixture::LEAGUE_PAIRS, 'division' => LeagueFixture::LEAGUE_DIVISION_RELAXED],
        );
        $team = '018d0060-0000-0000-0000-000000009901';
        LeagueFixture::addRosterPerson($database, '018d0060-0000-0000-0000-000000009911', LeagueFixture::VENUE_A, 'Cleo Captain', $team, email: 'cleo.captain@example.com');
        LeagueFixture::addRosterPerson($database, '018d0060-0000-0000-0000-000000009912', LeagueFixture::VENUE_A, 'Pia Linked', $team, playerId: PlayerFixture::PLAYER_WITH_FAVORITES);
        LeagueFixture::addRosterPerson($database, '018d0060-0000-0000-0000-000000009913', LeagueFixture::VENUE_A, 'Ned Standin', $team, substitute: true);
        LeagueFixture::addRosterPerson($database, '018d0060-0000-0000-0000-000000009914', LeagueFixture::VENUE_A, 'Wanda Waitlist', $team, registrationStatus: 'waitlisted');
        // The same MSP player at the other venue: named once
        LeagueFixture::addRosterPerson($database, '018d0060-0000-0000-0000-000000009915', LeagueFixture::VENUE_B, 'Pia Linked', $team, playerId: PlayerFixture::PLAYER_WITH_FAVORITES);

        $crawler = $browser->request('GET', self::PAGE);
        self::assertResponseIsSuccessful();
        $row = $crawler->filter('[data-league-table]')->eq(1)->filter('[data-league-row]')->reduce(static fn (Crawler $node): bool => $node->filter('[data-league-team]')->text() === 'Fresh Starters');
        self::assertCount(1, $row);
        self::assertSame('Cleo Captain, Pia Linked', $row->filter('[data-league-people]')->text());
        self::assertSame(['Cleo Captain,', 'Pia Linked'], $row->filter('[data-league-people] > .lg-person')->each(static fn (Crawler $person): string => $person->text()), 'a flag, its name and the comma stay on one line');
        self::assertSame('/en/player-profile/' . PlayerFixture::PLAYER_WITH_FAVORITES, $row->filter('[data-league-person-link]')->attr('href'));
        self::assertSame('/en/puzzler-card/' . PlayerFixture::PLAYER_WITH_FAVORITES, $row->filter('[data-league-person-link]')->attr('data-player-card'));

        foreach ([self::PAGE, self::FRAGMENT, self::JSON, self::EMBED] as $url) {
            $browser->request('GET', $url);
            self::assertResponseIsSuccessful();
            $content = (string) $browser->getResponse()->getContent();
            self::assertStringContainsString('Cleo Captain', $content, $url);
            self::assertStringContainsString('Pia Linked', $content, $url);
            self::assertStringNotContainsString('Ned Standin', $content, 'a substitute link names nobody: ' . $url);
            self::assertStringNotContainsString('Wanda Waitlist', $content, 'the waitlist is not going: ' . $url);
            self::assertStringNotContainsString('cleo.captain@example.com', $content, $url);
        }

        // The embed links the profile and opens no card: its page has no script for it
        $embed = $browser->request('GET', self::EMBED);
        self::assertGreaterThan(0, $embed->filter('[data-league-person-link]')->count());
        self::assertCount(0, $embed->filter('[data-player-card]'));
    }

    /**
     * Day one (no week counted yet, week 1 played but not published): every team is a row - no place, no total, every
     * week column empty - with the progress line, the next night, the notice for week 1 and no "without a place" key
     * yet.
     */
    public function testBeforeAnyWeekCountsEveryTeamIsARow(): void
    {
        $browser = self::createClient();
        LeagueFixture::reopenWeeks(self::getContainer()->get(Connection::class), 1, 2, 3, 4, 5);

        $crawler = $browser->request('GET', self::PAGE);
        self::assertResponseIsSuccessful();
        self::assertCount(8, $crawler->filter('[data-league-row]'));
        self::assertCount(8, $crawler->filter('[data-league-row][data-league-rank=""]'));
        self::assertSame(['–'], array_values(array_unique($crawler->filter('[data-league-total]')->each(static fn (Crawler $node): string => trim($node->text())))));
        self::assertCount(5, $crawler->filter('[data-league-table]')->first()->filter('[data-league-week-head]'));
        self::assertStringContainsString('0 of 5 weeks counted', $crawler->filter('[data-league-progress]')->first()->text());
        self::assertStringContainsString('Next night', $crawler->filter('[data-league-next-night]')->first()->text());
        // Week 1's nights are over (moved 4 weeks later, still past) but nothing is published: a notice per division
        self::assertCount(2, $crawler->filter('[data-league-pending]'));
        self::assertStringContainsString('Week 1 was played on', $crawler->filter('[data-league-pending]')->first()->text());
        self::assertCount(0, $crawler->filter('[data-league-legend-line="no_place"]'));
        self::assertStringNotContainsString('No week of this league counts yet', (string) $browser->getResponse()->getContent());
    }

    /**
     * `every_week`: the weeks beyond the best N are struck through as the season goes on - mid-season already (4 of 5
     * counted, best 4: one set aside); `at_end` strikes nothing before the last week (testTheLegendExplainsOnlyWhatTheTablesShow).
     */
    public function testEveryWeekDroppingStrikesASetAsideWeekMidSeason(): void
    {
        $browser = self::createClient();
        self::setCountParams(['n' => 4, 'dropTiming' => 'every_week']);

        $crawler = $browser->request('GET', self::PAGE);
        self::assertResponseIsSuccessful();
        $dropped = $crawler->filter('[data-league-grid] [data-league-cell] [data-league-dropped]');
        self::assertGreaterThan(0, $dropped->count());
        self::assertStringContainsString('lg-struck', (string) $dropped->first()->attr('class'));
        self::assertContains('dropped', $crawler->filter('[data-league-legend-line]')->each(static fn (Crawler $line): string => (string) $line->attr('data-league-legend-line')));
        self::assertStringContainsString('dropped as the season goes on, not only at the end', $crawler->filter('[data-league-how-count]')->first()->text());
    }

    /**
     * `minWeeks`: a team with fewer weeks played has no place - the key's number is the rule's, not the template's.
     */
    public function testMinimumWeeksLeaveTeamsWithoutAPlace(): void
    {
        $browser = self::createClient();
        self::setCountParams(['n' => 4, 'minWeeks' => 5]);

        $crawler = $browser->request('GET', self::PAGE);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('[data-league-row][data-league-rank]')->reduce(static fn (Crawler $row): bool => $row->attr('data-league-rank') !== ''));
        self::assertStringContainsString('fewer than 5 weeks played so far', $crawler->filter('[data-league-legend-line="no_place"]')->first()->text());
        self::assertCount(0, $crawler->filter('[data-league-behind]')->reduce(static fn (Crawler $cell): bool => trim($cell->text()) !== ''));
    }

    /**
     * Who played (README "Who played"): the event side's mark reaches the table - a night with a substitute the league
     * does not count is a missed week marked so, one of the pair missing counts with its own mark; the key and "How
     * scoring works" say both.
     */
    public function testWhoPlayedMarksReachTheTableAndItsKey(): void
    {
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);
        $teams = $database->fetchFirstColumn('SELECT id FROM competition_team WHERE round_id = :round AND result_seconds IS NOT NULL ORDER BY id LIMIT 2', ['round' => LeagueFixture::round('b', 'competitive', 1)]);
        self::assertCount(2, $teams);
        // While the league counts a substitute night like any other, no chip says anything about it
        self::assertStringNotContainsString("Substitute nights don't count", $browser->request('GET', self::PAGE)->filter('[data-league-rules]')->first()->text());
        $database->executeStatement("UPDATE competition_team SET result_line_up = 'substitute' WHERE id = :id", ['id' => $teams[0]]);
        $database->executeStatement("UPDATE competition_team SET result_line_up = 'one_missing' WHERE id = :id", ['id' => $teams[1]]);
        self::setCountParams(['n' => 4, 'substituteNights' => 'not_counted']);

        $crawler = $browser->request('GET', self::PAGE);
        self::assertResponseIsSuccessful();
        $grid = $crawler->filter('[data-league-table]')->first();
        self::assertGreaterThan(0, $grid->filter('[data-league-cell] [data-league-substitute-missed]')->count());
        // A person with a minus, never a character that reads as part of the time (½) or as something else (†)
        self::assertCount(1, $grid->filter('[data-league-cell] [data-league-one-missing]')->first()->filter('i.bi-person-dash[aria-hidden="true"]'));
        self::assertSame('One of the pair was missing - the result counts', $grid->filter('[data-league-cell] [data-league-one-missing] .visually-hidden')->first()->text());
        self::assertCount(1, $grid->filter('[data-league-legend-line="one_missing"] i.bi-person-dash'));
        $lines = $grid->filter('[data-league-legend-line]')->each(static fn (Crawler $line): string => (string) $line->attr('data-league-legend-line'));
        self::assertContains('substitute_not_counted', $lines);
        self::assertContains('one_missing', $lines);
        self::assertStringContainsString('one of the pair was missing', $grid->filter('[data-league-legend-line="one_missing"]')->text());
        self::assertStringContainsString('A night played with a substitute does not count', $grid->filter('[data-league-how]')->text());
        // The "–*" cells come from a rule the chips above the table name (UX review of #1027)
        self::assertStringContainsString("Substitute nights don't count", $crawler->filter('[data-league-rules]')->first()->text());

        // Where the organiser and the judges mark it (desk, judge card): the round's state names the league
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $browser->request('GET', self::getContainer()->get('router')->generate('official_results_round_state', ['roundId' => LeagueFixture::round('b', 'competitive', 1)]));
        self::assertResponseIsSuccessful();
        $state = json_decode((string) $browser->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($state);
        self::assertSame([LeagueFixture::LEAGUE_PAIRS_NAME], $state['substituteNotCountedIn'] ?? null);
    }

    /**
     * Every LeagueCellStatus renders something of its own - a new case must not fall through to a bare value.
     */
    public function testEveryCellStatusRenders(): void
    {
        self::bootKernel();
        $twig = self::getContainer()->get(Environment::class);
        $rendered = [];

        foreach (LeagueCellStatus::cases() as $status) {
            $html = trim($twig->render('league/_cell.html.twig', [
                'season_word' => LeagueSeasonWord::Week,
                'cell' => new LeagueWeekCell($status, $status === LeagueCellStatus::Missed || $status === LeagueCellStatus::Waiting || $status === LeagueCellStatus::UnfinishedWithoutLimit ? null : 3600),
                'format' => LeagueValueFormat::Seconds,
            ]));
            $rendered[$status->value] = $html;
        }

        self::assertStringContainsString('1:00:00', $rendered['scored']);
        self::assertStringContainsString('lg-struck', $rendered['dropped']);
        self::assertStringContainsString('data-league-missed', $rendered['missed']);
        self::assertStringContainsString('fst-italic', $rendered['missed_scored']);
        self::assertStringContainsString('…', $rendered['waiting']);
        self::assertStringContainsString('title=', $rendered['unfinished_without_limit']);
        self::assertStringContainsString('1:00:00', $rendered['not_counted']);
        self::assertCount(count(LeagueCellStatus::cases()), array_unique($rendered), 'Two statuses render the same.');
    }

    /**
     * A league whose home is an organization: its page links it, the crumb leads to it.
     */
    public function testALeagueOfAnOrganizationIsLinkedFromItsPage(): void
    {
        $browser = self::createClient();
        self::getContainer()->get(Connection::class)->executeStatement('UPDATE league SET series_id = NULL, organization_id = :organization WHERE id = :id', ['organization' => OrganizationFixture::ORGANIZATION_RIVERBEND, 'id' => LeagueFixture::LEAGUE_PAIRS]);

        $browser->request('GET', '/en/organizations/' . OrganizationFixture::ORGANIZATION_RIVERBEND_SLUG);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('href="/en/leagues/' . LeagueFixture::LEAGUE_PAIRS_SLUG . '"', (string) $browser->getResponse()->getContent());

        $crawler = $browser->request('GET', self::PAGE);
        self::assertResponseIsSuccessful();
        $home = '/en/organizations/' . OrganizationFixture::ORGANIZATION_RIVERBEND_SLUG;
        self::assertSame(OrganizationFixture::ORGANIZATION_RIVERBEND_NAME, $crawler->filter('.page-crumbs-trail a')->last()->text());
        self::assertSame($home, $crawler->filter('.page-crumbs-trail a')->last()->attr('href'));

        // One Back beside the trail: to the home, or to where the reader came from
        self::assertSame([$home], $crawler->filter('.web-back')->extract(['href']));
        self::assertSame(['/en/events'], $browser->request('GET', self::PAGE . '?return=/en/events&return_title=Events')->filter('.web-back')->extract(['href']));
    }

    /**
     * Review #3: a league round's presence read before its results were published (roundPublished false, cached 300 s)
     * must not silence the corrections right after publishing - publishing reads it again.
     */
    public function testACorrectionRightAfterPublishingALeagueRoundGivesTheGuestsANewKey(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $container->set('competition_standings_cache', new TraceableAdapter(new FilesystemAdapter('lgp_' . bin2hex(random_bytes(6)), 0, sys_get_temp_dir() . '/league-live-test')));
        $database = $container->get(Connection::class);
        /** @var string $roundId */
        $roundId = $database->fetchOne('SELECT lwr.round_id FROM league_week_round lwr INNER JOIN league_week w ON w.id = lwr.week_id INNER JOIN competition_round r ON r.id = lwr.round_id WHERE w.league_id = :league AND r.results_published_at IS NULL LIMIT 1', ['league' => LeagueFixture::LEAGUE_PAIRS]);
        $key = static fn (): string => $container->get(LeagueSnapshots::class)->key($container->get(GetLeaguePublicHead::class)->byId(LeagueFixture::LEAGUE_PAIRS));
        $hook = $container->get(CompetitionStandingsLiveUpdates::class);

        // Results entered while unpublished: the presence is cached with roundPublished = false
        $hook->resultsChanged($roundId);

        $database->executeStatement('UPDATE competition_round SET results_published_at = ' . TestClock::SQL_NOW . ' WHERE id = :id', ['id' => $roundId]);
        $hook->roundChanged($roundId);

        $before = $key();
        $hook->resultsChanged($roundId);
        self::assertNotSame($before, $key(), 'A correction right after publishing a league round is not signalled.');
    }

    /**
     * Review #4 (J20): the legend explains only what the tables show - nothing is struck through while no week is dropped.
     */
    public function testTheLegendExplainsOnlyWhatTheTablesShow(): void
    {
        $browser = self::createClient();
        $crawler = $browser->request('GET', self::PAGE);
        $lines = $crawler->filter('[data-league-legend-line]')->each(static fn (Crawler $line): string => (string) $line->attr('data-league-legend-line'));

        // Weeks 1-4 of a best-4 league (at the end): nothing set aside yet; a missed week, a substitute, a make-up and a
        // team without a place are shown in the Competitive division
        self::assertCount(0, $crawler->filter('[data-league-dropped]'));
        self::assertNotContains('dropped', $lines);
        $competitive = $crawler->filter('[data-league-table]')->first()->filter('[data-league-legend-line]')->each(static fn (Crawler $line): string => (string) $line->attr('data-league-legend-line'));
        self::assertSame(['missed', 'substitute', 'make_up', 'no_place'], $competitive);

        self::getContainer()->get(Connection::class)->executeStatement('UPDATE competition_round SET results_published_at = ' . TestClock::SQL_NOW . ' WHERE results_published_at IS NULL AND competition_id IN (:a, :b)', ['a' => LeagueFixture::VENUE_A, 'b' => LeagueFixture::VENUE_B]);
        $crawler = $browser->request('GET', self::PAGE);
        self::assertContains('dropped', $crawler->filter('[data-league-legend-line]')->each(static fn (Crawler $line): string => (string) $line->attr('data-league-legend-line')));
    }

    /**
     * The embed has no JavaScript of its own for the tabs: a radio and a label per division (no link - its base target
     * is _blank), ids of their own (never a database id), the first division shown; the grid is there.
     */
    /**
     * A league with one division has no tabs (nothing to choose) - its table's heading says which division it is.
     */
    public function testALeagueWithOneDivisionHasNoTabsAndNamesItsDivision(): void
    {
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);
        $database->executeStatement('DELETE FROM league_entrant WHERE division_id = :division', ['division' => LeagueFixture::LEAGUE_DIVISION_RELAXED]);
        $database->executeStatement('DELETE FROM league_division WHERE id = :division', ['division' => LeagueFixture::LEAGUE_DIVISION_RELAXED]);

        $crawler = $browser->request('GET', self::PAGE);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-league-table]'));
        self::assertCount(0, $crawler->filter('[data-league-tab-input]'));
        self::assertCount(0, $crawler->filter('.lg-choice'));
        $heading = $crawler->filter('[data-league-division]');
        self::assertSame('Division: ' . LeagueFixture::DIVISION_COMPETITIVE_NAME, $heading->text());
        self::assertStringNotContainsString('visually-hidden', (string) $heading->attr('class'));
    }

    public function testTheEmbedsDivisionTabsWorkWithoutJavaScript(): void
    {
        $browser = self::createClient();
        $crawler = $browser->request('GET', self::EMBED);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('[data-league-divisions] a'));
        self::assertSame(['league-embed-division-tab-1', 'league-embed-division-tab-2'], $crawler->filter('[data-league-tab-input]')->each(static fn (Crawler $input): string => (string) $input->attr('id')));
        self::assertSame(['league-embed-division-tab-1', 'league-embed-division-tab-2'], $crawler->filter('[data-league-tab]')->each(static fn (Crawler $label): string => (string) $label->attr('for')));
        self::assertNotNull($crawler->filter('[data-league-tab-input]')->first()->attr('checked'));
        self::assertNull($crawler->filter('[data-league-tab-input]')->last()->attr('checked'));
        self::assertCount(2, $crawler->filter('[data-league-grid]'));
        self::assertStringNotContainsString(LeagueFixture::LEAGUE_DIVISION_COMPETITIVE, (string) $browser->getResponse()->getContent());
    }

    /**
     * Every regular night at the same local weekday and time: the facts box says it ("every Wednesday from 19:00"), in
     * the nights' own zone; a long description is clamped with "More".
     */
    public function testTheFactsBoxNamesTheSharedNightAndALongDescriptionHasMore(): void
    {
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);
        // Every night of the league to a Wednesday 19:00 in Chicago (= 00:00 UTC on Thursday), the week it is in kept
        $database->executeStatement(
            "UPDATE competition_round r SET timezone = 'America/Chicago', start_time_known = true,
                starts_at = ((date_trunc('week', r.starts_at) + INTERVAL '2 days 19 hours') AT TIME ZONE 'America/Chicago') AT TIME ZONE 'UTC'
            WHERE r.id IN (SELECT x.round_id FROM league_week_round x INNER JOIN league_week w ON w.id = x.week_id WHERE w.league_id = :league)",
            ['league' => LeagueFixture::LEAGUE_PAIRS],
        );
        $database->executeStatement('UPDATE league SET description = :description WHERE id = :id', ['description' => str_repeat('A long evening of pairs puzzling. ', 12), 'id' => LeagueFixture::LEAGUE_PAIRS]);

        $crawler = $browser->request('GET', self::PAGE);
        self::assertResponseIsSuccessful();
        self::assertSame('every Wednesday from 19:00', trim($crawler->filter('[data-league-fact="dates"] [data-league-fact="time"]')->text()), 'with the dates, one calendar for both');
        self::assertCount(1, $crawler->filter('[data-league-description] [data-league-more]'));
    }

    /**
     * A season of more than 8 weeks: phones get one line per team with the latest counted week, every week on a tap
     * (LeagueTablePartTest holds what a line says) - the wide grid is never squeezed into a phone.
     */
    public function testALongSeasonUnfoldsItsWeeksOnPhones(): void
    {
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);

        foreach (range(6, 9) as $position) {
            $database->executeStatement(
                'INSERT INTO league_week (id, league_id, position, name, starts_on, counts) VALUES (:id, :league, :position, NULL, NULL, true)',
                ['id' => sprintf('018d0060-0000-0000-0000-%012d', 9800 + $position), 'league' => LeagueFixture::LEAGUE_PAIRS, 'position' => $position],
            );
        }
        self::getContainer()->get(LeagueLiveUpdates::class)->changed(LeagueFixture::LEAGUE_PAIRS);

        $crawler = $browser->request('GET', self::PAGE);
        self::assertResponseIsSuccessful();
        self::assertCount(9, $crawler->filter('[data-league-table]')->first()->filter('[data-league-week-head]'));
        $row = $crawler->filter('[data-league-table]')->first()->filter('[data-league-phone-row] details[data-league-row-fold]')->first();
        self::assertStringStartsWith('Week 4:', $row->filter('summary [data-league-row-latest]')->text());
        self::assertGreaterThan(1, $row->filter('[data-league-row-list] > li')->count());
        self::assertStringContainsString('d-none d-sm-block', (string) $crawler->filter('[data-league-grid]')->first()->attr('class'));
        self::assertStringContainsString('4 of 9 weeks counted', $crawler->filter('[data-league-progress]')->first()->text());
    }

    /**
     * The page marks the signed-in player's row by a style of its own, outside the table part - a guest's page has none.
     */
    public function testTheViewersRowIsMarkedByThePageNotByTheTablePart(): void
    {
        $browser = self::createClient();
        $guest = $browser->request('GET', self::PAGE);
        self::assertCount(0, $guest->filter('[data-league-mine]'));
        self::assertCount(0, $guest->filter('[data-league-you]'));

        $linked = $guest->filter('[data-league-row][data-league-players]')->first()->attr('data-league-players');
        self::assertIsString($linked);
        $playerId = explode(' ', $linked)[0];

        TestingLogin::asPlayer($browser, $playerId);
        $page = $browser->request('GET', self::PAGE);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('[data-league-players~="' . $playerId . '"]', $page->filter('style[data-league-mine]')->text());
        self::assertSame($playerId, $page->filter('[data-controller~="league-table"]')->attr('data-league-table-player-value'));
        self::assertCount(0, $page->filter('turbo-frame#standing-table style'));
        self::assertCount(1, $page->filter('[data-testid="times-my-place"]'));
        self::assertGreaterThan(0, $page->filter(sprintf('[data-league-row][data-league-players~="%s"]', $playerId))->count());

        // The colour alone says nothing to somebody who cannot see it: the row has the word, in the grid and on a phone
        foreach (['[data-league-row]', '[data-league-phone-row]'] as $row) {
            $own = $page->filter(sprintf('%s[data-league-players~="%s"]', $row, $playerId));
            self::assertSame('You', $own->filter('[data-league-you]')->text());
            self::assertCount($own->count(), $page->filter($row . ' [data-league-you]'), 'nobody else is "You"');
        }
    }

    /**
     * The page opens with the viewer's own division, unless the address names another one. Nothing about a person is ever in
     * the guests' cached answer, and a guest's `?division=` is a cached answer of its own.
     */
    public function testTheAddressThenTheViewersOwnDivisionIsOpened(): void
    {
        $browser = self::createClient();
        // One kernel and a pool a reset does not empty, as on production
        $browser->disableReboot();
        self::getContainer()->set('competition_standings_cache', new TraceableAdapter(new FilesystemAdapter('ld_' . bin2hex(random_bytes(6)), 0, sys_get_temp_dir() . '/league-division')));
        // Tea & Tiles, first in Relaxed, the second division
        self::getContainer()->get(Connection::class)->executeStatement('UPDATE competition_participant SET player_id = :player WHERE id = :id', ['player' => PlayerFixture::PLAYER_WITH_FAVORITES, 'id' => LeagueFixture::PARTICIPANT_A_TEA_2]);
        $opened = static function (string $url) use ($browser): array {
            $page = $browser->request('GET', $url);
            self::assertResponseIsSuccessful();

            return [$page->filter('[data-league-tab-input][checked]')->attr('value'), $page->filter('[data-testid="times-my-place"]')->count()];
        };

        foreach ([self::PAGE, self::FRAGMENT] as $url) {
            TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_FAVORITES);
            self::assertSame(['2', 1], $opened($url), $url);
            self::assertStringContainsString('private', (string) $browser->getResponse()->headers->get('Cache-Control'), $url);
            $browser->restart();
            self::assertSame(['1', 0], $opened($url), 'The viewer\'s answer was cached for the guests: ' . $url);
            // The guests' cached answer never reaches the player
            TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_FAVORITES);
            self::assertSame(['2', 1], $opened($url), $url);
            $browser->restart();
        }

        self::assertSame(['2', 0], $opened(self::PAGE . '?division=2'));
        self::assertSame(['1', 0], $opened(self::PAGE), 'the address of one guest was cached for all');

        foreach (['?division=3', '?division=overall', '?division=0', '?division[]=2', '?division=2x'] as $unknown) {
            self::assertSame(['1', 0], $opened(self::PAGE . $unknown), $unknown);
        }

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_FAVORITES);
        self::assertSame(['1', 1], $opened(self::PAGE . '?division=1'));
    }

    /**
     * @param array<string, mixed> $params
     */
    private static function setCountParams(array $params): void
    {
        $database = self::getContainer()->get(Connection::class);
        $stored = $database->fetchOne('SELECT rules FROM league WHERE id = :id', ['id' => LeagueFixture::LEAGUE_PAIRS]);
        self::assertIsString($stored);
        $rules = json_decode($stored, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($rules);
        $rules['count'] = ['key' => 'best_n', 'params' => $params];
        $database->executeStatement('UPDATE league SET rules = :rules WHERE id = :id', ['rules' => json_encode($rules, JSON_THROW_ON_ERROR), 'id' => LeagueFixture::LEAGUE_PAIRS]);
        self::getContainer()->get(LeagueLiveUpdates::class)->changed(LeagueFixture::LEAGUE_PAIRS);
    }
}
