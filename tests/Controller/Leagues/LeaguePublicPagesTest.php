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
use SpeedPuzzling\Web\Value\League\LeagueValueFormat;
use Twig\Environment;
use SpeedPuzzling\Web\Services\Leagues\LeagueLiveUpdates;
use SpeedPuzzling\Web\Tests\DataFixtures\LeagueFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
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
        self::assertSame(LeagueFixture::SERIES_BROOKFIELD_NAME, $crawler->filter('[data-league-home]')->text());
        self::assertCount(2, $crawler->filter('[data-league-table]'));
        self::assertSame([LeagueFixture::DIVISION_COMPETITIVE_NAME, LeagueFixture::DIVISION_RELAXED_NAME], $crawler->filter('[data-league-division]')->each(static fn (Crawler $node): string => $node->text()));
        // Weeks 1-4 are published, week 5 recorded only: provisional, after 4 of 5 weeks
        self::assertCount(2, $crawler->filter('[data-league-provisional]'));
        self::assertStringContainsString('after 4 of 5 weeks', $crawler->filter('[data-league-state]')->first()->text());
        // The rules line: each strategy's explain(), never a key
        self::assertStringContainsString('Best 4', $crawler->filter('[data-league-rules]')->text());
        self::assertStringNotContainsString('total_time', $crawler->filter('[data-league-rules]')->text());
        // Sides in the Competitive division only, with each side's top 3
        self::assertCount(1, $crawler->filter('[data-league-sides]'));
        self::assertCount(2, $crawler->filter('[data-league-side-top]'));
        // Ranks are the table's own (shared places possible), the team names the organiser's
        self::assertStringContainsString('Tea &amp; Tiles', (string) $browser->getResponse()->getContent());
        self::assertGreaterThan(0, $crawler->filter('[data-league-row][data-league-rank="1"]')->count());
        self::assertCount(0, $crawler->filter('meta[name="robots"][content^="noindex"]'), 'a week counts - the page is indexable');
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
        self::getContainer()->set('competition_standings_cache', new FilesystemAdapter('lg_' . bin2hex(random_bytes(6)), 0, sys_get_temp_dir() . '/league-public-test'));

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
        $topics = explode(' ', (string) $crawler->filter('[data-controller="standing-live"]')->attr('data-standing-live-topic-value'));

        self::assertContains('/leagues/' . LeagueFixture::LEAGUE_PAIRS, $topics);
        self::assertContains('/competition-standings/' . LeagueFixture::VENUE_A, $topics);
        self::assertContains('/competition-standings/' . LeagueFixture::VENUE_B, $topics);
        self::assertSame('/en/league-table/' . LeagueFixture::LEAGUE_PAIRS, $crawler->filter('[data-controller="standing-live"]')->attr('data-standing-live-url-value'));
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
        $container->set('competition_standings_cache', new FilesystemAdapter('lgl_' . bin2hex(random_bytes(6)), 0, sys_get_temp_dir() . '/league-live-test'));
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
        self::assertStringContainsString('text-decoration-line-through', (string) $dropped->first()->attr('class'));
    }

    /**
     * A team with no week played yet is no row of the table: it is named in the muted "Not played yet" group below it -
     * on the public page and on the organiser's.
     */
    public function testATeamWithNoWeekPlayedIsListedUnderTheTable(): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        self::getContainer()->set('competition_standings_cache', new FilesystemAdapter('lg_' . bin2hex(random_bytes(6)), 0, sys_get_temp_dir() . '/league-public-test'));
        self::getContainer()->get(Connection::class)->executeStatement(
            "INSERT INTO league_entrant (id, name, source, created_at, league_id, division_id) VALUES ('018d0060-0000-0000-0000-000000009901', 'Fresh Starters', 'manual', " . TestClock::SQL_NOW . ', :league, :division)',
            ['league' => LeagueFixture::LEAGUE_PAIRS, 'division' => LeagueFixture::LEAGUE_DIVISION_RELAXED],
        );
        self::getContainer()->get(LeagueLiveUpdates::class)->changed(LeagueFixture::LEAGUE_PAIRS);

        $crawler = $browser->request('GET', self::PAGE);
        self::assertResponseIsSuccessful();
        self::assertSame(['Fresh Starters'], $crawler->filter('[data-league-not-played] [data-league-not-played-team]')->each(static fn (Crawler $node): string => $node->text()));
        self::assertStringContainsString('Not played yet', $crawler->filter('[data-league-not-played]')->text());
        self::assertStringNotContainsString('Fresh Starters', implode(' ', $crawler->filter('[data-league-row]')->each(static fn (Crawler $node): string => $node->text())));

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $crawler = $browser->request('GET', '/en/manage-league/' . LeagueFixture::LEAGUE_PAIRS);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-league-not-played] [data-league-not-played-team="018d0060-0000-0000-0000-000000009901"]'));
        self::assertCount(0, $crawler->filter('[data-league-row="018d0060-0000-0000-0000-000000009901"]'));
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
                'cell' => new LeagueWeekCell($status, $status === LeagueCellStatus::Missed || $status === LeagueCellStatus::Waiting || $status === LeagueCellStatus::UnfinishedWithoutLimit ? null : 3600),
                'format' => LeagueValueFormat::Seconds,
            ]));
            $rendered[$status->value] = $html;
        }

        self::assertStringContainsString('1:00:00', $rendered['scored']);
        self::assertStringContainsString('text-decoration-line-through', $rendered['dropped']);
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
        self::assertSame(OrganizationFixture::ORGANIZATION_RIVERBEND_NAME, $crawler->filter('[data-league-home]')->text());
        self::assertSame('/en/organizations/' . OrganizationFixture::ORGANIZATION_RIVERBEND_SLUG, $crawler->filter('[data-league-home]')->attr('href'));
    }

    /**
     * Review #3: a league round's presence read before its results were published (roundPublished false, cached 300 s)
     * must not silence the corrections right after publishing - publishing reads it again.
     */
    public function testACorrectionRightAfterPublishingALeagueRoundGivesTheGuestsANewKey(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $container->set('competition_standings_cache', new FilesystemAdapter('lgp_' . bin2hex(random_bytes(6)), 0, sys_get_temp_dir() . '/league-live-test'));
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

        // Weeks 1-4 of a best-4 league: nothing dropped yet; a substitute, a make-up, an incomplete team and a missed week are shown
        self::assertCount(0, $crawler->filter('[data-league-dropped]'));
        self::assertNotContains('dropped', $lines);
        self::assertSame(['incomplete', 'substitute', 'make_up', 'missed'], $lines);

        self::getContainer()->get(Connection::class)->executeStatement('UPDATE competition_round SET results_published_at = ' . TestClock::SQL_NOW . ' WHERE results_published_at IS NULL AND competition_id IN (:a, :b)', ['a' => LeagueFixture::VENUE_A, 'b' => LeagueFixture::VENUE_B]);
        $crawler = $browser->request('GET', self::PAGE);
        self::assertContains('dropped', $crawler->filter('[data-league-legend-line]')->each(static fn (Crawler $line): string => (string) $line->attr('data-league-legend-line')));
    }

    /**
     * Review #2: the embed's base target is _blank - the division links stay in the frame.
     */
    public function testTheEmbedsDivisionLinksStayInTheFrame(): void
    {
        $browser = self::createClient();
        $crawler = $browser->request('GET', self::EMBED);
        $links = $crawler->filter('[data-league-divisions] a');
        self::assertCount(2, $links);
        self::assertSame(['_self', '_self'], $links->each(static fn (Crawler $link): string => (string) $link->attr('target')));
    }
}
