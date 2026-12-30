<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\AnswerBorrowRequest;
use SpeedPuzzling\Web\Message\AskToBorrowPuzzles;
use SpeedPuzzling\Web\Tests\DataFixtures\CollectionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OAuth2ClientFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OrganizationFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * An organization's collection (docs/features/collections/organization-collections.md) must never tell who is on the
 * team (O13): no page outside the team names the holder or who added a puzzle, the holder's library and API v1 do not
 * list it to others, and a draft organization or a collection only for the team stays with the team (O12). **Add every
 * new surface that shows an organization's collection.**
 *
 * Cast: HOLDER = PLAYER_WITH_STRIPE (Sarah Williams, the organization's creator) holds COLLECTION_STRIPE_TREFL - the
 * only collection holding PUZZLE_1000_04 -, attached to ORGANIZATION_RIVERBEND; TEAM = PLAYER_WITH_FAVORITES (Michael
 * Johnson, maintainer) added PUZZLE_1000_04; STRANGER = PLAYER_ADMIN (signed in, not on the team - admins are not).
 * Every "not shown" has its positive control: the team sees the same sentinel.
 */
final class OrganizationCollectionCanaryTest extends WebTestCase
{
    private const string HOLDER = PlayerFixture::PLAYER_WITH_STRIPE;
    private const string HOLDER_NAME = 'Sarah Williams';
    private const string TEAM = PlayerFixture::PLAYER_WITH_FAVORITES;
    private const string TEAM_NAME = 'Michael Johnson';
    private const string STRANGER = PlayerFixture::PLAYER_ADMIN;

    private const string COLLECTION = CollectionFixture::COLLECTION_STRIPE_TREFL;
    private const string COLLECTION_NAME = 'My Trefl Collection';
    private const string SENTINEL = PuzzleFixture::PUZZLE_1000_04;

    private const string COLLECTION_URL = '/en/collection/' . self::COLLECTION;
    private const string ORGANIZATION_URL = '/en/organizations/' . OrganizationFixture::ORGANIZATION_RIVERBEND_SLUG;
    private const string LIBRARY_URL = '/en/puzzle-library/' . self::HOLDER;

    public function testNobodyOutsideTheTeamLearnsWhoHoldsItOrWhoAdded(): void
    {
        $browser = self::createClient();
        $this->attach(OrganizationFixture::ORGANIZATION_RIVERBEND);

        foreach ([null, self::STRANGER] as $viewer) {
            $this->signIn($browser, $viewer);
            $who = $viewer ?? 'a guest';

            $organization = $this->page($browser, self::ORGANIZATION_URL);
            self::assertStringContainsString('data-org-collection="' . self::COLLECTION . '"', $organization, "No canary: {$who} does not see the organization's collection.");
            $this->assertNoTeam($organization, "organization page for {$who}");

            $collection = $this->page($browser, self::COLLECTION_URL);
            self::assertStringContainsString(self::SENTINEL, $collection, "No canary: {$who} does not see the collection's puzzles.");
            self::assertStringContainsString(OrganizationFixture::ORGANIZATION_RIVERBEND_NAME, $collection);
            $this->assertNoTeam($collection, "collection page for {$who}");
            $fetched = CollectionListAnswers::everything($browser, self::COLLECTION_URL, [self::SENTINEL]);
            self::assertStringContainsString(self::SENTINEL, $fetched, "No canary: {$who} does not get the list.");
            $this->assertNoTeam($fetched, "what the collection page fetches for {$who}");
            self::assertStringNotContainsString('collection-added-by', $fetched);
            self::assertStringNotContainsString('"ownerSolved"', $fetched);
            self::assertStringNotContainsString('collection-added-by', $collection);
            // "My puzzles" is a player's word, never the club's (O21)
            self::assertStringNotContainsString('My puzzles', $collection);

            $library = $this->page($browser, self::LIBRARY_URL);
            self::assertStringNotContainsString(self::COLLECTION_NAME, $library, "The holder's library lists the organization's collection to {$who}.");
        }

        // A signed-in player outside the team may ask the organization
        self::assertStringContainsString('organization-collection-ask', $this->page($browser, self::COLLECTION_URL));

        // ... except for what the organization has lent out: shown as lent out, never to whom (O14)
        $this->database()->executeStatement(
            "INSERT INTO lent_puzzle (id, lent_at, puzzle_id, organization_id, current_holder_name, notes) VALUES (:id, TIMESTAMP '2019-03-07 12:00', :puzzle, :org, 'Wombat Borrower', 'Zebra-striped note')",
            ['id' => Uuid::uuid7()->toString(), 'puzzle' => self::SENTINEL, 'org' => OrganizationFixture::ORGANIZATION_RIVERBEND],
        );
        $lent = $this->page($browser, self::COLLECTION_URL) . CollectionListAnswers::everything($browser, self::COLLECTION_URL, [self::SENTINEL]);
        self::assertStringContainsString('organization-collection-lent-out', $lent);
        self::assertStringNotContainsString('/ask-to-borrow/' . self::SENTINEL, $lent);
        // Free or lent out is for everybody signed in - who has it, since when and the note are the team's (O24)
        self::assertStringContainsString('data-lent="1"', $lent);
        $this->signIn($browser, null);
        $guest = $this->page($browser, self::COLLECTION_URL) . CollectionListAnswers::everything($browser, self::COLLECTION_URL, [self::SENTINEL]);
        self::assertStringContainsString('organization-collection-sign-in', $guest);
        self::assertStringNotContainsString('data-lent=', $guest);
        self::assertStringContainsString('"lent":"', $lent);
        self::assertStringNotContainsString('"lent"', $guest);
        $this->signIn($browser, self::TEAM);
        $team = $this->page($browser, self::COLLECTION_URL);

        foreach (['Wombat Borrower', '7 Mar 2019', 'Zebra-striped note'] as $teams) {
            self::assertStringContainsString($teams, $team, 'No canary: the team does not see it.');
            self::assertStringNotContainsString($teams, $lent);
            self::assertStringNotContainsString($teams, $guest);
        }

        // The lend window and the return are the team's alone, with their streams
        $this->signIn($browser, self::STRANGER);
        foreach ([['GET', '/lend/' . self::SENTINEL], ['POST', '/lend/' . self::SENTINEL]] as [$method, $address]) {
            $browser->request($method, self::COLLECTION_URL . $address, [], [], ['HTTP_ACCEPT' => 'text/vnd.turbo-stream.html, text/html', 'HTTP_TURBO_FRAME' => 'modal-frame']);
            self::assertResponseStatusCodeSame(404);
        }

        // API v1: never in the holder's lists for anybody else
        $this->authenticate($browser, self::STRANGER);
        foreach (['/collections', '/library'] as $list) {
            $browser->request('GET', '/api/v1/players/' . self::HOLDER . $list);
            self::assertResponseIsSuccessful();
            self::assertStringNotContainsString(self::COLLECTION, (string) $browser->getResponse()->getContent(), "API v1 {$list} lists the organization's collection to a stranger.");
        }
    }

    public function testTheTeamSeesWhoAddedAndCanManage(): void
    {
        $browser = self::createClient();
        $this->attach(OrganizationFixture::ORGANIZATION_RIVERBEND);

        $this->signIn($browser, self::HOLDER);
        $collection = $this->page($browser, self::COLLECTION_URL);
        self::assertStringContainsString('collection-added-by', $collection);
        self::assertStringContainsString(self::TEAM_NAME, $collection);
        self::assertStringContainsString('/en/collection/' . self::COLLECTION . '/organization', $collection);

        // The holder's own library still has it, as the organization's - not as "My puzzles" (O21)
        $row = (new Crawler($this->page($browser, self::LIBRARY_URL)))->filter('[data-collection="' . self::COLLECTION . '"]');
        self::assertStringContainsString(self::COLLECTION_NAME, $row->text());
        self::assertSame(OrganizationFixture::ORGANIZATION_RIVERBEND_NAME, $row->filter('[data-testid="library-collection-type"]')->text());
        self::assertStringContainsString('Everybody', $row->text());

        // Its form: no "My puzzles - I have them at home" to pick, and "Only me" is the team; saving keeps the type
        $form = new Crawler($this->page($browser, '/en/edit-collection/' . self::COLLECTION), 'http://localhost/en/edit-collection/' . self::COLLECTION);
        $words = $form->filter('form[name="collection_form"]')->text();
        self::assertSame(OrganizationFixture::ORGANIZATION_RIVERBEND_NAME, $form->filter('[data-testid="collection-form-organization"]')->attr('data-organization'));
        self::assertStringContainsString('Only the team', $words);
        self::assertStringNotContainsString('My puzzles', $words);
        self::assertStringNotContainsString('Only me', $words);
        $browser->submit($form->filter('form[name="collection_form"]')->form(['collection_form[name]' => 'Club shelf']));
        self::assertResponseRedirects(self::COLLECTION_URL);
        self::assertSame(['name' => 'Club shelf', 'type' => 'owned'], $this->database()->fetchAssociative('SELECT name, type FROM collection WHERE id = :id', ['id' => self::COLLECTION]));
    }

    /**
     * Somebody the team chose for a shared collection finds it under "Shared with you" - as the organization's, never as
     * its holder's, and not at all while the organization is a draft (O12, O13).
     */
    public function testAChosenPersonReadsTheOrganizationUnderSharedWithYou(): void
    {
        $browser = self::createClient();
        $this->attach(OrganizationFixture::ORGANIZATION_RIVERBEND);
        $this->database()->executeStatement("UPDATE collection SET visibility = 'shared' WHERE id = :id", ['id' => self::COLLECTION]);
        $this->database()->executeStatement(
            "INSERT INTO collection_viewer (id, owner_id, collection_id, viewer_id, level, added_at) VALUES (:id, :owner, :collection, :viewer, 'add', " . TestClock::SQL_NOW . ')',
            ['id' => Uuid::uuid7()->toString(), 'owner' => self::HOLDER, 'collection' => self::COLLECTION, 'viewer' => self::STRANGER],
        );
        $library = '/en/puzzle-library/' . self::STRANGER;
        $window = '/en/collections/' . PuzzleFixture::PUZZLE_500_01 . '/add';

        $this->signIn($browser, self::STRANGER);
        $shared = (new Crawler($this->page($browser, $library)))->filter('[data-testid="library-shared-with-you-section"]');
        self::assertStringContainsString(self::COLLECTION_NAME, $shared->text());
        self::assertStringContainsString(OrganizationFixture::ORGANIZATION_RIVERBEND_NAME, $shared->text());
        $this->assertNoTeam($shared->html(), '"Shared with you" on the library');
        $inWindow = (new Crawler($this->page($browser, $window)))->filter('[data-testid="add-to-shared-collections"]');
        self::assertStringContainsString(OrganizationFixture::ORGANIZATION_RIVERBEND_NAME, $inWindow->text());
        $this->assertNoTeam($inWindow->html(), '"Add to collection" window');

        $this->attach(OrganizationFixture::ORGANIZATION_HARBOR_CLUB_DRAFT);
        self::assertStringNotContainsString(self::COLLECTION, $this->page($browser, $library));
        self::assertStringNotContainsString(self::COLLECTION, $this->page($browser, $window));
    }

    public function testADraftOrganizationAndATeamOnlyCollectionStayWithTheTeam(): void
    {
        $browser = self::createClient();
        // The draft organization is PLAYER_WITH_STRIPE's too
        $this->attach(OrganizationFixture::ORGANIZATION_HARBOR_CLUB_DRAFT);

        foreach ([null, self::STRANGER] as $viewer) {
            $this->signIn($browser, $viewer);
            $browser->request('GET', self::COLLECTION_URL);
            self::assertStringNotContainsString(self::SENTINEL, (string) $browser->getResponse()->getContent(), 'A draft organization\'s collection was shown outside its team.');
            self::assertSame('', CollectionListAnswers::everything($browser, self::COLLECTION_URL, [self::SENTINEL]));
        }

        $this->signIn($browser, self::HOLDER);
        self::assertStringContainsString(self::SENTINEL, $this->page($browser, self::COLLECTION_URL));

        // A private collection of a public organization: only its team, on the organization page too
        $this->attach(OrganizationFixture::ORGANIZATION_RIVERBEND);
        $this->database()->executeStatement("UPDATE collection SET visibility = 'private' WHERE id = :id", ['id' => self::COLLECTION]);

        foreach ([null, self::STRANGER] as $viewer) {
            $this->signIn($browser, $viewer);
            self::assertStringNotContainsString(self::COLLECTION, $this->page($browser, self::ORGANIZATION_URL));
            $browser->request('GET', self::COLLECTION_URL);
            self::assertStringNotContainsString(self::SENTINEL, (string) $browser->getResponse()->getContent());
            self::assertSame('', CollectionListAnswers::everything($browser, self::COLLECTION_URL, [self::SENTINEL]));
        }

        $this->signIn($browser, self::TEAM);
        self::assertStringContainsString('data-org-collection="' . self::COLLECTION . '"', $this->page($browser, self::ORGANIZATION_URL));
        self::assertStringContainsString(self::SENTINEL, $this->page($browser, self::COLLECTION_URL));
    }

    /**
     * A librarian (O23) is not on the team: they see who added and who has a puzzle, but not who holds the collection - and
     * nobody outside the team learns who the librarians are.
     */
    public function testALibrarianIsNamedToTheTeamAloneAndDoesNotLearnWhoHoldsIt(): void
    {
        $browser = self::createClient();
        $this->attach(OrganizationFixture::ORGANIZATION_HARBOR_CLUB_DRAFT);
        $this->database()->insert('collection_librarian', ['id' => Uuid::uuid7()->toString(), 'collection_id' => self::COLLECTION, 'player_id' => PlayerFixture::PLAYER_REGULAR, 'added_at' => TestClock::sqlParameter()]);

        // Also of a draft organization: they work in it. Its page stays closed, so its name is no link
        $this->signIn($browser, PlayerFixture::PLAYER_REGULAR);
        $crawler = new Crawler($this->page($browser, self::COLLECTION_URL));
        $page = $crawler->filter('main')->count() > 0 ? $crawler->filter('main')->html() : $crawler->html();
        self::assertStringContainsString(self::SENTINEL, $page);
        self::assertStringContainsString('collection-added-by', $page);
        self::assertStringNotContainsString(self::HOLDER_NAME, $page);
        self::assertStringNotContainsString(self::HOLDER, $page);
        $fetched = CollectionListAnswers::everything($browser, self::COLLECTION_URL, [self::SENTINEL]);
        self::assertStringContainsString('collection-added-by', $fetched);
        self::assertStringNotContainsString(self::HOLDER_NAME, $fetched);
        self::assertStringNotContainsString(self::HOLDER, $fetched);
        self::assertCount(0, $crawler->filter('a[data-testid="collection-organization"]'));
        $library = (new Crawler($this->page($browser, '/en/puzzle-library/' . PlayerFixture::PLAYER_REGULAR)))->filter('[data-testid="library-looked-after"]');
        self::assertStringContainsString(self::COLLECTION_NAME, $library->text());
        $this->assertNoTeam($library->html(), '"Collections you look after"');

        $this->attach(OrganizationFixture::ORGANIZATION_RIVERBEND);

        foreach ([null, self::STRANGER] as $viewer) {
            $this->signIn($browser, $viewer);

            foreach ([self::COLLECTION_URL, self::ORGANIZATION_URL] as $url) {
                $html = $this->page($browser, $url);
                self::assertStringNotContainsString(PlayerFixture::PLAYER_REGULAR_NAME, $html);
                self::assertStringNotContainsString('looked-after', $html);
            }

            $browser->request('GET', self::COLLECTION_URL . '/organization');
            self::assertFalse($browser->getResponse()->isSuccessful());
        }

        // Somebody else's library never says what they look after
        self::assertStringNotContainsString('library-looked-after', $this->page($browser, '/en/puzzle-library/' . PlayerFixture::PLAYER_REGULAR));

        $this->signIn($browser, self::TEAM);
        self::assertStringContainsString(PlayerFixture::PLAYER_REGULAR_NAME, $this->page($browser, self::COLLECTION_URL . '/organization'));
    }

    /**
     * Asking the club (O14): the asker reads the organization's name on the request and in the notification of its
     * answer - never who on the team answered. The team sees the request on its own page.
     */
    public function testTheAskerReadsTheOrganizationNeverWhoAnswered(): void
    {
        $browser = self::createClient();
        $this->attach(OrganizationFixture::ORGANIZATION_RIVERBEND);
        $asker = PlayerFixture::PLAYER_REGULAR;
        $bus = self::getContainer()->get(MessageBusInterface::class);

        $bus->dispatch(new AskToBorrowPuzzles(
            sendId: Uuid::uuid7()->toString(),
            askerId: $asker,
            puzzlesByOwner: [],
            puzzlesByOrganization: [OrganizationFixture::ORGANIZATION_RIVERBEND => [self::SENTINEL]],
        ));
        $requestId = $this->database()->fetchOne('SELECT id FROM borrow_request WHERE organization_id = :org', ['org' => OrganizationFixture::ORGANIZATION_RIVERBEND]);
        self::assertIsString($requestId);
        $itemId = $this->database()->fetchOne('SELECT id FROM borrow_request_item WHERE request_id = :id', ['id' => $requestId]);
        self::assertIsString($itemId);

        // The team: the request on its page, the asker named (asking was their consent)
        $this->signIn($browser, self::TEAM);
        self::assertStringContainsString('John Doe', $this->page($browser, '/en/borrow-requests/' . $requestId));
        $teamRows = $browser->request('GET', '/en/notifications')->filter('.ntf-row')->reduce(static fn ($row): bool => str_contains($row->html(), '/borrow-requests/' . $requestId));
        self::assertCount(1, $teamRows, 'The team is not told of the ask.');
        self::assertStringContainsString('from ' . OrganizationFixture::ORGANIZATION_RIVERBEND_NAME, $teamRows->text(), 'The team\'s notification does not say which organization was asked.');

        $bus->dispatch(new AnswerBorrowRequest(requestId: $requestId, playerId: self::TEAM, answers: [$itemId => 'declined']));

        $this->signIn($browser, $asker);
        $content = $this->page($browser, '/en/borrow-requests/' . $requestId);
        self::assertStringContainsString(OrganizationFixture::ORGANIZATION_RIVERBEND_NAME, $content, 'No canary: the request does not name the organization.');
        $this->assertNoTeam($content, 'borrow request page for the asker');

        // The notification's row (the reader's other notifications may name these players for other reasons)
        $crawler = $browser->request('GET', '/en/notifications');
        self::assertResponseIsSuccessful();
        $rows = $crawler->filter('.ntf-row')->reduce(static fn ($row): bool => str_contains($row->html(), '/borrow-requests/' . $requestId));
        self::assertCount(1, $rows, 'No canary: the answer is not among the asker\'s notifications.');
        self::assertStringContainsString(OrganizationFixture::ORGANIZATION_RIVERBEND_NAME, $rows->html());
        $this->assertNoTeam($rows->outerHtml(), 'notification of the answer');

        // A team member who blocks the asker no longer sees the ask (BlocklistCanaryTest's rule for the team)
        $this->database()->executeStatement(
            "INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (:id, :blocker, :blocked, " . TestClock::SQL_NOW . ", 'self')",
            ['id' => Uuid::uuid7()->toString(), 'blocker' => self::TEAM, 'blocked' => $asker],
        );
        $this->signIn($browser, self::TEAM);
        $browser->request('GET', '/en/borrow-requests/' . $requestId);
        self::assertResponseStatusCodeSame(404, 'A blocked asker\'s request is shown to the team member who blocked them.');
    }

    private function attach(string $organizationId): void
    {
        $database = $this->database();
        $database->executeStatement('UPDATE collection SET organization_id = :org WHERE id = :id', ['org' => $organizationId, 'id' => self::COLLECTION]);
        $database->executeStatement(
            'UPDATE collection_item SET added_by_id = :team, added_by_someone_else = true WHERE collection_id = :id AND puzzle_id = :puzzle',
            ['team' => self::TEAM, 'id' => self::COLLECTION, 'puzzle' => self::SENTINEL],
        );
    }

    private function assertNoTeam(string $content, string $where): void
    {
        foreach ([self::HOLDER, self::HOLDER_NAME, self::TEAM, self::TEAM_NAME] as $trace) {
            self::assertStringNotContainsString($trace, $content, "The {$where} names somebody on the team ({$trace}).");
        }
    }

    private function signIn(KernelBrowser $browser, null|string $playerId): void
    {
        $browser->setServerParameters([]);
        $browser->restart();

        if ($playerId !== null) {
            TestingLogin::asPlayer($browser, $playerId);
        }
    }

    private function page(KernelBrowser $browser, string $url): string
    {
        $browser->request('GET', $url);
        self::assertResponseIsSuccessful($url);

        return (string) $browser->getResponse()->getContent();
    }

    private function authenticate(KernelBrowser $browser, string $playerId): void
    {
        $browser->setServerParameters([]);
        $browser->restart();
        OAuth2TestHelper::addBearerToken($browser, OAuth2TestHelper::createAccessToken(
            $browser,
            OAuth2ClientFixture::CONFIDENTIAL_CLIENT_ID,
            $playerId,
            ['collections:read'],
        ));
    }

    private function database(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
