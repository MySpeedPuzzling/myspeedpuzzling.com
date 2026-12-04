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
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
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

        // Corner Crew's make-up: its team preselected (never saved without Save), a week to choose
        $makeUp = $page->filter('[data-league-needs-look] [data-league-issue="make_up"]');
        self::assertCount(1, $makeUp);
        self::assertSame(LeagueFixture::ENTRANT_CORNER_CREW, $makeUp->filter('select[name="entrantId"] option[selected]')->attr('value'));
        self::assertCount(1, $makeUp->filter('[data-league-entry-week]'));
        self::assertSame(1, $this->number('SELECT COUNT(*) FROM league_entry_link'), 'nothing applied by showing the page');
    }

    public function testAMakeUpIsMovedToAnotherWeekThenUndone(): void
    {
        $page = $this->browser->request('GET', self::TEAMS);
        $makeUp = $page->filter('[data-league-needs-look] [data-league-issue="make_up"]');
        $ref = (string) $makeUp->attr('data-league-issue-entry');
        $form = $makeUp->filter('form')->form();
        // Week 1, which Corner Crew played as well: both nights land in week 1 now
        $form['weekId'] = LeagueFixture::week(1);
        $this->browser->submit($form);
        self::assertResponseRedirects(self::TEAMS, 303);

        $view = $this->reader()->organiserView(LeagueFixture::LEAGUE_PAIRS, self::ORGANISER);
        self::assertTrue($this->rowOf($view, LeagueFixture::ENTRANT_CORNER_CREW)->cells[LeagueFixture::week(1)]->playedTwice, 'the make-up counts for week 1');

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

    public function testARegularNightsEntryCannotCountForAnotherWeek(): void
    {
        $page = $this->browser->request('GET', self::TEAMS);
        $values = $page->filter(sprintf('[data-league-entry-link="team:%s"]', LeagueFixture::TEAM_A_WALK_IN_1))->form()->getPhpValues();
        $values['entrantId'] = LeagueFixture::ENTRANT_TEA_AND_TILES;
        $values['weekId'] = LeagueFixture::week(2);
        $this->browser->request('POST', '/en/manage-league/' . LeagueFixture::LEAGUE_PAIRS . '/teams/entry', $values);

        self::assertResponseRedirects(self::TEAMS, 303);
        self::assertSame(0, $this->number('SELECT COUNT(*) FROM league_entry_link WHERE team_id = :id', ['id' => LeagueFixture::TEAM_A_WALK_IN_1]));
        $this->browser->followRedirect();
        self::assertSelectorTextContains('.alert-danger', 'make-up');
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
