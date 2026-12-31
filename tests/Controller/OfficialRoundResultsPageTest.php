<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use SpeedPuzzling\Web\Tests\TestClock;
use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\AddPuzzleSolvingTime;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionSeriesFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OfficialResultsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\QueryCountAssertions;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Tests\FoldAssertions;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The public round page with the organiser's published official results (docs/features/competitions-management/official-results.md),
 * on OfficialResultsFixture's "Results Cup" - Group A is published, Group B and Pairs are not.
 */
final class OfficialRoundResultsPageTest extends WebTestCase
{
    use FoldAssertions;

    use QueryCountAssertions;

    private const string GROUP_A_URL = '/en/events/results-cup/results/group-a';
    private const string GROUP_B_URL = '/en/events/results-cup/results/group-b';
    private const string PAIRS_URL = '/en/events/results-cup/results/pairs';
    private const string EVENT_URL = '/en/events/results-cup';
    private const string ADMIN_USER_ID = 'auth0|admin003';

    public function testAnUnpublishedRoundShowsNoOfficialResults(): void
    {
        $browser = self::createClient();

        $browser->request('GET', self::GROUP_B_URL);

        $this->assertResponseIsSuccessful();
        $this->assertSelectorNotExists('[data-official-results]');
        $this->assertSelectorNotExists('[data-round-player-times]');
        // Nobody added a time - the page says so, as without official results
        $this->assertSelectorTextContains('main', 'No results yet');
        $this->assertSelectorTextNotContains('main', 'Gina Quick');
        self::assertStringContainsString('ranked by time', (string) $browser->getCrawler()->filter('meta[name="description"]')->attr('content'));
    }

    /**
     * With large letters a round's rows stand on two storeys, at online events only after 28 February 2027 (_times.scss)
     */
    public function testThePagesOfAnOnlineEventKeepTheRowsOfTheirRounds(): void
    {
        $browser = self::createClient();
        $edition = '/en/series/euro-jigsaw-jam-series/ejj-68-february-2026';
        $pages = [self::GROUP_A_URL, self::EVENT_URL, '/en/series/euro-jigsaw-jam-series', $edition, $edition . '/results/main-round'];

        foreach (['false' => 0, 'true' => 1] as $online => $expected) {
            $this->database()->executeStatement("UPDATE competition SET is_online = {$online}, location = 'Prague'");
            $this->database()->executeStatement("UPDATE competition_series SET is_online = {$online}");

            foreach ($pages as $page) {
                $crawler = $browser->request('GET', $page);
                $this->assertResponseIsSuccessful();
                self::assertCount($expected, $crawler->filter('body.online-event-rounds'), $page);
            }
        }
    }

    public function testThePublishedResultsLeadThePageWithTheOfficialPlaces(): void
    {
        $browser = self::createClient();
        $this->database()->executeStatement(
            'UPDATE competition_participant_round SET result_missing_pieces = 3 WHERE round_id = :round AND participant_id IN (SELECT id FROM competition_participant WHERE name = :name)',
            ['round' => OfficialResultsFixture::ROUND_GROUP_A, 'name' => 'Cara Tied'],
        );

        $crawler = $browser->request('GET', self::GROUP_A_URL);

        $this->assertResponseIsSuccessful();
        $rows = $crawler->filter('[data-official-results] tbody tr');
        self::assertSame(['1', '2', '2', '4'], $rows->each(static fn (Crawler $row): string => (string) $row->attr('data-official-rank')));
        self::assertSame(
            ['Anna Fast', 'Ben Steady', 'Cara Tied', 'Dan Unfinished'],
            $rows->each(static fn (Crawler $row): string => $row->filter('.lb-name')->text()),
        );
        self::assertSame(
            ['01:00:00', '01:10:00', '01:10:00', '850 of 1000 pieces'],
            $rows->each(static fn (Crawler $row): string => $row->filter('.lb-time-value, .times-pieces-words')->last()->text()),
        );
        self::assertStringContainsString('150 missing', $rows->eq(3)->filter('.times-facts')->text());
        // Finished with pieces missing: short for the eye, with its noun for a screen reader
        self::assertSame(['3 missing', '3 pieces missing'], $rows->eq(2)->filter('[data-official-missing] > span')->each(static fn (Crawler $words): string => $words->text()));

        // The podium, the two qualified with the legend
        self::assertCount(3, $crawler->filter('[data-official-results] .lb-rank-podium'));
        self::assertCount(2, $crawler->filter('[data-official-results] tbody [data-official-qualified]'));
        $this->assertSelectorExists('[data-official-legend]');

        // Did not start and no result yet are the organiser's - and the table numbers are never public
        $this->assertSelectorTextNotContains('main', 'Eva Noshow');
        $this->assertSelectorTextNotContains('main', 'Filip Pending');
        $this->assertSelectorTextNotContains('[data-official-results]', 'Table');

        // Linked player links the profile, the others keep the organiser's name
        self::assertSame('/en/player-profile/' . PlayerFixture::PLAYER_ADMIN, $rows->eq(0)->filter('a.lb-name')->attr('href'));
        self::assertCount(0, $rows->eq(1)->filter('a.lb-name'));

        // Accessible table, and the page says what it is
        $this->assertSelectorTextContains('[data-official-results] caption', 'Official results of Group A');
        $this->assertSelectorExists('[data-official-results] th[scope="col"]');
        self::assertStringContainsString('Official results of Group A', (string) $crawler->filter('meta[name="description"]')->attr('content'));
        self::assertStringContainsString('4 entrants', (string) $crawler->filter('meta[name="description"]')->attr('content'));

        // Nobody added a time: no folded list, no "not the official placings" note
        $this->assertSelectorNotExists('[data-round-player-times]');
        $this->assertSelectorTextNotContains('main', 'not the official placings');
    }

    public function testTimesPuzzlersAddedFoldBelowTheOfficialResultsWithTheirNote(): void
    {
        $browser = self::createClient();
        $this->addTime(PlayerFixture::PLAYER_WITH_FAVORITES_USER_ID, '01:20:00');

        $crawler = $browser->request('GET', self::GROUP_A_URL);

        $this->assertResponseIsSuccessful();
        $details = $crawler->filter('details[data-round-player-times]');
        self::assertCount(1, $details);
        self::assertFolds([''], $details);
        self::assertNull($details->attr('open'), 'The times puzzlers added are folded');
        self::assertSame('Times added by puzzlers (1)', $details->filter('summary')->text());
        self::assertCount(1, $details->filter('[data-round-result-status="finished"]'));
        self::assertStringContainsString('not the official placings', $details->text());
        // The note is only inside - the official results above are the official placings
        self::assertCount(1, $crawler->filter('main')->reduce(static fn (Crawler $main): bool => substr_count($main->text(), 'not the official placings') === 1));
        // The official results come first
        $html = (string) $browser->getResponse()->getContent();
        self::assertLessThan(strpos($html, 'data-round-player-times'), strpos($html, 'data-official-results'));
    }

    public function testTheOrganisersOwnLinkIsTheirsNotTheOfficialResults(): void
    {
        $browser = self::createClient();
        $this->database()->executeStatement(
            "UPDATE competition_round SET results_link = 'https://example.com/cup/group-a' WHERE id IN (:groupA, :groupB)",
            ['groupA' => OfficialResultsFixture::ROUND_GROUP_A, 'groupB' => OfficialResultsFixture::ROUND_GROUP_B],
        );

        $crawler = $browser->request('GET', self::GROUP_A_URL);
        $link = $crawler->filter('a[href="https://example.com/cup/group-a?utm_source=myspeedpuzzling"]');
        self::assertCount(1, $link);
        self::assertSame("Organiser's results", trim($link->text()));

        // Without official results the same link is still "the official results" - once, next to the label saying the
        // times listed are not
        $crawler = $browser->request('GET', self::GROUP_B_URL);
        $link = $crawler->filter('a[href="https://example.com/cup/group-a?utm_source=myspeedpuzzling"]');
        self::assertCount(1, $link);
        self::assertSame('Official results ↗', trim($link->text()));
        self::assertCount(1, $crawler->filter('[data-round-unofficial] [data-round-official-link]'));
    }

    public function testPairsShowTheirNameAndMembers(): void
    {
        $browser = self::createClient();
        $this->publish(OfficialResultsFixture::ROUND_PAIRS);

        $crawler = $browser->request('GET', self::PAIRS_URL);

        $this->assertResponseIsSuccessful();
        $rows = $crawler->filter('[data-official-results] tbody tr');
        self::assertSame(
            ['Puzzle Sharks', 'Edge Hunters', 'Corner Pieces'],
            $rows->each(static fn (Crawler $row): string => trim($row->filter('[data-official-team-name]')->text())),
        );
        self::assertSame(['Anna Fast', 'Ben Steady'], $rows->eq(0)->filter('.lb-name')->each(static fn (Crawler $name): string => $name->text()));
        self::assertSame('1700 of 2000 pieces', $rows->eq(2)->filter('.times-pieces-words')->text());
        self::assertStringContainsString('300 missing', $rows->eq(2)->filter('.times-facts')->text());
        $this->assertSelectorTextContains('[data-official-results] thead', 'Pair');
    }

    public function testAddToMyProfileIsOfferedOnTheViewersOwnFinishedEntryOnly(): void
    {
        $browser = self::createClient();
        $offers = '[data-official-add-to-profile]';

        $browser->request('GET', self::GROUP_A_URL);
        $this->assertSelectorNotExists($offers);

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $crawler = $browser->request('GET', self::GROUP_A_URL);

        $links = $crawler->filter($offers);
        self::assertCount(1, $links);
        self::assertSame(
            sprintf(
                '/en/puzzle-add/%s?competition=%s&official_entry=participant_round:%s',
                PuzzleFixture::PUZZLE_1000_05,
                OfficialResultsFixture::COMPETITION_RESULTS_CUP,
                OfficialResultsFixture::ENTRY_A_ANNA,
            ),
            $links->attr('href'),
        );
        self::assertSame(OfficialResultsFixture::ENTRY_A_ANNA, explode(':', (string) $links->closest('tr')?->attr('data-official-entry'))[1]);
        self::assertStringContainsString('is-own', (string) $links->closest('tr')?->attr('class'));

        // The form it opens is this puzzle's entry: no cross to choose another one (add-form-change-puzzle.md)
        $form = $browser->request('GET', (string) $links->attr('href'));
        self::assertCount(1, $form->filter('[data-official-entry-notice]'));
        self::assertCount(0, $form->filter('[data-time-form-autocomplete-target="chosenCard"]'));

        // Once the time is on the profile
        $this->addTime(self::ADMIN_USER_ID, '01:00:00');
        $crawler = $browser->request('GET', self::GROUP_A_URL);
        $this->assertSelectorNotExists($offers);
        self::assertSame('On your profile', trim($crawler->filter('[data-official-on-profile]')->text()));
    }

    public function testAPlayerTheOrganiserLinkedToNothingIsOfferedOnlyTheRowWithTheirNameAndAWayToConnect(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_FAVORITES);

        // Nobody is called Michael Johnson: no row offers anything - one line leads to the event's join flow
        $crawler = $browser->request('GET', self::GROUP_A_URL);
        $this->assertSelectorNotExists('[data-official-add-to-profile]');
        self::assertSame('/en/join-event/' . OfficialResultsFixture::COMPETITION_RESULTS_CUP, $crawler->filter('[data-official-connect] a')->attr('href'));

        // Ben's row carries his name: only that one
        $this->database()->executeStatement('UPDATE competition_participant SET name = :name WHERE id = :id', [
            'name' => 'Michael Johnson',
            'id' => OfficialResultsFixture::PARTICIPANT_BEN,
        ]);
        $crawler = $browser->request('GET', self::GROUP_A_URL);
        self::assertSame(
            ['participant_round:' . OfficialResultsFixture::ENTRY_A_BEN],
            $crawler->filter('[data-official-add-to-profile]')->each(static fn (Crawler $link): string => (string) $link->closest('tr')?->attr('data-official-entry')),
        );
    }

    public function testAPairWithNobodyLeftInItAndNoNameIsOfferedToNobody(): void
    {
        $browser = self::createClient();
        $database = $this->database();
        $database->executeStatement('UPDATE competition_round SET results_published_at = ' . TestClock::SQL_NOW . ' WHERE id = :id', ['id' => OfficialResultsFixture::ROUND_PAIRS]);
        $database->executeStatement('UPDATE competition_participant SET deleted_at = ' . TestClock::SQL_NOW . ', player_id = NULL WHERE id IN (:gina, :hugo)', ['gina' => OfficialResultsFixture::PARTICIPANT_GINA, 'hugo' => OfficialResultsFixture::PARTICIPANT_HUGO]);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_FAVORITES);
        $url = '/en/events/results-cup/results/pairs';
        $offered = static fn (Crawler $page): bool => str_contains(implode(' ', $page->filter('[data-official-add-to-profile]')->each(static fn (Crawler $link): string => (string) $link->attr('href'))), OfficialResultsFixture::TEAM_EDGES);

        // The organiser typed only the pair's name: it may be the viewer's
        $page = $browser->request('GET', $url);
        self::assertTrue($offered($page));
        self::assertCount(0, $page->filter('[data-nobody]'));

        $database->executeStatement('UPDATE competition_team SET name = NULL WHERE id = :id', ['id' => OfficialResultsFixture::TEAM_EDGES]);
        $page = $browser->request('GET', $url);
        self::assertFalse($offered($page));
        self::assertSame('(no name)', $page->filter('[data-nobody]')->text());
    }

    public function testNobodyLinkedToTheRoundIsAskedToConnect(): void
    {
        $browser = self::createClient();

        $browser->request('GET', self::GROUP_A_URL);
        $this->assertSelectorNotExists('[data-official-connect]');

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $browser->request('GET', self::GROUP_A_URL);
        $this->assertSelectorNotExists('[data-official-connect]');
    }

    /**
     * Query budget: an unpublished round page runs exactly what it ran before, a published one a bounded constant number
     * more - one statement for the entries, one for the viewer's own times when a row could offer "Add to my profile", one
     * more when it does (a time of theirs that may be the same solve: "Link it" first), and for a signed-in viewer one for their permissions (the organiser's tool links come with published results).
     */
    public function testPublishedResultsCostABoundedNumberOfStatements(): void
    {
        // A guest: the entries. Anna's player (an admin - edits every event without a statement): her offer needs her
        // times in the round and those that may be the same solve. Hugo's (in no entry of Group A, no row with his name): the entries + his permissions
        foreach ([[null, 1], [PlayerFixture::PLAYER_ADMIN, 3], [PlayerFixture::PLAYER_REGULAR, 2]] as [$viewer, $extra]) {
            $browser = self::createClient();
            $this->publish(OfficialResultsFixture::ROUND_GROUP_A);

            if ($viewer !== null) {
                TestingLogin::asPlayer($browser, $viewer);
            }

            // Warm-up: whatever the page caches, both counted requests find it cached
            $browser->request('GET', self::GROUP_A_URL);

            $this->startCountingQueries($browser);
            $browser->request('GET', self::GROUP_A_URL);
            $this->assertSelectorExists('[data-official-results]');
            $published = $this->queryCount($browser);

            $this->database()->executeStatement('UPDATE competition_round SET results_published_at = NULL WHERE id = :id', ['id' => OfficialResultsFixture::ROUND_GROUP_A]);

            $this->startCountingQueries($browser);
            $browser->request('GET', self::GROUP_A_URL);
            $this->assertSelectorNotExists('[data-official-results]');
            $unpublished = $this->queryCount($browser);

            self::assertSame($unpublished + $extra, $published, sprintf('Viewer %s: the official results cost %d statements.', $viewer ?? 'guest', $published - $unpublished));
            // The event's own row asks whether any round shows official results (GetCompetitionEvents::byId()) - nothing else
            self::assertSame([], array_values(array_filter(
                $this->executedSql($browser),
                static fn (string $sql): bool => (str_contains($sql, 'competition_participant_round') || str_contains($sql, 'competition_team'))
                    && str_contains($sql, 'has_published_official_results') === false,
            )), 'An unpublished round page never reads the official results.');

            self::ensureKernelShutdown();
        }
    }

    /**
     * Absolute budget (review round 3, MINOR 1): a round page nobody published official results on runs exactly the
     * statements main runs - measured on origin/main 99684f88 for WJPC 2024's qualification round: 7 for a guest, 11
     * for a signed-in player, 11 for the event's organiser (12 each since 2026-12-11: the Puzzled 2026 menu row, and
     * since 2026-12-30 their own times on the round's puzzles, for the puzzle's card). The organiser's tool links come only with published
     * results, so nobody's permissions are asked on an untouched page.
     */
    public function testAnUntouchedRoundPageRunsExactlyMainsStatementsForEveryViewer(): void
    {
        $url = '/en/events/wjpc-2024/results/qualification-round';

        foreach (['guest' => [null, false, 7], 'player' => [PlayerFixture::PLAYER_REGULAR, false, 12], 'organiser' => [PlayerFixture::PLAYER_REGULAR, true, 12]] as $viewer => [$playerId, $organiser, $mainsStatements]) {
            $browser = self::createClient();

            if ($organiser) {
                $this->database()->executeStatement(
                    'INSERT INTO competition_maintainer (competition_id, player_id) VALUES (:competitionId, :playerId)',
                    ['competitionId' => CompetitionFixture::COMPETITION_WJPC_2024, 'playerId' => $playerId],
                );
            }

            if ($playerId !== null) {
                TestingLogin::asPlayer($browser, $playerId);
            }

            $browser->request('GET', $url);

            $this->startCountingQueries($browser);
            $browser->request('GET', $url);

            $this->assertResponseIsSuccessful();
            $this->assertSelectorNotExists('[data-organiser-round-links]');
            self::assertSame($mainsStatements, $this->queryCount($browser), sprintf('The untouched round page as %s: %s', $viewer, implode("\n", $this->executedSql($browser))));
            self::assertSame([], array_values(array_filter(
                $this->executedSql($browser),
                static fn (string $sql): bool => str_contains($sql, 'competition_maintainer') || str_contains($sql, 'competition_referee'),
            )), 'Nobody\'s permissions are asked on an untouched round page.');

            self::ensureKernelShutdown();
        }
    }

    public function testTheOrganisersToolLinksComeWithThePublishedResults(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        $crawler = $browser->request('GET', self::GROUP_A_URL);
        self::assertSame('/en/manage-round-results/' . OfficialResultsFixture::ROUND_GROUP_A, $crawler->filter('[data-organiser-round-links] [data-round-tool="desk"]')->attr('href'));

        // Not published yet: the page is main's, the organiser reaches the tools from the round list
        $browser->request('GET', self::GROUP_B_URL);
        $this->assertSelectorNotExists('[data-organiser-round-links]');

        // Anybody else never sees them
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $browser->request('GET', self::GROUP_A_URL);
        $this->assertSelectorNotExists('[data-organiser-round-links]');
    }

    public function testTheEventPageListsTheRoundAndSaysResults(): void
    {
        $browser = self::createClient();

        $crawler = $browser->request('GET', self::EVENT_URL);

        $this->assertResponseIsSuccessful();
        // A past event with official results: "Results" in the title, the official description, the round's button
        self::assertSame('Results Cup 2026 Results – MySpeedPuzzling', $crawler->filter('title')->text());
        self::assertStringContainsString('the official results round by round', (string) $crawler->filter('meta[name="description"]')->attr('content'));
        // The round's own link on the rounds timeline (detail-pages.md) - "Official results", in Group A's row
        $links = $crawler->filter('[data-round-results-link]');
        self::assertSame(['Official results'], $links->each(static fn (Crawler $link): string => trim($link->text())));
        self::assertStringContainsString('Group A', $links->ancestors()->filter('.ev-round')->first()->text());
    }

    public function testOfficialResultsCostTheEventPageNoStatement(): void
    {
        $browser = self::createClient();
        $browser->request('GET', self::EVENT_URL);

        $this->startCountingQueries($browser);
        $browser->request('GET', self::EVENT_URL);
        $this->assertSelectorExists('[data-round-results-link]');
        // The Results block's top 3 of the latest finished round (detail-pages.md "Results on the event page") reads its
        // published results - the one statement of the preview; the timeline itself pays none
        $this->assertSelectorExists('[data-results-preview] [data-official-rank="1"]');
        $withOfficialResults = $this->queryCount($browser);

        $this->database()->executeStatement('UPDATE competition_round SET results_published_at = NULL WHERE competition_id = :id', ['id' => OfficialResultsFixture::COMPETITION_RESULTS_CUP]);

        $this->startCountingQueries($browser);
        $browser->request('GET', self::EVENT_URL);
        $this->assertSelectorNotExists('[data-round-results-link]');
        $this->assertSelectorNotExists('[data-results-preview]');
        self::assertSame($withOfficialResults - 1, $this->queryCount($browser));
        // Not a word about official results in any statement but the event's own row
        self::assertCount(1, array_filter(
            $this->executedSql($browser),
            static fn (string $sql): bool => str_contains($sql, 'official_round'),
        ));
        self::assertSame('Results Cup 2026 – MySpeedPuzzling', $browser->getCrawler()->filter('title')->text());
    }

    public function testAnEditionWithPublishedResultsSaysSo(): void
    {
        $browser = self::createClient();
        $database = $this->database();
        // EJJ #68's only round, an official result in it, published
        $participantId = Uuid::uuid7()->toString();
        $database->executeStatement(
            "INSERT INTO competition_participant (id, name, country, competition_id, source) VALUES (:id, 'Olga Official', 'cz', :competitionId, 'imported')",
            ['id' => $participantId, 'competitionId' => CompetitionSeriesFixture::EDITION_EJJ_68],
        );
        $database->executeStatement(
            'INSERT INTO competition_participant_round (id, participant_id, round_id, result_seconds, result_did_not_start) VALUES (:id, :participantId, :roundId, 3000, false)',
            ['id' => Uuid::uuid7()->toString(), 'participantId' => $participantId, 'roundId' => CompetitionSeriesFixture::ROUND_EJJ_68],
        );
        $database->executeStatement('UPDATE competition_round SET results_published_at = ' . TestClock::SQL_NOW . ' WHERE id = :id', ['id' => CompetitionSeriesFixture::ROUND_EJJ_68]);

        $crawler = $browser->request('GET', '/en/series/euro-jigsaw-jam-series/ejj-68-february-2026');

        $this->assertResponseIsSuccessful();
        self::assertStringContainsString('the official results round by round', (string) $crawler->filter('meta[name="description"]')->attr('content'));

        $crawler = $browser->request('GET', '/en/series/euro-jigsaw-jam-series/ejj-68-february-2026/results/main-round');
        self::assertSame('Olga Official', $crawler->filter('[data-official-results] tbody .lb-name')->text());
    }

    public function testTheNotificationOfTheFirstPublishLeadsToTheRoundPage(): void
    {
        $browser = self::createClient();
        $this->database()->executeStatement(
            "INSERT INTO notification (id, player_id, type, notified_at, target_competition_round_id) VALUES (:id, :playerId, 'OfficialResultPublished', " . TestClock::SQL_NOW . ", :roundId)",
            ['id' => Uuid::uuid7()->toString(), 'playerId' => PlayerFixture::PLAYER_ADMIN, 'roundId' => OfficialResultsFixture::ROUND_GROUP_A],
        );
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        $crawler = $browser->request('GET', '/en/notifications');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('main', 'The official results of Group A at Results Cup are out - see your result.');
        self::assertCount(1, $crawler->filter('a[href="' . self::GROUP_A_URL . '"]'));
    }

    private function publish(string $roundId): void
    {
        $this->database()->executeStatement(
            'UPDATE competition_round SET results_published_at = ' . TestClock::SQL_NOW . ', results_first_published_at = ' . TestClock::SQL_NOW . ' WHERE id = :id',
            ['id' => $roundId],
        );
    }

    private function addTime(string $userId, string $time): void
    {
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new AddPuzzleSolvingTime(
            timeId: Uuid::uuid7(),
            userId: $userId,
            puzzleId: PuzzleFixture::PUZZLE_1000_05,
            competitionId: OfficialResultsFixture::COMPETITION_RESULTS_CUP,
            time: $time,
            comment: null,
            finishedPuzzlesPhoto: null,
            groupPlayers: [],
            finishedAt: null,
            firstAttempt: false,
            unboxed: false,
        ));
    }

    private function database(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
