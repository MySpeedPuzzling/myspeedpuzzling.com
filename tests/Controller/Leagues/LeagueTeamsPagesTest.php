<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Leagues;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Tests\DataFixtures\LeagueFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * A league's teams page (plan v2 LINK names, built in the ORG lane): add, edit, remove + restore, merge, "Not this team"
 * on a stored link. Access: ManageLeaguePagesTest.
 */
final class LeagueTeamsPagesTest extends WebTestCase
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

    public function testThePageListsTheTeamsAndTheirStoredLinks(): void
    {
        $page = $this->browser->request('GET', self::TEAMS);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $page->filter(sprintf('[data-league-team="%s"]', LeagueFixture::ENTRANT_SKY_PIECES)));
        self::assertCount(1, $page->filter(sprintf('[data-league-team="%s"] [data-league-link="%s"] [data-league-not-this-team]', LeagueFixture::ENTRANT_SKY_PIECES, LeagueFixture::PARTICIPANT_A_SUB_SAM)));
    }

    public function testAddingATeamWithATicket(): void
    {
        $page = $this->browser->request('GET', self::TEAMS);
        $form = $page->filter('[data-league-team-add-save]')->form();
        $form['name'] = 'Edge Runners';
        $form['divisionId'] = LeagueFixture::LEAGUE_DIVISION_RELAXED;
        $form['tickets'] = "T-9001\nT-9002";
        $this->browser->submit($form);

        self::assertResponseRedirects(self::TEAMS, 303);
        $id = $this->database->fetchOne("SELECT id FROM league_entrant WHERE league_id = :id AND name = 'Edge Runners'", ['id' => LeagueFixture::LEAGUE_PAIRS]);
        self::assertIsString($id);
        self::assertSame(2, $this->number('SELECT COUNT(*) FROM league_entrant_ticket WHERE entrant_id = :id', ['id' => $id]));
    }

    public function testATicketOfAnotherTeamIsRefusedWith422(): void
    {
        $page = $this->browser->request('GET', self::TEAMS);
        $form = $page->filter('[data-league-team-add-save]')->form();
        $form['name'] = 'Edge Runners';
        $form['divisionId'] = LeagueFixture::LEAGUE_DIVISION_RELAXED;
        $form['tickets'] = LeagueFixture::TICKET_CORNER_CREW;
        $this->browser->submit($form);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('[data-league-team-error]', LeagueFixture::TICKET_CORNER_CREW);
    }

    public function testEditingATeam(): void
    {
        $url = self::TEAMS . '/' . LeagueFixture::ENTRANT_PIECE_KEEPERS;
        $page = $this->browser->request('GET', $url);
        self::assertResponseIsSuccessful();
        $form = $page->filter('[data-league-team-save]')->form();
        $form['name'] = 'Piece Keepers United';
        $this->browser->submit($form);

        self::assertResponseRedirects(self::TEAMS, 303);
        self::assertSame('Piece Keepers United', $this->database->fetchOne('SELECT name FROM league_entrant WHERE id = :id', ['id' => LeagueFixture::ENTRANT_PIECE_KEEPERS]));
    }

    public function testATeamOfAnotherLeagueIsNotFound(): void
    {
        $this->browser->request('GET', '/en/manage-league/' . LeagueFixture::LEAGUE_RIVERBEND . '/teams/' . LeagueFixture::ENTRANT_PIECE_KEEPERS);
        self::assertResponseStatusCodeSame(404);
    }

    public function testRemovingThenRestoringATeam(): void
    {
        $page = $this->browser->request('GET', self::TEAMS . '/' . LeagueFixture::ENTRANT_PIECE_KEEPERS);
        $this->browser->submit($page->filter('[data-league-team-remove] button')->form());
        self::assertResponseRedirects(self::TEAMS, 303);

        $page = $this->browser->request('GET', self::TEAMS);
        $restore = $page->filter(sprintf('[data-league-removed-team="%s"] [data-league-restore]', LeagueFixture::ENTRANT_PIECE_KEEPERS));
        self::assertCount(1, $restore);
        $this->browser->submit($restore->form());
        self::assertResponseRedirects(self::TEAMS, 303);
        $this->browser->followRedirect();
        self::assertSame('', $this->browser->getCrawler()->filter('.alert-danger')->text(''));

        self::assertNull($this->database->fetchOne('SELECT removed_at FROM league_entrant WHERE id = :id', ['id' => LeagueFixture::ENTRANT_PIECE_KEEPERS]));
        $page = $this->browser->request('GET', self::TEAMS);
        self::assertCount(0, $page->filter(sprintf('[data-league-removed-team="%s"]', LeagueFixture::ENTRANT_PIECE_KEEPERS)));
    }

    public function testMergingATeamIntoAnother(): void
    {
        $page = $this->browser->request('GET', self::TEAMS . '/' . LeagueFixture::ENTRANT_PIECE_KEEPERS);
        $form = $page->filter('[data-league-team-merge] button')->form();
        $form['intoEntrantId'] = LeagueFixture::ENTRANT_CORNER_CREW;
        $this->browser->submit($form);

        self::assertResponseRedirects(self::TEAMS, 303);
        $this->browser->followRedirect();
        self::assertSame('', $this->browser->getCrawler()->filter('.alert-danger')->text(''));
        self::assertSame(0, $this->number('SELECT COUNT(*) FROM league_entrant WHERE id = :id', ['id' => LeagueFixture::ENTRANT_PIECE_KEEPERS]));
        self::assertSame(1, $this->number('SELECT COUNT(*) FROM league_entrant_ticket WHERE entrant_id = :id AND external_id = :ticket', ['id' => LeagueFixture::ENTRANT_CORNER_CREW, 'ticket' => strtolower(LeagueFixture::TICKET_PIECE_KEEPERS)]));
    }

    public function testNotThisTeamKeepsTheLinkAsARefusal(): void
    {
        $page = $this->browser->request('GET', self::TEAMS);
        $button = $page->filter(sprintf('[data-league-team="%s"] [data-league-link="%s"] [data-league-not-this-team]', LeagueFixture::ENTRANT_SKY_PIECES, LeagueFixture::PARTICIPANT_A_SUB_SAM));
        $this->browser->submit($button->form());

        self::assertResponseRedirects(self::TEAMS, 303);
        self::assertSame('refused', $this->database->fetchOne('SELECT kind FROM league_entrant_link WHERE participant_id = :p AND entrant_id = :e', ['p' => LeagueFixture::PARTICIPANT_A_SUB_SAM, 'e' => LeagueFixture::ENTRANT_SKY_PIECES]));
    }

    public function testLinkAgainLiftsTheRefusal(): void
    {
        $selector = sprintf('[data-league-team="%s"] [data-league-link="%s"]', LeagueFixture::ENTRANT_SKY_PIECES, LeagueFixture::PARTICIPANT_A_SUB_SAM);
        $page = $this->browser->request('GET', self::TEAMS);
        $this->browser->submit($page->filter($selector . ' [data-league-not-this-team]')->form());

        $page = $this->browser->request('GET', self::TEAMS);
        $again = $page->filter($selector . ' [data-league-link-again]');
        self::assertCount(1, $again);
        $this->browser->submit($again->form());

        self::assertResponseRedirects(self::TEAMS, 303);
        self::assertSame('linked', $this->database->fetchOne('SELECT kind FROM league_entrant_link WHERE participant_id = :p AND entrant_id = :e', ['p' => LeagueFixture::PARTICIPANT_A_SUB_SAM, 'e' => LeagueFixture::ENTRANT_SKY_PIECES]));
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
