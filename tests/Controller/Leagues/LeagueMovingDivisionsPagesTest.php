<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Leagues;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Controller\Leagues\ManageLeagueAddNightsController;
use SpeedPuzzling\Web\Controller\Leagues\ManageLeagueWeeksController;
use SpeedPuzzling\Web\Message\AddCompetitionRound;
use SpeedPuzzling\Web\Tests\DataFixtures\LeagueFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OAuth2ClientFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\OAuth2TestHelper;
use SpeedPuzzling\Web\Tests\Services\Leagues\LeagueReaderEventDivisionsTest;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\RoundCategory;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The organiser pages of players moving between divisions (docs/features/leagues/moving-divisions.md Parts 1 and 5):
 * the divisions page's "Moving between divisions" (refused naming who plays for teams of two divisions, then saved) and
 * the event divisions' mapping; the add nights page's "All divisions" for a night of mapped event divisions, the
 * placement said before saving and "A new week of its own".
 */
final class LeagueMovingDivisionsPagesTest extends WebTestCase
{
    private const string PAIRS = '/en/manage-league/' . LeagueFixture::LEAGUE_PAIRS;

    private KernelBrowser $browser;
    private Connection $database;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        $this->database = self::getContainer()->get(Connection::class);
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);
    }

    public function testSwitchingOnIsRefusedNamingThePersonThenSavedAndTheEventsDivisionsMapped(): void
    {
        $roundId = $this->newNight();
        [$comp, $easy] = $this->eventDivisions($roundId, ['Competitive', 'Easy']);

        $page = $this->browser->request('GET', self::PAIRS . '/divisions');
        self::assertResponseIsSuccessful();
        $form = $page->filter('[data-league-moving-save]')->form();
        $form['divisionsFrom'] = 'event';
        $page = $this->browser->submit($form);

        // Sam plays for Sky Pieces and Tea & Tiles: nothing switched, the person named, the way to merge offered
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('Sam Stand-in', $page->filter('[data-league-moving-error]')->text());
        self::assertCount(1, $page->filter('[data-league-moving-merge]'));
        self::assertSame('{}', $this->settings());

        $this->database->executeStatement('DELETE FROM league_entrant_link WHERE id = :id', ['id' => LeagueFixture::LINK_SAM_TEA]);
        $form = $this->browser->request('GET', self::PAIRS . '/divisions')->filter('[data-league-moving-save]')->form();
        $form['divisionsFrom'] = 'event';
        $form['divisionTables'] = 'now_all';
        $this->browser->submit($form);

        self::assertResponseRedirects(self::PAIRS . '/divisions#list-moving', 303);
        self::assertSame('{"divisionsFrom": "event", "divisionTables": "now_all"}', $this->settings());

        // "Competitive" matched by its name; "Easy" waits for the organiser
        $page = $this->browser->request('GET', self::PAIRS . '/divisions');
        $form = $page->filter('[data-league-event-divisions-save]')->form();
        self::assertSame(LeagueFixture::LEAGUE_DIVISION_COMPETITIVE, $form->getValues()['eventDivisions[' . $comp . ']']);
        self::assertSame('', $form->getValues()['eventDivisions[' . $easy . ']']);

        $form['eventDivisions[' . $easy . ']'] = LeagueFixture::LEAGUE_DIVISION_RELAXED;
        $this->browser->submit($form);
        self::assertResponseRedirects(self::PAIRS . '/divisions#list-moving', 303);
        self::assertSame(LeagueFixture::LEAGUE_DIVISION_RELAXED, $this->database->fetchOne(
            'SELECT league_division_id::text FROM league_division_event_division WHERE competition_division_id = :division',
            ['division' => $easy],
        ));
    }

    /**
     * The organiser pages count who plays as the public page does (pair / team / player by the league's category), and
     * the texts of moving between divisions name nobody as a team; "Plays in now" says what the division tables do.
     */
    public function testTheOrganiserPagesCountByTheLeaguesCategoryAndThePlaysInNowHelpFollowsTheTables(): void
    {
        // A pairs league: pairs, in the head and per division
        $page = $this->browser->request('GET', self::PAIRS . '/divisions');
        self::assertResponseIsSuccessful();
        $head = $page->filter('main')->text();
        self::assertMatchesRegularExpression('/\b\d+ pairs\b/', $head);
        self::assertDoesNotMatchRegularExpression('/\b\d+ teams?\b/', $head);
        self::assertStringContainsString('Everyone keeps one division all season', $head);

        // The same league as a solo one: players
        $this->database->executeStatement("UPDATE league SET category = 'solo' WHERE id = :id", ['id' => LeagueFixture::LEAGUE_PAIRS]);
        $text = $this->browser->request('GET', self::PAIRS . '/divisions')->filter('main')->text();
        self::assertMatchesRegularExpression('/\b\d+ players\b/', $text);
        self::assertDoesNotMatchRegularExpression('/\b\d+ (teams?|pairs?)\b/', $text);
        self::assertMatchesRegularExpression('/\b\d+ players\b/', $this->browser->request('GET', '/en/my-leagues')->filter('main')->text());

        // "Plays in now" (divisions from the event): who shows in which table, by the division tables setting
        $this->database->executeStatement('DELETE FROM league_entrant_link WHERE id = :id', ['id' => LeagueFixture::LINK_SAM_TEA]);
        foreach (['played_here' => 'they show in the table of every division they played in', 'now_all' => "they show in this division's table only"] as $tables => $words) {
            $form = $this->browser->request('GET', self::PAIRS . '/divisions')->filter('[data-league-moving-save]')->form();
            $form['divisionsFrom'] = 'event';
            $form['divisionTables'] = $tables;
            $this->browser->submit($form);
            self::assertResponseRedirects(self::PAIRS . '/divisions#list-moving', 303);
            $help = $this->browser->request('GET', self::PAIRS . '/teams')->filter('[data-league-team-add] [data-league-plays-in-now]');
            self::assertCount(1, $help);
            self::assertStringContainsString($words, $help->text());
        }
    }

    public function testANightOfMappedEventDivisionsIsForAllDivisionsAndCanStartAWeekOfItsOwn(): void
    {
        $roundId = $this->newNight();
        $this->eventDivisions($roundId, ['Competitive', 'Relaxed']);
        $weeksBefore = $this->weeks();

        $page = $this->browser->request('GET', self::PAIRS . '/add-nights?competition=' . LeagueFixture::VENUE_A);
        self::assertResponseIsSuccessful();
        $name = 'nights[' . $roundId . ']';
        $form = $page->filter('[data-league-add-nights-save]')->form();
        // Both event divisions are the league's: the night is for all of them
        self::assertSame(ManageLeagueWeeksController::ALL_DIVISIONS, $form->getValues()[$name . '[divisionId]']);
        // Its words are read whole: the choices fit their longest option ("All divisions (shared night)" was cut at 13rem)
        self::assertCount(1, $page->filter(sprintf('[data-league-add-night="%s"] .mng-row-choices.mng-row-choices--fit', $roundId)));
        self::assertSame('All divisions (shared night)', $page->filter(sprintf('[data-league-add-night="%s"] option[value="%s"]', $roundId, ManageLeagueWeeksController::ALL_DIVISIONS))->text());
        // "Choose for me" says where it goes before saving
        self::assertCount(1, $page->filter(sprintf('[data-league-add-night="%s"] [data-league-add-night-placement]', $roundId)));
        self::assertCount(1, $page->filter(sprintf('[data-league-add-night="%s"] option[value="%s"]', $roundId, ManageLeagueAddNightsController::NEW_WEEK)));

        $form[$name . '[weekId]'] = ManageLeagueAddNightsController::NEW_WEEK;
        $this->browser->submit($form);

        self::assertResponseRedirects(self::PAIRS . '/weeks', 303);
        self::assertSame($weeksBefore + 1, $this->weeks());
        // One new week, the night in it for both divisions
        self::assertEquals([1, 2], $this->database->fetchFirstColumn(
            'SELECT COUNT(DISTINCT week_id) FROM league_week_round WHERE round_id = :round UNION ALL SELECT COUNT(*) FROM league_week_round WHERE round_id = :round',
            ['round' => $roundId],
        ));
    }

    private function weeks(): int
    {
        $count = $this->database->fetchOne('SELECT COUNT(*) FROM league_week WHERE league_id = :league', ['league' => LeagueFixture::LEAGUE_PAIRS]);

        return is_numeric($count) ? (int) $count : 0;
    }

    public function testAWeekPlayedInAnotherDivisionShowsItsMarkOnThePublicPageAndTheOverview(): void
    {
        LeagueReaderEventDivisionsTest::divisionsFromTheEventScene($this->database);
        $this->database->executeStatement("UPDATE league_division SET short_name = 'R' WHERE id = :id", ['id' => LeagueFixture::LEAGUE_DIVISION_RELAXED]);

        // Week 2 is public: Corner Crew's Competitive row shows Relaxed's mark instead of a value, and the key says so
        foreach (['/en/leagues/' . LeagueFixture::LEAGUE_PAIRS_SLUG, self::PAIRS] as $url) {
            $page = $this->browser->request('GET', $url);
            self::assertResponseIsSuccessful();
            $marks = $page->filter(sprintf('[data-league-division-mark="%s"]', LeagueFixture::LEAGUE_DIVISION_RELAXED));
            self::assertGreaterThan(0, $marks->count(), $url);
            self::assertSame('in R', trim($marks->first()->filter('[aria-hidden]')->text()), $url);
            self::assertStringContainsString('= played in that division that week', $page->filter('main')->text(), $url);
        }

        $embed = $this->browser->request('GET', '/embed/league/' . LeagueFixture::LEAGUE_PAIRS . '/en');
        self::assertResponseIsSuccessful();
        self::assertGreaterThan(0, $embed->filter(sprintf('[data-league-division-mark="%s"]', LeagueFixture::LEAGUE_DIVISION_RELAXED))->count());

        // The public JSON and API v1: the status and the division's name, only on such a cell
        $this->browser->request('GET', '/api/leagues/' . LeagueFixture::LEAGUE_PAIRS);
        self::assertResponseIsSuccessful();
        self::assertSame(['status' => 'played_elsewhere', 'division' => 'Relaxed'], self::cornerCrewWeek2((string) $this->browser->getResponse()->getContent(), 'tables', 'cells', 'week', 'name'));

        $this->browser->getCookieJar()->clear();
        OAuth2TestHelper::addBearerToken($this->browser, OAuth2TestHelper::createAccessToken($this->browser, OAuth2ClientFixture::CONFIDENTIAL_CLIENT_ID, OAuth2ClientFixture::CONFIDENTIAL_CLIENT_ID));
        $this->browser->request('GET', '/api/v1/leagues/' . LeagueFixture::LEAGUE_PAIRS);
        self::assertResponseIsSuccessful();
        self::assertSame(['status' => 'played_elsewhere', 'division' => 'Relaxed'], self::cornerCrewWeek2((string) $this->browser->getResponse()->getContent(), 'tables', 'cells', 'week', 'name'));
    }

    /**
     * @return array{status: mixed, division: mixed}
     */
    private static function cornerCrewWeek2(string $json, string $tablesKey, string $cellsKey, string $weekKey, string $nameKey): array
    {
        $data = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($data);
        self::assertIsArray($data[$tablesKey] ?? null, $json);

        foreach ($data[$tablesKey] as $table) {
            self::assertIsArray($table);

            if (($table['division'] ?? null) !== 'Competitive') {
                continue;
            }

            self::assertIsArray($table['rows']);

            foreach ($table['rows'] as $row) {
                self::assertIsArray($row);

                if (($row[$nameKey] ?? null) !== 'Corner Crew') {
                    continue;
                }

                self::assertIsArray($row[$cellsKey]);

                foreach ($row[$cellsKey] as $cell) {
                    self::assertIsArray($cell);

                    if (($cell[$weekKey] ?? null) === 2) {
                        return ['status' => $cell['status'] ?? null, 'division' => $cell['division'] ?? null];
                    }
                }
            }
        }

        self::fail('No week 2 cell of Corner Crew in Competitive: ' . $json);
    }

    public function testAddAllMakesOneTeamOfAPersonsEntriesInTheDivisionOfTheLatest(): void
    {
        LeagueReaderEventDivisionsTest::divisionsFromTheEventScene($this->database);
        // The walk-in pair (week 1, Relaxed) plays week 2's shared night in "Comp" - Competitive
        $comp = $this->database->fetchOne("SELECT id::text FROM competition_division WHERE competition_id = :venue AND name = 'Comp'", ['venue' => LeagueFixture::VENUE_A]);
        $round = LeagueFixture::round('a', 'competitive', 2);
        $team = Uuid::uuid7()->toString();
        $this->database->executeStatement('INSERT INTO competition_team (id, round_id, result_seconds, result_entered_at, division_id) VALUES (:id, :round, 3800, ' . TestClock::SQL_NOW . ', :division)', ['id' => $team, 'round' => $round, 'division' => $comp]);

        foreach ([LeagueFixture::PARTICIPANT_A_WALK_IN_1, LeagueFixture::PARTICIPANT_A_WALK_IN_2] as $participant) {
            $this->database->executeStatement('INSERT INTO competition_participant_round (id, participant_id, round_id, team_id) VALUES (gen_uuid_v7(), :participant, :round, :team)', ['participant' => $participant, 'round' => $round, 'team' => $team]);
        }

        $teams = self::PAIRS . '/teams';
        $page = $this->browser->request('GET', $teams);
        self::assertResponseIsSuccessful();
        self::assertCount(2, $page->filter('[data-league-unlinked-entry]'));
        // One "Add all" for the whole league, not one per division
        self::assertCount(1, $page->filter('[data-league-add-all]'));
        self::assertCount(1, $page->filter('[data-league-add-all="all"]'));
        $this->browser->submit($page->filter('[data-league-add-all="all"] button')->form());
        self::assertResponseRedirects($teams, 303);

        $added = $this->database->fetchAllAssociative(
            "SELECT e.id::text AS id, e.division_id::text AS division FROM league_entrant e WHERE e.league_id = :league AND e.id IN (SELECT entrant_id FROM league_entrant_link WHERE participant_id = :walker AND kind = 'linked')",
            ['league' => LeagueFixture::LEAGUE_PAIRS, 'walker' => LeagueFixture::PARTICIPANT_A_WALK_IN_1],
        );
        self::assertCount(1, $added, 'one team for both entries');
        self::assertSame(LeagueFixture::LEAGUE_DIVISION_COMPETITIVE, $added[0]['division'], 'the division of the latest entry');

        // The team's page says "Plays in now"
        $this->browser->request('GET', $teams);
        self::assertStringContainsString('Plays in now', (string) $this->browser->getResponse()->getContent());
    }

    private function newNight(): string
    {
        $roundId = Uuid::uuid7();
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new AddCompetitionRound(
            roundId: $roundId,
            competitionId: LeagueFixture::VENUE_A,
            name: 'Season finale',
            minutesLimit: 90,
            startsAt: TestClock::now()->modify('+2 days 19:00'),
            timezone: 'UTC',
            badgeBackgroundColor: null,
            badgeTextColor: null,
            category: RoundCategory::Duo,
        ));

        return $roundId->toString();
    }

    /**
     * @param list<string> $names
     *
     * @return list<string> the event divisions' ids
     */
    private function eventDivisions(string $roundId, array $names): array
    {
        $ids = [];

        foreach ($names as $position => $name) {
            $id = Uuid::uuid7()->toString();
            $this->database->executeStatement(
                'INSERT INTO competition_division (id, name, created_at, short_name, position, competition_id) VALUES (:id, :name, ' . TestClock::SQL_NOW . ', NULL, :position, :competition)',
                ['id' => $id, 'name' => $name, 'position' => $position, 'competition' => LeagueFixture::VENUE_A],
            );
            $this->database->executeStatement(
                'INSERT INTO competition_round_division (id, round_id, division_id) VALUES (:id, :round, :division)',
                ['id' => Uuid::uuid7()->toString(), 'round' => $roundId, 'division' => $id],
            );
            $ids[] = $id;
        }

        return $ids;
    }

    private function settings(): string
    {
        $value = $this->database->fetchOne(
            "SELECT jsonb_strip_nulls(jsonb_build_object('divisionsFrom', rules->'divisionsFrom', 'divisionTables', rules->'divisionTables'))::text FROM league WHERE id = :league",
            ['league' => LeagueFixture::LEAGUE_PAIRS],
        );

        return is_string($value) ? $value : '';
    }
}
