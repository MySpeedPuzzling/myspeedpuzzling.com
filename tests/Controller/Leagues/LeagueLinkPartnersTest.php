<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Leagues;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Services\Leagues\LeagueReader;
use SpeedPuzzling\Web\Tests\Controller\InternalApi\InternalApiRequests;
use SpeedPuzzling\Web\Tests\DataFixtures\LeagueFixture as League;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * "Link N partners to their teams" (LinkLeaguePartners): partners who are in their pairs on the participants sheet but
 * linked to no team - offered once each on the teams page, counted once on the overview, and the internal API's bulk
 * call. On the Brookfield league with the links of its second members taken away:
 * Finn (Blue Border, 4 nights), Dan (Piece Keepers, 5 nights) and Leo (Lazy Edges, at both venues) belong clearly;
 * Sam stood in for two teams, Ben was told "Not this team", Kim would be Night Owls' third person.
 */
final class LeagueLinkPartnersTest extends WebTestCase
{
    use InternalApiRequests;

    private const string OVERVIEW = '/en/manage-league/' . League::LEAGUE_PAIRS;
    private const string TEAMS = self::OVERVIEW . '/teams';

    private KernelBrowser $browser;
    private Connection $database;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        $this->browser->disableReboot();
        $this->database = self::getContainer()->get(Connection::class);
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_WITH_STRIPE);

        foreach ([League::PARTICIPANT_B_BLUE_2, League::PARTICIPANT_B_KEEPERS_2, League::PARTICIPANT_A_LAZY_2, League::PARTICIPANT_B_LAZY_2, League::PARTICIPANT_A_SUB_SAM] as $participantId) {
            self::assertGreaterThan(0, $this->database->executeStatement('DELETE FROM league_entrant_link WHERE participant_id = :id', ['id' => $participantId]));
        }

        $this->database->executeStatement("UPDATE league_entrant_link SET kind = 'refused' WHERE participant_id = :id", ['id' => League::PARTICIPANT_B_QUICK_2]);
        $this->database->executeStatement('DELETE FROM league_entry_link WHERE id = :id', ['id' => League::ENTRY_LINK_OWLS_KIM]);
    }

    public function testPartnersAreOfferedOnceEachAndLinkedWithOneButton(): void
    {
        // The overview: one line however many nights, counting whom the organiser can link, with the way there
        $overview = $this->browser->request('GET', self::OVERVIEW);
        $warning = $overview->filter('[data-league-warning="partner_not_linked"]');
        self::assertCount(1, $warning);
        self::assertStringContainsString('4 partners are not linked to their teams yet.', $warning->text());
        self::assertStringEndsWith('/teams#partners', (string) $warning->filter('a')->attr('href'));

        $page = $this->browser->request('GET', self::TEAMS);
        $card = $page->filter('[data-league-partners]#partners');
        self::assertSame('Link 3 partners to their teams', $card->filter('[data-league-link-partners]')->text());
        self::assertSame([
            'pair_full Kim Spare would be a third person in Night Owls. Link them in the team\'s row below, or as a substitute.',
            'refused Ben Swift: you said they do not play for Quick Corners.',
            'two_teams Sam Stand-in played with Sky Pieces and also with Tea & Tiles. Each result counts for the team they played with.',
        ], $card->filter('[data-league-partner-left-out]')->each(static fn ($item): string => $item->attr('data-league-partner-left-out') . ' ' . $item->text()));

        // In the teams' rows: the person once, with "Link"; nobody is sent to the participants sheet for them
        $partnersOf = static fn (string $teamId): array => $page->filter(sprintf('[data-league-team="%s"] [data-league-partner-not-linked]', $teamId))->each(static fn ($item): string => $item->text());
        self::assertSame(['Partner not linked yet: Dan Field Link'], $partnersOf(League::ENTRANT_PIECE_KEEPERS));
        self::assertSame(['Partner not linked yet: Leo Lane Link'], $partnersOf(League::ENTRANT_LAZY_EDGES));
        self::assertSame(['Partner not linked yet: Kim Spare Link Link as a substitute'], $partnersOf(League::ENTRANT_NIGHT_OWLS));
        self::assertSame([], $partnersOf(League::ENTRANT_QUICK_CORNERS), 'a refused one has "Link again" among the links');
        self::assertCount(0, $page->filter('[data-league-one-person]'));

        $tables = $this->tables();
        $this->browser->submit($card->filter('[data-league-link-partners]')->form());
        self::assertResponseRedirects(self::TEAMS, 303);
        self::assertSame([
            [League::PARTICIPANT_B_BLUE_2, League::ENTRANT_BLUE_BORDER, false],
            [League::PARTICIPANT_B_KEEPERS_2, League::ENTRANT_PIECE_KEEPERS, false],
            [League::PARTICIPANT_A_LAZY_2, League::ENTRANT_LAZY_EDGES, false],
            [League::PARTICIPANT_B_LAZY_2, League::ENTRANT_LAZY_EDGES, false],
        ], $this->linksOf(League::PARTICIPANT_B_BLUE_2, League::PARTICIPANT_B_KEEPERS_2, League::PARTICIPANT_A_LAZY_2, League::PARTICIPANT_B_LAZY_2));
        self::assertSame([], $this->linksOf(League::PARTICIPANT_A_SUB_SAM, League::PARTICIPANT_B_SUB_KIM, League::PARTICIPANT_B_QUICK_2));
        self::assertSame($tables, $this->tables(), 'the standings stay as they were');

        // Kim, decided by the organiser: a stand-in. Then nothing is left to do, and the overview says nothing
        $page = $this->browser->followRedirect();
        self::assertStringContainsString('3 partners linked to their teams.', $page->filter('[data-flash="success"]')->text());
        self::assertCount(0, $page->filter('[data-league-link-partners]'));
        $this->browser->submit($page->filter(sprintf('[data-league-team="%s"] [data-league-link-substitute]', League::ENTRANT_NIGHT_OWLS))->form());
        self::assertSame([[League::PARTICIPANT_B_SUB_KIM, League::ENTRANT_NIGHT_OWLS, true]], $this->linksOf(League::PARTICIPANT_B_SUB_KIM));
        self::assertCount(0, $this->browser->request('GET', self::OVERVIEW)->filter('[data-league-warning="partner_not_linked"]'));

        // Sam of two teams stays a note in the rows - no card that could never be finished
        $page = $this->browser->request('GET', self::TEAMS);
        self::assertCount(0, $page->filter('[data-league-partners]'));
        self::assertCount(2, $page->filter('[data-league-partner-not-linked]'));
    }

    public function testAFormNamingPeopleWhoDoNotBelongThereLinksNobody(): void
    {
        $page = $this->browser->request('GET', self::TEAMS);
        $values = $page->filter('[data-league-link-partners]')->form()->getPhpValues();
        $values['partners'] = [
            // Refused, of two teams, with another team's pair, no pair at all
            League::PARTICIPANT_B_QUICK_2 . ':' . League::ENTRANT_QUICK_CORNERS,
            League::PARTICIPANT_A_SUB_SAM . ':' . League::ENTRANT_SKY_PIECES,
            League::PARTICIPANT_B_BLUE_2 . ':' . League::ENTRANT_PIECE_KEEPERS,
            'nonsense',
        ];
        $this->browser->request('POST', self::TEAMS . '/link-partners', $values);
        self::assertResponseRedirects(self::TEAMS, 303);
        self::assertStringContainsString('Nobody was linked', $this->browser->followRedirect()->filter('[data-flash="info"]')->text());
        self::assertSame([], $this->linksOf(League::PARTICIPANT_B_QUICK_2, League::PARTICIPANT_A_SUB_SAM, League::PARTICIPANT_B_BLUE_2));

        // Somebody else's league
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_REGULAR);
        $this->browser->request('POST', self::TEAMS . '/link-partners', $values);
        self::assertResponseStatusCodeSame(403);
    }

    public function testOnlyAPairWithOnePersonIsSentToTheParticipantsSheet(): void
    {
        $this->database->executeStatement('DELETE FROM competition_participant_round WHERE participant_id = :id', ['id' => League::PARTICIPANT_B_KEEPERS_2]);

        $page = $this->browser->request('GET', self::TEAMS);
        $keepers = $page->filter(sprintf('[data-league-team="%s"]', League::ENTRANT_PIECE_KEEPERS));
        self::assertCount(0, $keepers->filter('[data-league-partner-not-linked]'));
        self::assertSame('Only one person in the pair on 5 nights - add the partner: Participants sheet', $keepers->filter('[data-league-one-person]')->text());
        self::assertStringEndsWith('/participants-sheet/' . League::VENUE_B, (string) $keepers->filter('[data-league-one-person] a')->attr('href'));
        self::assertCount(1, $page->filter('[data-league-one-person]'));
    }

    public function testPeopleOfAnEventTheOrganiserDoesNotManageAreNeitherNamedNorLinked(): void
    {
        $this->database->executeStatement('UPDATE competition SET series_id = NULL, added_by_player_id = :other WHERE id = :venue', ['other' => PlayerFixture::PLAYER_REGULAR, 'venue' => League::VENUE_B]);
        $this->database->executeStatement('UPDATE competition_round SET results_published_at = ' . TestClock::SQL_NOW . ' WHERE results_published_at IS NULL AND competition_id = :venue', ['venue' => League::VENUE_B]);

        $page = $this->browser->request('GET', self::TEAMS);
        $partners = $page->filter('[data-league-partners]')->text() . implode(' ', $page->filter('[data-league-partner-not-linked]')->each(static fn ($item): string => $item->text()));
        self::assertStringContainsString('Somebody in Piece Keepers is from an event you do not manage.', $partners);

        foreach (['Finn Marsh', 'Dan Field', 'Kim Spare', 'Ben Swift'] as $name) {
            self::assertStringNotContainsString($name, $partners);
        }

        // Leo at the organiser's own venue is the only one left to link
        $this->browser->submit($page->filter('[data-league-link-partners]')->form());
        self::assertSame([[League::PARTICIPANT_A_LAZY_2, League::ENTRANT_LAZY_EDGES, false]], $this->linksOf(League::PARTICIPANT_A_LAZY_2, League::PARTICIPANT_B_LAZY_2, League::PARTICIPANT_B_KEEPERS_2));
    }

    public function testTheInternalApiSaysWhomItWouldLinkThenLinksThem(): void
    {
        $path = '/internal-api/leagues/' . League::LEAGUE_PAIRS . '/links/partners';

        $answer = self::callInternalApi($this->browser, 'POST', $path, ['dryRun' => null]);
        self::assertResponseStatusCodeSame(400);
        self::assertIsArray($answer['errors']);
        self::assertSame(['dryRun'], array_keys($answer['errors']));

        $dry = self::callInternalApi($this->browser, 'POST', $path, ['dryRun' => true]);
        self::assertResponseIsSuccessful((string) json_encode($dry));
        self::assertSame([], $this->linksOf(League::PARTICIPANT_B_BLUE_2, League::PARTICIPANT_B_KEEPERS_2));
        self::assertSame([true, 3, 3], [$dry['dryRun'], $dry['linkedCount'], $dry['leftOutCount']]);
        self::assertIsArray($dry['linked']);
        self::assertSame(['participantIds' => [League::PARTICIPANT_B_BLUE_2], 'name' => 'Finn Marsh', 'entrantId' => League::ENTRANT_BLUE_BORDER, 'team' => 'Blue Border'], $dry['linked'][0]);
        self::assertIsArray($dry['leftOut']);
        self::assertSame([
            'participantIds' => [League::PARTICIPANT_A_SUB_SAM],
            'name' => 'Sam Stand-in',
            'entrantId' => League::ENTRANT_SKY_PIECES,
            'team' => 'Sky Pieces',
            'reason' => 'two_teams',
            'otherTeams' => [['entrantId' => League::ENTRANT_TEA_AND_TILES, 'team' => 'Tea & Tiles']],
        ], $dry['leftOut'][2]);

        $done = self::callInternalApi($this->browser, 'POST', $path, ['dryRun' => false]);
        self::assertSame([...$dry, 'dryRun' => false], $done);
        self::assertCount(2, $this->linksOf(League::PARTICIPANT_B_BLUE_2, League::PARTICIPANT_B_KEEPERS_2));

        $again = self::callInternalApi($this->browser, 'POST', $path, ['dryRun' => false]);
        self::assertSame([0, 3], [$again['linkedCount'], $again['leftOutCount']]);
    }

    /**
     * @return list<array{mixed, mixed, bool}> participant, team, stand-in - in the order asked
     */
    private function linksOf(string ...$participantIds): array
    {
        $links = [];

        foreach ($participantIds as $participantId) {
            foreach ($this->database->fetchAllAssociative("SELECT entrant_id, substitute FROM league_entrant_link WHERE participant_id = :id AND kind = 'linked'", ['id' => $participantId]) as $row) {
                $links[] = [$participantId, $row['entrant_id'], (bool) $row['substitute']];
            }
        }

        return $links;
    }

    /**
     * The organiser's tables as numbers - linking somebody whose pair counts already must not move them.
     */
    private function tables(): string
    {
        $result = self::getContainer()->get(LeagueReader::class)->organiserView(League::LEAGUE_PAIRS, PlayerFixture::PLAYER_WITH_STRIPE)->result;

        return json_encode([$result->tables, $result->groupTables, $result->awards], JSON_THROW_ON_ERROR);
    }
}
