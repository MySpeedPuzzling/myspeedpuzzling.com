<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\AskToBorrowPuzzles;
use SpeedPuzzling\Web\Tests\DataFixtures\CollectionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OrganizationFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\PuzzleBoxSeeding;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\DomCrawler\Form;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Lending from an organization's collection (docs/features/collections/organization-collections.md O7, O20): the picker
 * offers favourites and the player search, a typed #code and a plain name still work, and the team member may borrow the
 * club's puzzle themselves - while a player's own lend to themselves stays refused.
 */
final class OrganizationCollectionLendTest extends WebTestCase
{
    private const string COLLECTION = CollectionFixture::COLLECTION_STRIPE_TREFL;
    private const string HOLDER = PlayerFixture::PLAYER_WITH_STRIPE;
    private const string TEAM = PlayerFixture::PLAYER_WITH_FAVORITES;
    private const string PUZZLE = PuzzleFixture::PUZZLE_1000_04;
    private const string LIST_URL = '/en/collection/' . self::COLLECTION;
    private const array TURBO = ['HTTP_ACCEPT' => 'text/vnd.turbo-stream.html, text/html, application/xhtml+xml'];
    private const string LEND_URL = '/en/collection/' . self::COLLECTION . '/lend/' . self::PUZZLE;

    public function testTheTeamPicksAPersonTypesOneOrBorrowsItThemselves(): void
    {
        $browser = self::createClient();
        $this->database()->executeStatement('UPDATE collection SET organization_id = :org WHERE id = :id', ['org' => OrganizationFixture::ORGANIZATION_RIVERBEND, 'id' => self::COLLECTION]);

        TestingLogin::asPlayer($browser, self::TEAM);
        $crawler = $browser->request('GET', self::LEND_URL);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('[data-testid="organization-collection-out"]'));
        $picker = $crawler->filter('select[name="lend_puzzle_form[borrowerCode]"]');
        self::assertCount(1, $picker);
        // The team member's favourites at once, everybody else while typing
        self::assertCount(1, $picker->filter('option[value="#PLAYER1"]'));
        self::assertStringContainsString('/player-search-autocomplete/?format=co-puzzler', (string) $picker->attr('data-multiscan-picker-search-url-value'));

        // "Borrow it myself": needs nobody picked
        $browser->submit($crawler->filter('[data-testid="organization-collection-borrow-myself"]')->form());
        self::assertResponseRedirects('/en/collection/' . self::COLLECTION);
        self::assertSame(['player' => self::TEAM, 'name' => null], $this->holder());
        $browser->followRedirect();
        self::assertStringContainsString('borrowed from ' . OrganizationFixture::ORGANIZATION_RIVERBEND_NAME, (string) $browser->getResponse()->getContent());

        // Handed on to a typed #code (any case), then to somebody without an account
        $this->lendTo($browser, '#player1');
        self::assertSame(['player' => PlayerFixture::PLAYER_REGULAR, 'name' => null], $this->holder());
        $this->lendTo($browser, 'Wanda Withoutaccount');
        self::assertSame(['player' => null, 'name' => 'Wanda Withoutaccount'], $this->holder());
    }

    public function testBorrowingItMyselfNeverTakesThePuzzleFromWhoeverHasIt(): void
    {
        $browser = self::createClient();
        $this->database()->executeStatement('UPDATE collection SET organization_id = :org WHERE id = :id', ['org' => OrganizationFixture::ORGANIZATION_RIVERBEND, 'id' => self::COLLECTION]);

        // The holder of the collection is one of the team: they borrow from the club like anybody of it. Their window was
        // open while a teammate lent the puzzle out
        TestingLogin::asPlayer($browser, self::HOLDER);
        $openWindow = $browser->request('GET', self::LEND_URL)->filter('[data-testid="organization-collection-borrow-myself"]')->form();
        TestingLogin::asPlayer($browser, self::TEAM);
        $this->lendTo($browser, '#player1');

        TestingLogin::asPlayer($browser, self::HOLDER);
        $browser->submit($openWindow);
        self::assertSame(['player' => PlayerFixture::PLAYER_REGULAR, 'name' => null], $this->holder());
        self::assertStringContainsString(PlayerFixture::PLAYER_REGULAR_NAME . ' has this puzzle right now. Record its return first', $browser->followRedirect()->text());

        // The own #code typed into the picker is the same thing
        $this->lendTo($browser, '#player4');
        self::assertSame(['player' => PlayerFixture::PLAYER_REGULAR, 'name' => null], $this->holder());

        // The window says it is out: lending hands it on, borrowing is not offered
        $window = $browser->request('GET', self::LEND_URL);
        self::assertStringContainsString(PlayerFixture::PLAYER_REGULAR_NAME . ' has it now. Choose who gets it next.', $window->filter('[data-testid="organization-collection-out"]')->text());
        self::assertCount(0, $window->filter('[data-testid="organization-collection-borrow-myself"]'));

        // At home again: theirs
        $this->database()->executeStatement('DELETE FROM lent_puzzle WHERE organization_id = :org', ['org' => OrganizationFixture::ORGANIZATION_RIVERBEND]);
        $browser->submit($openWindow);
        self::assertSame(['player' => self::HOLDER, 'name' => null], $this->holder());
        self::assertStringContainsString('You have it now.', $browser->request('GET', self::LEND_URL)->filter('[data-testid="organization-collection-out"]')->text());
    }

    /**
     * With Turbo the page stays where it is (O24): the card's last row is drawn again and the message names both.
     */
    public function testALoanAndAReturnReplaceOnlyTheCardsLastRow(): void
    {
        $browser = $this->clubCollection();
        // Put there by somebody else: its card says so to whoever lends, before the loan and after it
        $this->database()->executeStatement('UPDATE collection_item SET added_by_id = :adder, added_by_someone_else = true WHERE collection_id = :list AND puzzle_id = :puzzle', ['adder' => PlayerFixture::PLAYER_ADMIN, 'list' => self::COLLECTION, 'puzzle' => self::PUZZLE]);
        TestingLogin::asPlayer($browser, self::TEAM);

        $stream = $this->submitInWindow($browser, ['borrowerCode' => 'Wanda Withoutaccount', 'notes' => 'Box is <taped>']);
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'text/vnd.turbo-stream.html; charset=UTF-8');
        self::assertSame(['library-collection-' . self::PUZZLE, 'organization-loan-' . self::PUZZLE, 'modal-frame', 'toast-container'], $stream->filter('turbo-stream')->each(static fn (Crawler $node): string => (string) $node->attr('target')));
        self::assertStringContainsString('Puzzle 9 is lent to Wanda Withoutaccount.', $stream->filter('[target="toast-container"]')->html());
        self::assertStringContainsString('Box is &lt;taped&gt;', $stream->html());
        $this->assertTheRowIsThePages($browser, $stream);
        self::assertSame('{"lent":"1","people":"wanda withoutaccount\\nbox is <taped>\\nadmin user\\n"}', $stream->filter('[action="set_data"]')->attr('values'));

        // Passed on: the window says who has it, and the latest note is the one that counts
        $window = $browser->request('GET', self::LEND_URL);
        self::assertStringContainsString('Wanda Withoutaccount has it now. Choose who gets it next.', $window->text());
        self::assertSame('Pass it on', trim($window->filter('[data-testid="organization-collection-lend-submit"]')->text()));
        // Whoever has it is not offered as the next one
        self::assertCount(0, $window->filter('option[value="Wanda Withoutaccount"]'));
        $this->submitInWindow($browser, ['borrowerCode' => '#player1']);
        self::assertSame(['player' => PlayerFixture::PLAYER_REGULAR, 'name' => null], $this->holder());

        $return = $browser->request('GET', self::LIST_URL)->filter('#organization-loan-' . self::PUZZLE . ' form')->form();
        $stream = $browser->submit($return, [], self::TURBO);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Puzzle 9 is back from ' . PlayerFixture::PLAYER_REGULAR_NAME . '.', $stream->filter('[target="toast-container"]')->html());
        $this->assertTheRowIsThePages($browser, $stream);
        self::assertSame('{"lent":"0","people":"admin user\\n"}', $stream->filter('[action="set_data"]')->attr('values'));

        // Somebody else was faster: nothing breaks, the row shows how things are
        $stream = $browser->submit($return, [], self::TURBO);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $stream->filter('[target="toast-container"] .floating-message.is-trouble'));
        self::assertCount(1, $stream->filter('[data-testid="organization-collection-lend"]'));

        // Without JavaScript the page answers, as before
        $this->lendTo($browser, 'Wanda Withoutaccount');
        self::assertStringContainsString('Puzzle 9 is lent to Wanda Withoutaccount.', $browser->followRedirect()->text());
        $browser->submit($browser->getCrawler()->filter('#organization-loan-' . self::PUZZLE . ' form')->form());
        self::assertResponseRedirects(self::LIST_URL);
        self::assertStringContainsString('Puzzle 9 is back from Wanda Withoutaccount.', $browser->followRedirect()->text());
    }

    public function testACodeNobodyHasIsSaidInTheOpenWindowWithEverythingKept(): void
    {
        $browser = $this->clubCollection();
        TestingLogin::asPlayer($browser, self::TEAM);

        $window = $this->submitInWindow($browser, ['borrowerCode' => '#nobody<9>', 'notes' => 'Until Friday']);
        self::assertResponseStatusCodeSame(422);
        self::assertCount(1, $window->filter('turbo-frame#modal-frame'));
        self::assertStringContainsString('No player has the code #nobody<9>.', $window->filter('[data-testid="organization-collection-borrower-error"]')->text());
        self::assertSame('#nobody<9>', $window->filter('select[name="lend_puzzle_form[borrowerCode]"] option[selected]')->attr('value'));
        self::assertSame('Until Friday', $window->filter('textarea[name="lend_puzzle_form[notes]"]')->text());
        self::assertFalse($this->database()->fetchOne('SELECT 1 FROM lent_puzzle WHERE organization_id = :org', ['org' => OrganizationFixture::ORGANIZATION_RIVERBEND]));

        // Without a frame there is no window to come back to
        $this->lendTo($browser, '#nobody');
        self::assertStringContainsString('No player has the code #nobody.', $browser->followRedirect()->text());
    }

    /**
     * The people the club has lent to come first (O24): the latest first, once each, without the viewer - nobody the
     * viewer blocked, a private player by code alone, and never a second time among the favourites.
     */
    public function testThePickerOffersWhoTheClubHasLentToBefore(): void
    {
        $browser = $this->clubCollection();
        TestingLogin::asPlayer($browser, self::HOLDER);

        foreach (['Wanda Withoutaccount', '#player1', '#player2', 'Olaf Withoutaccount', '#player1', '#player3'] as $minute => $borrower) {
            $this->lendTo($browser, $borrower);
            // The test clock stands still, the club's evening does not
            $this->database()->executeStatement(
                "UPDATE lent_puzzle_transfer SET transferred_at = transferred_at + CAST(:minutes AS interval) WHERE organization_id = :org AND transferred_at = (SELECT MIN(transferred_at) FROM lent_puzzle_transfer WHERE organization_id = :org)",
                ['minutes' => ($minute + 1) . ' minutes', 'org' => OrganizationFixture::ORGANIZATION_RIVERBEND],
            );
        }

        $this->database()->executeStatement('DELETE FROM lent_puzzle WHERE organization_id = :org', ['org' => OrganizationFixture::ORGANIZATION_RIVERBEND]);

        TestingLogin::asPlayer($browser, self::TEAM);
        self::assertSame('Jane Smith', $this->offered($browser, 'Lent to before')['#PLAYER2'] ?? null);
        $this->database()->executeStatement('DELETE FROM private_profile_viewer WHERE viewer_id = :viewer', ['viewer' => self::TEAM]);
        self::assertSame(
            // PLAYER2 is private and took the viewer off her list; PLAYER3 is the viewer, PLAYER1 their favourite as well
            ['#PLAYER1' => PlayerFixture::PLAYER_REGULAR_NAME, 'Olaf Withoutaccount' => 'Olaf Withoutaccount', '#PLAYER2' => '#PLAYER2', 'Wanda Withoutaccount' => 'Wanda Withoutaccount'],
            $this->offered($browser, 'Lent to before'),
        );
        self::assertArrayNotHasKey('#PLAYER1', $this->offered($browser, 'People you follow'));

        $this->database()->executeStatement(
            'INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at) VALUES (:id, :blocker, :blocked, ' . TestClock::SQL_NOW . ')',
            ['id' => Uuid::uuid7()->toString(), 'blocker' => self::TEAM, 'blocked' => PlayerFixture::PLAYER_REGULAR],
        );
        self::assertSame(['Olaf Withoutaccount', '#PLAYER2', 'Wanda Withoutaccount'], array_keys($this->offered($browser, 'Lent to before')));
    }

    public function testAPlayersOwnLendToThemselvesStaysRefused(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, self::HOLDER);
        $before = $this->database()->fetchOne('SELECT COUNT(*) FROM lent_puzzle');

        $form = $browser->request('GET', '/en/lend/' . self::PUZZLE)->filter('form[name="lend_puzzle_form"]')->form();
        $browser->submit($form, ['lend_puzzle_form[borrowerCode]' => '#player4']);

        self::assertSame($before, $this->database()->fetchOne('SELECT COUNT(*) FROM lent_puzzle'));
        self::assertFalse($this->database()->fetchOne(
            'SELECT 1 FROM lent_puzzle WHERE owner_player_id = :player AND current_holder_player_id = :player',
            ['player' => self::HOLDER],
        ));
    }

    /**
     * The window stays open while other people lend: it never takes a puzzle from somebody it did not show, nor lends one
     * again that came back - it is drawn again with how things are, everything typed kept.
     */
    public function testAWindowOpenWhileTheLoanChangedIsRefusedAndShowsWhoHasItNow(): void
    {
        $browser = $this->clubCollection();
        TestingLogin::asPlayer($browser, self::TEAM);
        $open = static fn (): Form => $browser->request('GET', self::LEND_URL)->filter('[data-testid="organization-collection-lend-submit"]')->form()->disableValidation();
        $send = static fn (Form $form): Crawler => $browser->submit($form, ['lend_puzzle_form[borrowerCode]' => 'Late Lender', 'lend_puzzle_form[notes]' => 'Two bags'], [...self::TURBO, 'HTTP_TURBO_FRAME' => 'modal-frame']);
        $refused = function (Crawler $window, string $button): void {
            self::assertResponseStatusCodeSame(422);
            self::assertStringContainsString('Somebody was faster', $window->text());
            self::assertSame($button, trim($window->filter('[data-testid="organization-collection-lend-submit"]')->text()));
            self::assertCount(1, $window->filter('option[value="Late Lender"][selected]'));
            self::assertSame('Two bags', $window->filter('textarea')->text());
        };

        // Lent meanwhile
        $stale = $open();
        $this->lendTo($browser, '#player1');
        $window = $send($stale);
        $refused($window, 'Pass it on');
        self::assertSame(['player' => PlayerFixture::PLAYER_REGULAR, 'name' => null], $this->holder());
        self::assertStringContainsString(PlayerFixture::PLAYER_REGULAR_NAME . ' has it now.', $window->filter('[data-testid="organization-collection-out"]')->text());

        // Passed on meanwhile - and back to the same person, which is another loan of theirs
        $stale = $open();
        $this->lendTo($browser, 'Wanda Withoutaccount');
        $refused($send($stale), 'Pass it on');
        self::assertSame(['player' => null, 'name' => 'Wanda Withoutaccount'], $this->holder());
        $this->lendTo($browser, '#player1');
        $refused($send($stale), 'Pass it on');
        self::assertSame(['player' => PlayerFixture::PLAYER_REGULAR, 'name' => null], $this->holder());

        // Returned meanwhile
        $stale = $open();
        $browser->submit($browser->request('GET', self::LIST_URL)->filter('#organization-loan-' . self::PUZZLE . ' form')->form());
        $window = $send($stale);
        $refused($window, 'Lend');
        self::assertSame(0, $this->database()->fetchOne('SELECT COUNT(*) FROM lent_puzzle WHERE organization_id = :org', ['org' => OrganizationFixture::ORGANIZATION_RIVERBEND]));

        // Chosen again in the window that says how it is
        $send($window->filter('[data-testid="organization-collection-lend-submit"]')->form()->disableValidation());
        self::assertResponseIsSuccessful();
        self::assertSame(['player' => null, 'name' => 'Late Lender'], $this->holder());
    }

    /**
     * A box with every puzzle in the collection is one card (docs/features/multi-box/README.md): it counts the club's loans
     * for the team, never the holder's own, and says nothing of them to anybody else.
     */
    public function testAFullBoxCountsTheClubsLoansForWhoeverLendsAlone(): void
    {
        $browser = $this->clubCollection();
        PuzzleBoxSeeding::box(self::getContainer()->get(MessageBusInterface::class), [self::PUZZLE, PuzzleFixture::PUZZLE_500_02]);
        TestingLogin::asPlayer($browser, self::TEAM);
        $lent = static fn (): Crawler => $browser->request('GET', self::LIST_URL)->filter('.collection-box [data-box-lent]');

        self::assertNotNull($lent()->attr('hidden'));
        $this->lendTo($browser, 'Wanda Withoutaccount');
        self::assertNull($lent()->attr('hidden'));
        self::assertStringContainsString('Lent out: 1', $lent()->text());

        // A librarian lends too (O23): the same count
        $this->database()->executeStatement(
            'INSERT INTO collection_librarian (id, collection_id, player_id, added_at) VALUES (:id, :collection, :player, :now)',
            ['id' => Uuid::uuid7()->toString(), 'collection' => self::COLLECTION, 'player' => PlayerFixture::PLAYER_PRIVATE, 'now' => TestClock::sqlParameter()],
        );
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_PRIVATE);
        self::assertStringContainsString('Lent out: 1', $lent()->text());

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        self::assertCount(0, $lent());
        self::assertCount(1, $browser->getCrawler()->filter('.collection-box'));
    }

    /**
     * From the ask to the loan on the request's own page (O25): answered once, the asker filled in, the page drawn again.
     */
    public function testAYesIsLentFromTheRequestsPageToWhoeverAsked(): void
    {
        $browser = $this->clubCollection();
        $asker = PlayerFixture::PLAYER_REGULAR;
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new AskToBorrowPuzzles(
            sendId: Uuid::uuid7()->toString(),
            askerId: $asker,
            puzzlesByOwner: [],
            puzzlesByOrganization: [OrganizationFixture::ORGANIZATION_RIVERBEND => [self::PUZZLE]],
            collections: [self::PUZZLE => self::COLLECTION],
        ));
        $requestId = $this->database()->fetchOne('SELECT id FROM borrow_request WHERE organization_id = :org', ['org' => OrganizationFixture::ORGANIZATION_RIVERBEND]);
        self::assertIsString($requestId);
        $itemId = $this->database()->fetchOne('SELECT id FROM borrow_request_item WHERE request_id = :id', ['id' => $requestId]);
        self::assertIsString($itemId);
        $page = '/en/borrow-requests/' . $requestId;
        $bellButton = static fn (): string => $browser->request('GET', '/en/notifications')->filter('.ntf-row a[href$="' . $page . '"][data-row-link-target]')->text();

        // Two of the team have the ask open; the bell offers to answer it
        TestingLogin::asPlayer($browser, self::HOLDER);
        self::assertSame('Answer', $bellButton());
        $secondForm = $browser->request('GET', $page)->filter('[data-testid="borrow-request-answer-form"]')->form();
        TestingLogin::asPlayer($browser, self::TEAM);
        $browser->submit($browser->request('GET', $page)->filter('[data-testid="borrow-request-answer-form"]')->form(), ['answers[' . $itemId . ']' => 'yes']);
        // Their own thanks are read, before the other one signs in in the same browser
        self::assertStringContainsString('Thanks - your answers were sent', $browser->followRedirect()->text());

        TestingLogin::asPlayer($browser, self::HOLDER);
        $browser->submit($secondForm, ['answers[' . $itemId . ']' => 'declined']);
        self::assertResponseRedirects($page);
        $crawler = $browser->followRedirect();
        self::assertStringContainsString('Nothing was saved', $crawler->text());
        self::assertStringNotContainsString('Thanks - your answers were sent', $crawler->text());
        self::assertStringContainsString('Answered by ' . PlayerFixture::PLAYER_WITH_FAVORITES_NAME, $crawler->filter('[data-testid="borrow-request-answered-by"]')->text());
        self::assertSame('Open', $bellButton());

        $crawler = $browser->request('GET', $page);
        self::assertStringContainsString('A yes opens a chat', $crawler->text());
        $lend = $crawler->filter('[data-testid="borrow-request-lend"]');
        self::assertSame('modal-frame', $lend->attr('data-turbo-frame'));
        $window = $browser->request('GET', (string) $lend->attr('href'));
        $picked = $window->filter('select[name="lend_puzzle_form[borrowerCode]"] option[selected]');
        self::assertSame(['#PLAYER1', PlayerFixture::PLAYER_REGULAR_NAME], [$picked->attr('value'), $picked->text()]);

        $form = $window->filter('[data-testid="organization-collection-lend-submit"]')->form();
        $form->disableValidation();
        $browser->submit($form, [], [...self::TURBO, 'HTTP_TURBO_FRAME' => 'modal-frame']);
        self::assertStringContainsString('<turbo-stream action="refresh"', (string) $browser->getResponse()->getContent());
        self::assertSame(['player' => $asker, 'name' => null], $this->holder());

        // Lent: nothing more to do here, and the team still reads who said yes
        $crawler = $browser->request('GET', $page);
        self::assertCount(0, $crawler->filter('[data-testid="borrow-request-lend"]'));
        self::assertStringNotContainsString('A yes opens a chat', $crawler->text());
        self::assertCount(1, $crawler->filter('[data-testid="borrow-request-answered-by"]'));
        self::assertSame('Lent', $crawler->filter('main .card .label-pill')->text());

        // The asker reads neither, and somebody else's request fills nothing in
        TestingLogin::asPlayer($browser, $asker);
        $crawler = $browser->request('GET', $page);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('[data-testid="borrow-request-answered-by"], [data-testid="borrow-request-lend"]'));
        self::assertSame('Borrowed', $crawler->filter('main .card .label-pill')->text());
        TestingLogin::asPlayer($browser, self::TEAM);
        self::assertCount(0, $browser->request('GET', self::LEND_URL . '?request=' . Uuid::uuid7()->toString())->filter('option[selected][value="#PLAYER1"]'));
    }

    private function clubCollection(): KernelBrowser
    {
        $browser = self::createClient();
        $this->database()->executeStatement('UPDATE collection SET organization_id = :org WHERE id = :id', ['org' => OrganizationFixture::ORGANIZATION_RIVERBEND, 'id' => self::COLLECTION]);

        return $browser;
    }

    /**
     * What Turbo sends from the open window.
     *
     * @param array<string, string> $fields
     */
    private function submitInWindow(KernelBrowser $browser, array $fields): Crawler
    {
        $form = $browser->request('GET', self::LEND_URL)->filter('[data-testid="organization-collection-lend-submit"]')->form();
        $form->disableValidation();
        $values = [];

        foreach ($fields as $name => $value) {
            $values["lend_puzzle_form[{$name}]"] = $value;
        }

        return $browser->submit($form, $values, [...self::TURBO, 'HTTP_TURBO_FRAME' => 'modal-frame']);
    }

    /**
     * The row a stream draws is the one the page draws for the same viewer - without the message.
     */
    private function assertTheRowIsThePages(KernelBrowser $browser, Crawler $stream): void
    {
        $row = '#organization-loan-' . self::PUZZLE;
        $plain = static fn (string $html): string => (string) preg_replace(['/\s*data-organization-loan-message-value="[^"]*"/', '/ value="[^"]*"/', '/\s+/'], ['', '', ' '], $html);

        $page = $browser->request('GET', self::LIST_URL);

        self::assertSame(
            $plain($page->filter($row)->outerHtml()),
            $plain($stream->filter($row)->outerHtml()),
        );

        // What the filters and the search read of the card, also of one that is not in the page
        $card = $page->filter('#library-collection-' . self::PUZZLE);
        self::assertSame(
            ['lent' => $card->attr('data-lent'), 'people' => $card->attr('data-people')],
            json_decode((string) $stream->filter('[action="set_data"]')->attr('values'), true),
        );
    }

    /**
     * @return array<string, string> value => label
     */
    private function offered(KernelBrowser $browser, string $group): array
    {
        $options = $browser->request('GET', self::LEND_URL)->filter('optgroup[label="' . $group . '"] option');
        $offered = [];

        foreach ($options->each(static fn (Crawler $option): array => [(string) $option->attr('value'), $option->text()]) as [$value, $label]) {
            $offered[$value] = $label;
        }

        return $offered;
    }

    private function lendTo(KernelBrowser $browser, string $borrower): void
    {
        // What is typed becomes an option in the browser only
        $form = $browser->request('GET', self::LEND_URL)->filter('[data-testid="organization-collection-lend-submit"]')->form();
        $form->disableValidation();
        $browser->submit($form, ['lend_puzzle_form[borrowerCode]' => $borrower]);
        self::assertResponseRedirects('/en/collection/' . self::COLLECTION);
    }

    /**
     * @return array{player: null|string, name: null|string}
     */
    private function holder(): array
    {
        $row = $this->database()->fetchAssociative(
            'SELECT current_holder_player_id AS player, current_holder_name AS name FROM lent_puzzle WHERE organization_id = :org AND puzzle_id = :puzzle',
            ['org' => OrganizationFixture::ORGANIZATION_RIVERBEND, 'puzzle' => self::PUZZLE],
        );
        self::assertIsArray($row);
        /** @var array{player: null|string, name: null|string} $row */

        return $row;
    }

    private function database(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
