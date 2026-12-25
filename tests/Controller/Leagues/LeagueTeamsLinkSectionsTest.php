<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Leagues;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Results\League\LeagueRow;
use SpeedPuzzling\Web\Results\League\LeagueView;
use SpeedPuzzling\Web\Services\Leagues\LeagueReader;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionParticipantFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\LeagueFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The teams page's LINK sections on the made-up league (LeagueFixture): "Needs a look", "Not in the league yet" with
 * "Add all N as new teams", "Set by hand" with Undo, "Linked automatically", weeks played and the masking of people of
 * events the organiser does not manage. Every action is re-read through LeagueReader::organiserView().
 */
final class LeagueTeamsLinkSectionsTest extends WebTestCase
{
    private const string ORGANISER = PlayerFixture::PLAYER_WITH_STRIPE;
    private const string TEAMS = '/en/manage-league/' . LeagueFixture::LEAGUE_PAIRS . '/teams';

    private const string SECOND_WALK_IN = '018d0060-0000-0000-0000-00000000f001';

    private KernelBrowser $browser;
    private Connection $database;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        $this->database = self::getContainer()->get(Connection::class);
        TestingLogin::asPlayer($this->browser, self::ORGANISER);
    }

    public function testNeedsALookListsTheConflictWithItsEntryAndTheMakeUpToPlace(): void
    {
        $page = $this->browser->request('GET', self::TEAMS);
        self::assertResponseIsSuccessful();
        // As the fixture stands, Corner Crew's make-up fills its missed week 3: placed already, nothing to do
        self::assertCount(0, $page->filter('[data-league-needs-look] [data-league-issue="make_up"]'));

        // Blue Border's first member with Night Owls' second member in week 4: a conflict, with its entry's form
        $conflict = $page->filter('[data-league-needs-look] [data-league-issue="conflict"]');
        self::assertCount(1, $conflict);
        $ref = $conflict->attr('data-league-issue-entry');
        self::assertIsString($ref);
        self::assertStringStartsWith('team:', $ref);
        self::assertCount(1, $conflict->filter(sprintf('[data-league-entry-link="%s"]', $ref)));
        self::assertCount(0, $conflict->filter('[data-league-entry-week]'), 'a regular night has no week to choose');

        // Lazy Edges at both venues in week 5
        self::assertCount(1, $page->filter('[data-league-needs-look] [data-league-issue="played_twice"]'));

        // Mapped in week 4 instead, where Corner Crew played too: it makes up for nothing - to place
        $this->makeUpNightInWeek4();
        $page = $this->browser->request('GET', self::TEAMS);

        // Corner Crew's make-up: its team preselected (never saved without Save), only Competitive teams offered, and
        // only the EARLIER weeks to choose (J15)
        $makeUp = $page->filter('[data-league-needs-look] [data-league-issue="make_up"]');
        self::assertCount(1, $makeUp);
        self::assertSame(LeagueFixture::ENTRANT_CORNER_CREW, $makeUp->filter('select[name="entrantId"] option[selected]')->attr('value'));
        self::assertCount(0, $makeUp->filter(sprintf('select[name="entrantId"] option[value="%s"]', LeagueFixture::ENTRANT_TEA_AND_TILES)), 'a Relaxed team is never offered');
        self::assertSame(
            [LeagueFixture::week(1), LeagueFixture::week(2), LeagueFixture::week(3)],
            array_values(array_filter($makeUp->filter('[data-league-entry-week] option')->each(static fn ($option): string => (string) $option->attr('value')))),
        );
        self::assertSame(1, $this->number('SELECT COUNT(*) FROM league_entry_link'), 'nothing applied by showing the page');
    }

    public function testAMakeUpIsMovedToAnotherWeekThenUndone(): void
    {
        $this->makeUpNightInWeek4();
        $page = $this->browser->request('GET', self::TEAMS);
        $makeUp = $page->filter('[data-league-needs-look] [data-league-issue="make_up"]');
        $ref = (string) $makeUp->attr('data-league-issue-entry');
        $form = $makeUp->filter('form')->form();
        // Week 3, which Corner Crew missed
        $form['weekId'] = LeagueFixture::week(3);
        $this->browser->submit($form);
        self::assertResponseRedirects(self::TEAMS, 303);

        $view = $this->reader()->organiserView(LeagueFixture::LEAGUE_PAIRS, self::ORGANISER);
        self::assertSame(LeagueFixture::ROUND_A_MAKE_UP_3, $this->rowOf($view, LeagueFixture::ENTRANT_CORNER_CREW)->cells[LeagueFixture::week(3)]->roundId, 'the make-up counts for week 3');

        // Listed under "Set by hand", undone there
        $page = $this->browser->request('GET', self::TEAMS);
        $byHand = $page->filter(sprintf('[data-league-by-hand-entry="%s"]', $ref));
        self::assertCount(1, $byHand);
        self::assertCount(0, $page->filter('[data-league-needs-look] [data-league-issue="make_up"]'));
        $this->browser->submit($byHand->filter('[data-league-by-hand-undo]')->form());
        self::assertResponseRedirects(self::TEAMS, 303);
        self::assertSame(0, $this->number('SELECT COUNT(*) FROM league_entry_link WHERE team_id::text = :id', ['id' => substr($ref, 5)]));
    }

    public function testTheOverrideOfTheFixtureIsListedAndUndone(): void
    {
        $ref = 'team:' . LeagueFixture::TEAM_B_OWLS_KIM_4;
        $page = $this->browser->request('GET', self::TEAMS);
        $row = $page->filter(sprintf('[data-league-by-hand] [data-league-by-hand-entry="%s"]', $ref));
        self::assertCount(1, $row);
        self::assertStringContainsString('Kim Spare', $row->text());
        self::assertStringContainsString('Night Owls', $row->text());

        $this->browser->submit($row->filter('[data-league-by-hand-undo]')->form());
        self::assertResponseRedirects(self::TEAMS, 303);
        self::assertSame(0, $this->number('SELECT COUNT(*) FROM league_entry_link WHERE id = :id', ['id' => LeagueFixture::ENTRY_LINK_OWLS_KIM]));

        // Without the override, Kim (linked to nobody) plays with a Night Owls member: the entry counts for the team
        // through its linked member, Kim as a partner not linked yet - no substitute mark
        $view = $this->reader()->organiserView(LeagueFixture::LEAGUE_PAIRS, self::ORGANISER);
        self::assertFalse($this->rowOf($view, LeagueFixture::ENTRANT_NIGHT_OWLS)->cells[LeagueFixture::week(4)]->withSubstitute);
    }

    public function testLinkedAutomaticallyNamesHowAndNotThisTeamVetoesIt(): void
    {
        $page = $this->browser->request('GET', self::TEAMS);
        $team = sprintf('[data-league-team="%s"]', LeagueFixture::ENTRANT_CORNER_CREW);
        self::assertSame('ticket', $page->filter(sprintf('%s [data-league-derived-link="%s"]', $team, LeagueFixture::PARTICIPANT_A_CORNER_1))->attr('data-league-derived-via'));
        $samePlayer = $page->filter(sprintf('%s [data-league-derived-link="%s"]', $team, LeagueFixture::PARTICIPANT_B_CORNER_1));
        self::assertSame('player', $samePlayer->attr('data-league-derived-via'));

        $this->browser->submit($samePlayer->filter('[data-league-not-this-team]')->form());
        self::assertResponseRedirects(self::TEAMS, 303);
        self::assertSame('refused', $this->database->fetchOne('SELECT kind FROM league_entrant_link WHERE participant_id = :p AND entrant_id = :e', ['p' => LeagueFixture::PARTICIPANT_B_CORNER_1, 'e' => LeagueFixture::ENTRANT_CORNER_CREW]));

        $page = $this->browser->request('GET', self::TEAMS);
        self::assertCount(0, $page->filter(sprintf('%s [data-league-derived-link="%s"]', $team, LeagueFixture::PARTICIPANT_B_CORNER_1)));
        self::assertCount(1, $page->filter(sprintf('%s [data-league-link="%s"] [data-league-link-again]', $team, LeagueFixture::PARTICIPANT_B_CORNER_1)));
    }

    public function testWeeksPlayedAreTheTablesOnes(): void
    {
        $page = $this->browser->request('GET', self::TEAMS);
        $view = $this->reader()->organiserView(LeagueFixture::LEAGUE_PAIRS, self::ORGANISER);

        foreach ([LeagueFixture::ENTRANT_PIECE_KEEPERS, LeagueFixture::ENTRANT_CORNER_CREW] as $entrantId) {
            $played = $this->rowOf($view, $entrantId)->played;
            self::assertGreaterThan(0, $played);
            self::assertSame((string) $played, $page->filter(sprintf('[data-league-team="%s"] [data-league-team-weeks]', $entrantId))->attr('data-league-team-weeks'));
        }
    }

    public function testAddAllCreatesOneTeamPerPairInTheNightsDivision(): void
    {
        $page = $this->browser->request('GET', self::TEAMS);
        // The walk-in pair plays a Relaxed night: preselected, and bulk-added in Relaxed
        $entry = sprintf('[data-league-unlinked-entry="team:%s"]', LeagueFixture::TEAM_A_WALK_IN_1);
        self::assertSame(LeagueFixture::LEAGUE_DIVISION_RELAXED, $page->filter($entry . ' option[selected]')->attr('value'));
        self::assertCount(0, $page->filter(sprintf('[data-league-entry-link="team:%s"] [data-league-entry-week]', LeagueFixture::TEAM_A_WALK_IN_1)));
        $bulk = $page->filter(sprintf('[data-league-add-all="%s"]', LeagueFixture::LEAGUE_DIVISION_RELAXED));
        self::assertCount(1, $bulk);
        self::assertCount(0, $page->filter(sprintf('[data-league-add-all="%s"]', LeagueFixture::LEAGUE_DIVISION_COMPETITIVE)));

        $before = array_keys($this->reader()->organiserView(LeagueFixture::LEAGUE_PAIRS, self::ORGANISER)->teams);
        $this->browser->submit($bulk->filter('button')->form());
        self::assertResponseRedirects(self::TEAMS, 303);

        $view = $this->reader()->organiserView(LeagueFixture::LEAGUE_PAIRS, self::ORGANISER);
        self::assertSame([], $view->unlinked);
        $added = array_values(array_diff_key($view->teams, array_flip($before)));
        self::assertCount(1, $added);
        self::assertSame(LeagueFixture::LEAGUE_DIVISION_RELAXED, $added[0]->divisionId);
    }

    public function testAddAllGroupsTheSamePeopleIntoOneTeamAndCanBeSentTwice(): void
    {
        // The walk-in pair plays a second Relaxed night: one team for both entries, nothing left behind
        $this->database->executeStatement('INSERT INTO competition_team (id, round_id, result_seconds, result_entered_at) VALUES (:id, :round, 5000, ' . TestClock::SQL_NOW . ')', ['id' => self::SECOND_WALK_IN, 'round' => LeagueFixture::round('a', 'relaxed', 2)]);

        foreach ([LeagueFixture::PARTICIPANT_A_WALK_IN_1, LeagueFixture::PARTICIPANT_A_WALK_IN_2] as $participant) {
            $this->database->executeStatement('INSERT INTO competition_participant_round (id, participant_id, round_id, team_id) VALUES (gen_uuid_v7(), :participant, :round, :team)', ['participant' => $participant, 'round' => LeagueFixture::round('a', 'relaxed', 2), 'team' => self::SECOND_WALK_IN]);
        }

        $page = $this->browser->request('GET', self::TEAMS);
        self::assertCount(2, $page->filter('[data-league-unlinked-entry]'));
        $bulk = $page->filter(sprintf('[data-league-add-all="%s"]', LeagueFixture::LEAGUE_DIVISION_RELAXED));
        self::assertCount(1, $bulk);
        $form = $bulk->filter('button')->form();
        $before = array_keys($this->reader()->organiserView(LeagueFixture::LEAGUE_PAIRS, self::ORGANISER)->teams);

        $this->browser->submit($form);
        self::assertResponseRedirects(self::TEAMS, 303);
        // Sent again (a reloaded form): no second team
        $this->browser->submit($form);
        self::assertResponseRedirects(self::TEAMS, 303);

        $view = $this->reader()->organiserView(LeagueFixture::LEAGUE_PAIRS, self::ORGANISER);
        self::assertSame([], $view->unlinked);
        $added = array_values(array_diff_key($view->teams, array_flip($before)));
        self::assertCount(1, $added);
        self::assertSame(2, $this->rowOf($view, $added[0]->id)->played, 'both nights count for the one team');
    }

    public function testTheNewSectionsNeverNamePeopleOfAnEventTheOrganiserDoesNotManage(): void
    {
        // Venue B leaves the organiser's series for another organiser's hands (public, results published): its rounds
        // stay in the league, read through the public gate
        $this->database->executeStatement('UPDATE competition SET series_id = NULL, added_by_player_id = :other WHERE id = :venue', ['other' => PlayerFixture::PLAYER_REGULAR, 'venue' => LeagueFixture::VENUE_B]);
        $this->database->executeStatement('UPDATE competition_round SET results_published_at = ' . TestClock::SQL_NOW . ' WHERE results_published_at IS NULL AND competition_id = :venue', ['venue' => LeagueFixture::VENUE_B]);

        $page = $this->browser->request('GET', self::TEAMS);
        self::assertResponseIsSuccessful();

        $sections = implode(' ', [
            ...$page->filter('[data-league-needs-look]')->each(static fn ($node): string => $node->text()),
            ...$page->filter('[data-league-by-hand]')->each(static fn ($node): string => $node->text()),
            ...$page->filter('[data-league-partner-not-linked]')->each(static fn ($node): string => $node->text()),
            ...$page->filter('[data-league-derived-link]')->each(static fn ($node): string => $node->text()),
            ...$page->filter('[data-league-link]')->each(static fn ($node): string => $node->text()),
        ]);
        self::assertNotSame('', trim($sections));

        foreach (['Zoe Marsh', 'Finn Marsh', 'Nora Vale', 'Eli Vale', 'Kim Spare', 'Ada Swift', 'Ben Swift', 'Cora Field', 'Dan Field'] as $name) {
            self::assertStringNotContainsString($name, $sections);
        }

        // Kim's override is listed without a name; venue B's stored links masked; no link derived from venue B's people
        self::assertCount(1, $page->filter(sprintf('[data-league-by-hand-entry="team:%s"]', LeagueFixture::TEAM_B_OWLS_KIM_4)));
        self::assertGreaterThan(0, $page->filter('[data-league-link-masked]')->count());
        self::assertCount(0, $page->filter(sprintf('[data-league-derived-link="%s"]', LeagueFixture::PARTICIPANT_B_CORNER_1)));
        // The team page applies the same rule
        $this->browser->request('GET', self::TEAMS . '/' . LeagueFixture::ENTRANT_NIGHT_OWLS);
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('Nora Vale', (string) $this->browser->getResponse()->getContent());
    }

    public function testAStoredLinkOfAnEventTheOrganiserDoesNotManageIsNeverNamed(): void
    {
        // A link row about a participant of another organiser's event (e.g. stored by an earlier co-organiser)
        $this->database->insert('league_entrant_link', [
            'id' => Uuid::uuid7()->toString(),
            'league_id' => LeagueFixture::LEAGUE_PAIRS,
            'entrant_id' => LeagueFixture::ENTRANT_PIECE_KEEPERS,
            'participant_id' => CompetitionParticipantFixture::PARTICIPANT_CONNECTED,
            'kind' => 'linked',
            'substitute' => 'false',
            'via' => 'organiser',
            'created_at' => '2026-01-01 00:00:00',
        ]);

        foreach ([self::TEAMS, self::TEAMS . '/' . LeagueFixture::ENTRANT_PIECE_KEEPERS] as $url) {
            $page = $this->browser->request('GET', $url);
            self::assertResponseIsSuccessful();
            self::assertStringNotContainsString('John Regular', (string) $this->browser->getResponse()->getContent());
            self::assertCount(1, $page->filter(sprintf('[data-league-link="%s"] [data-league-link-masked]', CompetitionParticipantFixture::PARTICIPANT_CONNECTED)));
        }
    }

    /**
     * "That would put the same person on two teams of one division: …" (TWO_TEAMS_IN_DIVISION) names the people of the
     * organiser's own nights only (leagues H review): Sam plays for Sky Pieces (Competitive) and Tea & Tiles (Relaxed);
     * moving Tea & Tiles to Competitive is refused. Once venue A is another organiser's, Sam is counted, not named.
     */
    public function testTheTwoTeamsRefusalNamesOnlyPeopleOfTheOrganisersOwnNights(): void
    {
        $refusal = function (): string {
            $page = $this->browser->request('GET', self::TEAMS . '/' . LeagueFixture::ENTRANT_TEA_AND_TILES);
            $form = $page->filter('[data-league-team-save]')->form();
            $form['divisionId'] = LeagueFixture::LEAGUE_DIVISION_COMPETITIVE;
            $this->browser->submit($form);
            self::assertResponseStatusCodeSame(422);

            return (string) $this->browser->getResponse()->getContent();
        };

        self::assertStringContainsString('Sam Stand-in', $refusal(), 'No canary: the refusal does not name Sam.');

        $this->database->executeStatement('UPDATE competition SET series_id = NULL, added_by_player_id = :other WHERE id = :venue', ['other' => PlayerFixture::PLAYER_REGULAR, 'venue' => LeagueFixture::VENUE_A]);
        $content = $refusal();
        self::assertStringNotContainsString('Sam Stand-in', $content);
        self::assertStringContainsString('1 person of a night you do not manage', $content);
    }

    public function testARegularNightsEntryCannotCountForAnotherWeek(): void
    {
        $page = $this->browser->request('GET', self::TEAMS);
        $values = $page->filter(sprintf('[data-league-entry-link="team:%s"]', LeagueFixture::TEAM_A_WALK_IN_1))->form()->getPhpValues();
        $values['entrantId'] = LeagueFixture::ENTRANT_TEA_AND_TILES;
        $values['weekId'] = LeagueFixture::week(2);
        $this->browser->request('POST', '/en/manage-league/' . LeagueFixture::LEAGUE_PAIRS . '/teams/entry', $values);

        self::assertResponseStatusCodeSame(422);
        self::assertSame(0, $this->number('SELECT COUNT(*) FROM league_entry_link WHERE team_id = :id', ['id' => LeagueFixture::TEAM_A_WALK_IN_1]));

        // Its form is open again with the team that was chosen and the reason; Cancel goes back to the page, not to the form's address
        $form = sprintf('details[open] [data-league-entry-link="team:%s"][data-organizer-refused]', LeagueFixture::TEAM_A_WALK_IN_1);
        self::assertSelectorCount(1, 'details[open] [data-league-entry-link]');
        self::assertSelectorTextContains($form . ' [data-league-entry-error]', 'make-up');
        self::assertSelectorExists($form . sprintf(' .is-invalid option[value="%s"][selected]', LeagueFixture::ENTRANT_TEA_AND_TILES));
        self::assertSelectorExists($form . sprintf('[data-organizer-edit-form-page-value="%s"]', self::TEAMS));
    }

    public function testTheReasonStandsAtTheTeamOrTheWeekItIsAbout(): void
    {
        $this->makeUpNightInWeek4();
        $submit = function (string $weekId): Crawler {
            $form = $this->browser->request('GET', self::TEAMS)->filter('[data-league-needs-look] [data-league-issue="make_up"] form')->form()->disableValidation();
            $form['weekId'] = $weekId;
            $form['entrantId'] = LeagueFixture::ENTRANT_NIGHT_OWLS;
            $values = $form->getPhpValues();

            if ($weekId === LeagueFixture::week(3)) {
                // Removed in another tab while the form was open
                $this->database->executeStatement('UPDATE league_entrant SET removed_at = ' . TestClock::SQL_NOW . ' WHERE id = :id', ['id' => LeagueFixture::ENTRANT_NIGHT_OWLS]);
            }

            $page = $this->browser->request('POST', $form->getUri(), $values);
            self::assertResponseStatusCodeSame(422);

            return $page->filter('details[open] [data-league-entry-link]');
        };

        $later = $submit(LeagueFixture::week(5));
        self::assertCount(1, $later->filter('select[name="weekId"].is-invalid'));
        self::assertCount(0, $later->filter('select[name="entrantId"].is-invalid'));

        $removed = $submit(LeagueFixture::week(3));
        self::assertCount(1, $removed->filter('select[name="entrantId"].is-invalid'));
        self::assertCount(0, $removed->filter('select[name="weekId"].is-invalid'));
        self::assertSame(LeagueFixture::week(3), $removed->filter('select[name="weekId"] option[selected]')->attr('value'));
    }

    private function makeUpNightInWeek4(): void
    {
        $this->database->executeStatement('UPDATE league_week_round SET week_id = :week WHERE round_id = :round', ['week' => LeagueFixture::week(4), 'round' => LeagueFixture::ROUND_A_MAKE_UP_3]);
    }

    private function reader(): LeagueReader
    {
        return self::getContainer()->get(LeagueReader::class);
    }

    private function rowOf(LeagueView $view, string $entrantId): LeagueRow
    {
        foreach ($view->result->tables as $table) {
            foreach ($table->rows as $row) {
                if ($row->entrantId === $entrantId) {
                    return $row;
                }
            }
        }

        self::fail('No row for ' . $entrantId);
    }

    /**
     * @param array<string, mixed> $params
     */
    private function number(string $sql, array $params = []): int
    {
        $value = $this->database->fetchOne($sql, $params);
        self::assertTrue(is_int($value) || is_string($value));

        return (int) $value;
    }
}
