<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Services\SecretPuzzleAccess;
use SpeedPuzzling\Web\Tests\DataFixtures\CollectionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OrganizationFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\PatTestHelper;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Librarians of an organization's collection (docs/features/collections/organization-collections.md O23): everything a
 * librarian does in their collection, and every write route refused to a librarian of ANOTHER collection of the same
 * organization and to one taken off since the page was opened. **A new write route of an organization's collection goes
 * into tryEverything().**
 *
 * Cast: ORGANIZATION_RIVERBEND with two collections - COLLECTION (held by the creator, the only one with PUZZLE_1000_04)
 * and OTHER_COLLECTION (held by the maintainer). LIBRARIAN and OTHER are on no team.
 */
final class CollectionLibrariansTest extends WebTestCase
{
    private const string ORGANIZATION = OrganizationFixture::ORGANIZATION_RIVERBEND;
    private const string COLLECTION = CollectionFixture::COLLECTION_STRIPE_TREFL;
    private const string OTHER_COLLECTION = CollectionFixture::COLLECTION_FAVORITES;
    private const string TEAM = PlayerFixture::PLAYER_WITH_FAVORITES;
    private const string HOLDER = PlayerFixture::PLAYER_WITH_STRIPE;
    private const string LIBRARIAN = PlayerFixture::PLAYER_REGULAR;
    private const string OTHER = PlayerFixture::PLAYER_ADMIN;
    private const string PUZZLE = PuzzleFixture::PUZZLE_1000_04;
    private const string NEW_PUZZLE = PuzzleFixture::PUZZLE_3000;

    /** In the order tryEverything() tries them */
    private const array ONLY_THE_TEAM = [
        'change who can see it' => false,
        'choose people' => false,
        'choose librarians' => false,
        'remove a librarian' => false,
        'answer a borrow request' => false,
        'show it to followers' => false,
        'let librarians answer requests' => false,
        'hand over' => false,
        'detach' => false,
        'delete' => false,
    ];

    protected function setUp(): void
    {
        parent::setUp();
        self::createClient();
        // Only for the team - what a librarian may open says the most then
        $this->database()->executeStatement(
            "UPDATE collection SET organization_id = :org, visibility = 'private' WHERE id IN (:a, :b)",
            ['org' => self::ORGANIZATION, 'a' => self::COLLECTION, 'b' => self::OTHER_COLLECTION],
        );
        // Each shows their own main collection to somebody: a page of theirs with a real token of the sharing routes
        foreach ([self::LIBRARIAN, self::OTHER, self::HOLDER] as $playerId) {
            $this->database()->insert('collection_viewer', ['id' => Uuid::uuid7()->toString(), 'owner_id' => $playerId, 'viewer_id' => self::TEAM, 'level' => 'see', 'added_at' => TestClock::sqlParameter()]);
        }
    }

    public function testALibrarianDoesEverythingInTheirCollection(): void
    {
        $browser = $this->browser();
        $this->makeLibrarian(self::LIBRARIAN, self::COLLECTION);
        $this->makeLibrarian(self::OTHER, self::OTHER_COLLECTION);
        $loanId = $this->lentOut();

        // They find it on their own library - the organization's, never its holder's
        TestingLogin::asPlayer($browser, self::LIBRARIAN);
        $library = $browser->request('GET', '/en/puzzle-library/' . self::LIBRARIAN)->filter('[data-testid="library-looked-after"]');
        self::assertCount(1, $library->filter('a[href="/en/collection/' . self::COLLECTION . '"]'));
        self::assertStringContainsString(OrganizationFixture::ORGANIZATION_RIVERBEND_NAME, $library->text());
        self::assertStringNotContainsString(self::OTHER_COLLECTION, $library->html());

        // Chosen to see it as well: listed once
        $this->database()->update('collection', ['visibility' => 'shared'], ['id' => self::COLLECTION]);
        $this->database()->insert('collection_viewer', ['id' => Uuid::uuid7()->toString(), 'owner_id' => self::HOLDER, 'collection_id' => self::COLLECTION, 'viewer_id' => self::LIBRARIAN, 'level' => 'see', 'added_at' => TestClock::sqlParameter()]);
        self::assertCount(1, $browser->request('GET', '/en/puzzle-library/' . self::LIBRARIAN)->filter('main a[href="/en/collection/' . self::COLLECTION . '"]'));
        $this->database()->update('collection', ['visibility' => 'private'], ['id' => self::COLLECTION]);

        // The page: a librarian's tools, no way to the organization's settings of the collection
        $page = $browser->request('GET', '/en/collection/' . self::COLLECTION);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $page->filter('[data-testid="organization-collection-librarian"]'));
        self::assertCount(1, $page->filter('[data-testid="organization-collection-edit"]'));
        self::assertCount(1, $page->filter('[data-testid="shared-collection-add"]'));
        self::assertCount(1, $page->filter('[data-testid="organization-collection-return"]'));
        self::assertCount(0, $page->filter('[data-testid="organization-collection-manage"], [data-testid="organization-collection-looked-after"]'));

        // The form: name, description and look - not who can see it
        $form = $browser->request('GET', '/en/edit-collection/' . self::COLLECTION);
        self::assertCount(0, $form->filter('[name="collection_form[visibility]"], [data-testid="collection-form-people"], [data-testid="collection-organization-link"]'));

        self::assertSame([
            'add' => true,
            'remove' => true,
            'lend' => true,
            'return' => true,
            'return on Lent out' => true,
            'undo a return' => true,
            'edit' => true,
            'API add' => true,
            'API remove' => true,
            ...self::ONLY_THE_TEAM,
        ], $this->tryEverything($browser, self::LIBRARIAN, $this->tokens($browser, self::COLLECTION), $loanId));

        // At home again: they are the first to lend it - and may take it home themselves
        $this->lend($browser, self::COLLECTION, self::PUZZLE, 'Numbat Borrower', '');
        self::assertSame(['Numbat Borrower'], $this->database()->fetchFirstColumn('SELECT current_holder_name FROM lent_puzzle WHERE organization_id = :id', ['id' => self::ORGANIZATION]));
        $browser->submit($this->card($browser, self::PUZZLE)->filter('[data-testid="organization-collection-return"]')->form());
        $browser->submit($browser->request('GET', '/en/collection/' . self::COLLECTION . '/lend/' . self::PUZZLE)->filter('[data-testid="organization-collection-borrow-myself"]')->form());
        self::assertSame([self::LIBRARIAN], $this->database()->fetchFirstColumn('SELECT current_holder_player_id FROM lent_puzzle WHERE organization_id = :id', ['id' => self::ORGANIZATION]));
    }

    /**
     * The address names an entry of the list: only one of this very collection, and only for the team
     */
    public function testAnEntryIsRemovedOnlyFromItsOwnCollectionAndOnlyByTheTeam(): void
    {
        $browser = $this->browser();
        $mine = $this->makeLibrarian(self::LIBRARIAN, self::COLLECTION);
        $elsewhere = $this->makeLibrarian(self::OTHER, self::OTHER_COLLECTION);
        $entries = fn (): array => $this->database()->fetchFirstColumn('SELECT id FROM collection_librarian WHERE id IN (:a, :b) ORDER BY id', ['a' => $mine, 'b' => $elsewhere]);
        $both = $entries();
        self::assertCount(2, $both);
        $remove = static function (string $entry, string $token) use ($browser): int {
            $browser->request('POST', '/en/collection/' . self::COLLECTION . '/librarians/' . $entry . '/remove', ['_token' => $token]);

            return $browser->getResponse()->getStatusCode();
        };

        // A librarian holding a real token: not by the entry, not even their own - they have "stop"
        TestingLogin::asPlayer($browser, self::LIBRARIAN);
        $token = $this->tokens($browser, self::COLLECTION)['organization'];
        self::assertSame(404, $remove($mine, $token));
        self::assertSame($both, $entries());

        // The team: an entry of the organization's other collection, a player's id, no id at all, a wrong token
        $browser->restart();
        TestingLogin::asPlayer($browser, self::TEAM);
        $page = '/en/collection/' . self::COLLECTION . '/organization';
        $token = $this->tokens($browser, self::COLLECTION, $page)['organization'];
        foreach ([$elsewhere, self::LIBRARIAN, 'nobody'] as $entry) {
            self::assertSame(404, $remove($entry, $token), $entry);
        }
        self::assertSame(403, $remove($mine, 'wrong'));
        // They look after it as the team - there is nothing of theirs to stop
        $browser->request('POST', '/en/collection/' . self::COLLECTION . '/librarians/stop', ['_token' => $token]);
        self::assertResponseStatusCodeSame(404);
        self::assertSame($both, $entries());

        self::assertSame(302, $remove($mine, $token));
        self::assertSame([$elsewhere], $entries());
        self::assertSame(404, $remove($mine, $token), 'Gone already');
    }

    /**
     * The control of every "refused" here: the same requests by the holder, who is on the team, do change something
     */
    public function testTheTeamDoesAllOfIt(): void
    {
        $browser = $this->browser();
        $loanId = $this->lentOut();
        TestingLogin::asPlayer($browser, self::HOLDER);

        self::assertSame(
            array_fill_keys(['add', 'remove', 'lend', 'return', 'return on Lent out', 'undo a return', 'edit', 'API add', 'API remove', ...array_keys(self::ONLY_THE_TEAM)], true),
            $this->tryEverything($browser, self::HOLDER, $this->tokens($browser, self::COLLECTION, '/en/collection/' . self::COLLECTION . '/organization'), $loanId),
        );
    }

    public function testALibrarianOfAnotherCollectionAndAFormerOneAreRefusedEverywhere(): void
    {
        $browser = $this->browser();
        $this->makeLibrarian(self::OTHER, self::OTHER_COLLECTION);
        $formerId = $this->makeLibrarian(self::LIBRARIAN, self::COLLECTION);
        $loanId = $this->lentOut();
        $nothing = array_fill_keys(['add', 'remove', 'lend', 'return', 'return on Lent out', 'undo a return', 'edit', 'API add', 'API remove', ...array_keys(self::ONLY_THE_TEAM)], false);

        TestingLogin::asPlayer($browser, self::OTHER);
        $tokens = $this->tokens($browser, self::OTHER_COLLECTION);
        self::assertSame($nothing, $this->tryEverything($browser, self::OTHER, $tokens, $loanId), 'A librarian of another collection got in.');
        self::assertFalse($this->opens($browser));
        // "Stop looking after it" of somebody who does not: the answer would name the collection
        $browser->request('POST', '/en/collection/' . self::COLLECTION . '/librarians/stop', ['_token' => $tokens['organization']]);
        self::assertResponseStatusCodeSame(404);

        // The page was open when the team took them off
        $browser->restart();
        TestingLogin::asPlayer($browser, self::LIBRARIAN);
        $tokens = $this->tokens($browser, self::COLLECTION);
        $this->database()->delete('collection_librarian', ['id' => $formerId]);
        self::assertSame($nothing, $this->tryEverything($browser, self::LIBRARIAN, $tokens, $loanId), 'A former librarian still got in.');
        self::assertFalse($this->opens($browser));
        self::assertStringNotContainsString(self::COLLECTION, (string) $browser->request('GET', '/en/puzzle-library/' . self::LIBRARIAN)->html());
    }

    public function testTheTeamChoosesLibrariansAndALibrarianMayStop(): void
    {
        $browser = $this->browser();
        // The creator: the private player lets the maintainer see her
        TestingLogin::asPlayer($browser, self::HOLDER);

        $line = $browser->request('GET', '/en/collection/' . self::COLLECTION)->filter('[data-testid="organization-collection-looked-after"]');
        self::assertStringContainsString('Looked after by the team', $line->text());
        self::assertSame('/en/collection/' . self::COLLECTION . '/organization#librarians', $line->filter('a')->attr('href'));

        // Somebody private to the team member, a player without anything special and somebody on the team already
        $form = $browser->request('GET', '/en/collection/' . self::COLLECTION . '/organization')->filter('[data-testid="organization-collection-librarians-add"]')->form();
        $browser->submit($form, ['share_collection_form[players]' => implode(',', [PlayerFixture::PLAYER_PRIVATE, self::LIBRARIAN, self::TEAM])]);
        self::assertResponseRedirects('/en/collection/' . self::COLLECTION . '/organization');
        $page = $browser->followRedirect();
        self::assertStringContainsString(PlayerFixture::PLAYER_WITH_FAVORITES_NAME . ' is on the team already and looks after every collection.', $page->text());
        // Somebody private to the team member is their code, here too
        self::assertStringContainsString('Added: #PLAYER2, ' . PlayerFixture::PLAYER_REGULAR_NAME . '.', $page->text());
        self::assertStringContainsString('Its 2 librarians stop looking after it.', (string) $page->filter('[data-testid="organization-collection-detach"]')->closest('form')?->attr('data-turbo-confirm'));
        self::assertEqualsCanonicalizing([PlayerFixture::PLAYER_PRIVATE, self::LIBRARIAN], $this->librarians());

        $list = $page->filter('[data-testid="organization-collection-librarians"]');
        self::assertStringContainsString(PlayerFixture::PLAYER_REGULAR_NAME, $list->text());
        self::assertSame(['/en/puzzler-card/' . self::LIBRARIAN], $list->filter('a[data-player-card]')->extract(['data-player-card']), 'A name opens the player card.');
        // Private: a row to remove, never the name or a way to the profile
        self::assertStringNotContainsString('Jane Smith', $list->html());
        self::assertStringNotContainsString(PlayerFixture::PLAYER_PRIVATE, $list->html());

        $browser->submit($list->filter('form[action$="/librarians/' . $this->entryOf(PlayerFixture::PLAYER_PRIVATE) . '/remove"]')->form());
        self::assertSame([self::LIBRARIAN], $this->librarians());

        // One of the team sees how many; the librarian stops on their own
        self::assertStringContainsString('and 1 librarian', $browser->request('GET', '/en/collection/' . self::COLLECTION)->filter('[data-testid="organization-collection-looked-after"]')->text());
        $browser->restart();
        TestingLogin::asPlayer($browser, self::LIBRARIAN);
        $browser->submit($browser->request('GET', '/en/collection/' . self::COLLECTION)->filter('form[data-testid="organization-collection-librarian"]')->form());
        self::assertResponseRedirects('/en/puzzle-library/' . self::LIBRARIAN);
        self::assertSame([], $this->librarians());
    }

    /**
     * A loan is the organization's and names only the puzzle. A librarian acts on it, and reads who has it, only when the
     * puzzle can have gone out of nothing but their collections
     */
    public function testALoanOfAnotherCollectionIsOnlyLentOut(): void
    {
        $browser = $this->browser();
        $this->makeLibrarian(self::LIBRARIAN, self::COLLECTION);
        $loanId = $this->lentOut(self::NEW_PUZZLE);
        $this->put(self::NEW_PUZZLE, self::OTHER_COLLECTION, '-3 days');
        $this->remove(self::NEW_PUZZLE);

        // They put it on their own list while the other collection's is out: its loan does not come along
        TestingLogin::asPlayer($browser, self::LIBRARIAN);
        $tokens = $this->tokens($browser, self::COLLECTION);
        $browser->request('POST', '/en/collection/' . self::COLLECTION . '/add-puzzles', ['_token' => $tokens['shared'], 'puzzleId' => self::NEW_PUZZLE]);
        self::assertTrue($this->holds(self::NEW_PUZZLE));
        $this->assertOnlyLentOut($browser, $loanId, $tokens);

        // In both all along: nobody can tell whose box went out
        $this->remove(self::NEW_PUZZLE);
        $this->put(self::NEW_PUZZLE, self::COLLECTION, '-3 days');
        $this->assertOnlyLentOut($browser, $loanId, $tokens);

        // The other collection got one after this one went out: still their loan
        $this->remove(self::NEW_PUZZLE, self::OTHER_COLLECTION);
        $this->put(self::NEW_PUZZLE, self::OTHER_COLLECTION, '+1 minute');
        self::assertStringContainsString('Lent to Wombat Borrower', $this->card($browser)->text());

        // And whoever looks after both collections has every loan of theirs
        $this->database()->update('collection_item', ['added_at' => TestClock::now()->modify('-3 days')->format('Y-m-d H:i:s')], ['collection_id' => self::OTHER_COLLECTION, 'puzzle_id' => self::NEW_PUZZLE]);
        self::assertStringNotContainsString('Wombat Borrower', $this->card($browser)->text());
        $this->makeLibrarian(self::LIBRARIAN, self::OTHER_COLLECTION);
        self::assertStringContainsString('Lent to Wombat Borrower', $this->card($browser)->text());
        $browser->submit($this->card($browser)->filter('form[action*="/returned/"]')->form());
        self::assertFalse($this->isOut($loanId));
    }

    /**
     * Since a loan says which collection it went out of: a puzzle on two shelves is whose page it was lent from
     */
    public function testALoanBelongsToTheCollectionItWasLentFrom(): void
    {
        $browser = $this->browser();
        $this->makeLibrarian(self::LIBRARIAN, self::COLLECTION);
        $this->put(self::PUZZLE, self::OTHER_COLLECTION, '-3 days');
        $loan = fn (): array|false => $this->database()->fetchAssociative('SELECT collection_id, current_holder_name FROM lent_puzzle WHERE organization_id = :id', ['id' => self::ORGANIZATION]);
        TestingLogin::asPlayer($browser, self::LIBRARIAN);

        // Lent by the librarian: they read who has it, hand it on and take it back
        $this->lend($browser, self::COLLECTION, self::PUZZLE, 'Numbat Borrower', '');
        self::assertSame(['collection_id' => self::COLLECTION, 'current_holder_name' => 'Numbat Borrower'], $loan());
        self::assertStringContainsString('Lent to Numbat Borrower', $this->card($browser, self::PUZZLE)->text());

        // Its note would go with the return: then it asks (docs/features/undo.md)
        $asks = fn (): null|string => $this->card($browser, self::PUZZLE)->filter('form:has([data-testid="organization-collection-return"])')->attr('data-turbo-confirm');
        self::assertNull($asks());
        $this->database()->executeStatement("UPDATE lent_puzzle SET notes = 'Bring the poster too' WHERE organization_id = :id", ['id' => self::ORGANIZATION]);
        self::assertSame('Mark 1 puzzle as returned? The note about this loan is deleted. This can\'t be undone.', $asks());

        $this->lend($browser, self::COLLECTION, self::PUZZLE, 'Quokka Borrower', '');
        self::assertSame(['collection_id' => self::COLLECTION, 'current_holder_name' => 'Quokka Borrower'], $loan());

        // Taken off the collection while it is out: still theirs to take back, below the list
        $this->remove(self::PUZZLE);
        $offTheList = $browser->request('GET', '/en/collection/' . self::COLLECTION)->filter('[data-testid="organization-collection-off-the-list"]');
        self::assertStringContainsString('Lent to Quokka Borrower', $offTheList->text());
        $browser->submit($offTheList->filter('[data-testid="organization-collection-return"]')->form());
        self::assertFalse($loan());
        self::assertCount(0, $browser->request('GET', '/en/collection/' . self::COLLECTION)->filter('[data-testid="organization-collection-off-the-list"]'));

        // Lent by the team from the other collection: only "lent out" here, taken off that one it shows there alone
        $this->put(self::PUZZLE, self::COLLECTION, '-3 days');
        $browser->restart();
        TestingLogin::asPlayer($browser, self::TEAM);
        $this->lend($browser, self::OTHER_COLLECTION, self::PUZZLE, 'Wombat Borrower', '');
        self::assertSame(['collection_id' => self::OTHER_COLLECTION, 'current_holder_name' => 'Wombat Borrower'], $loan());
        $this->remove(self::PUZZLE, self::OTHER_COLLECTION);
        self::assertStringContainsString('Lent to Wombat Borrower', $browser->request('GET', '/en/collection/' . self::OTHER_COLLECTION)->filter('[data-testid="organization-collection-off-the-list"]')->text());

        $browser->restart();
        TestingLogin::asPlayer($browser, self::LIBRARIAN);
        self::assertStringNotContainsString('Wombat Borrower', $this->card($browser, self::PUZZLE)->text());
        self::assertCount(0, $browser->request('GET', '/en/collection/' . self::COLLECTION)->filter('[data-testid="organization-collection-off-the-list"]'));

        // The team lends it on from this collection: from now on it is this one's
        $browser->restart();
        TestingLogin::asPlayer($browser, self::TEAM);
        $this->lend($browser, self::COLLECTION, self::PUZZLE, 'Bilby Borrower', '');
        self::assertSame(['collection_id' => self::COLLECTION, 'current_holder_name' => 'Bilby Borrower'], $loan());
        $browser->restart();
        TestingLogin::asPlayer($browser, self::LIBRARIAN);
        self::assertStringContainsString('Lent to Bilby Borrower', $this->card($browser, self::PUZZLE)->text());
    }

    /**
     * The answer to a loan and a return draws the card again: a librarian gets no more from it than from the page
     */
    public function testTheAnswersTellALibrarianNoMoreThanThePage(): void
    {
        $browser = $this->browser();
        $this->makeLibrarian(self::LIBRARIAN, self::COLLECTION);
        $turbo = ['HTTP_ACCEPT' => 'text/vnd.turbo-stream.html, text/html', 'HTTP_TURBO_FRAME' => 'modal-frame'];
        TestingLogin::asPlayer($browser, self::LIBRARIAN);

        $form = $browser->request('GET', '/en/collection/' . self::COLLECTION . '/lend/' . self::PUZZLE)->filter('form[name="lend_puzzle_form"]')->form();
        $form->disableValidation();
        $stream = $browser->submit($form, ['lend_puzzle_form[borrowerCode]' => 'Numbat Borrower', 'lend_puzzle_form[notes]' => 'Two bags'], $turbo);
        self::assertStringContainsString('Numbat Borrower', $stream->filter('#organization-loan-' . self::PUZZLE)->text());
        self::assertSame('Two bags', $stream->filter('[data-testid="organization-collection-loan-note"]')->text());
        self::assertSame('Two bags', $this->card($browser, self::PUZZLE)->filter('[data-testid="organization-collection-loan-note"]')->text());

        // Passed on to somebody private to them: the #code they picked is all they read - and the note may name her
        $form = $browser->request('GET', '/en/collection/' . self::COLLECTION . '/lend/' . self::PUZZLE)->filter('form[name="lend_puzzle_form"]')->form();
        $form->disableValidation();
        $stream = $browser->submit($form, ['lend_puzzle_form[borrowerCode]' => '#PLAYER2', 'lend_puzzle_form[notes]' => 'For Jane Smith'], $turbo);
        self::assertSame('Puzzle 9 is lent to #PLAYER2.', $stream->filter('#organization-loan-' . self::PUZZLE)->attr('data-organization-loan-message-value'));
        self::assertStringNotContainsString('Jane', $stream->html());
        self::assertStringNotContainsString('Jane', $this->card($browser, self::PUZZLE)->html());

        $stream = $browser->submit($this->card($browser, self::PUZZLE)->filter('[data-testid="organization-collection-return"]')->form(), [], $turbo);
        self::assertSame('Puzzle 9 is back.', $stream->filter('#organization-loan-' . self::PUZZLE)->attr('data-organization-loan-message-value'));
        self::assertCount(1, $stream->filter('[data-testid="organization-collection-lend"]'));

        // Taken off while it is out: the row below the list goes with the return, its place stays for the next one
        $this->lend($browser, self::COLLECTION, self::PUZZLE, 'Quokka Borrower', '');
        $this->remove(self::PUZZLE);
        $return = $browser->request('GET', '/en/collection/' . self::COLLECTION)->filter('#organization-collection-off-the-list [data-testid="organization-collection-return"]')->form();
        $stream = $browser->submit($return, [], $turbo);
        self::assertSame(['organization-collection-off-the-list', 'toast-container'], $stream->filter('turbo-stream')->each(static fn (Crawler $node): string => (string) $node->attr('target')));
        self::assertSame('Puzzle 9 is back from Quokka Borrower.', $stream->filter('#organization-collection-off-the-list')->attr('data-organization-loan-message-value'));
        self::assertCount(0, $stream->filter('[data-testid="organization-collection-off-the-list"]'));
    }

    /**
     * "Lent to before" is the club's history. A librarian reads only the part that went out of their collection
     */
    public function testALibrarianIsNotOfferedWhomTheRestOfTheClubLendsTo(): void
    {
        $browser = $this->browser();
        $this->makeLibrarian(self::LIBRARIAN, self::COLLECTION);
        $this->put(self::PUZZLE, self::OTHER_COLLECTION, '-3 days');
        $this->put(PuzzleFixture::PUZZLE_500_01, self::COLLECTION, '-3 days');

        // From before a hand-over said its collection, of a puzzle only this one has: the team's to know, not guessed at
        $this->database()->insert('lent_puzzle_transfer', ['id' => Uuid::uuid7()->toString(), 'to_player_name' => 'Emu Borrower', 'transferred_at' => TestClock::now()->modify('-1 day')->format('Y-m-d H:i:s'), 'transfer_type' => 'initial_lend', 'puzzle_id' => PuzzleFixture::PUZZLE_500_01, 'organization_id' => self::ORGANIZATION]);

        // Lent from the other collection, then handed on from this one
        TestingLogin::asPlayer($browser, self::TEAM);
        $this->lend($browser, self::OTHER_COLLECTION, self::PUZZLE, 'Wombat Borrower', '');
        $this->lend($browser, self::COLLECTION, self::PUZZLE, 'Numbat Borrower', '');
        $browser->submit($this->card($browser, self::PUZZLE)->filter('[data-testid="organization-collection-return"]')->form());

        // Lent from the other one and back, and the puzzle has moved here since
        $this->put(self::NEW_PUZZLE, self::OTHER_COLLECTION, '-3 days');
        $this->lend($browser, self::OTHER_COLLECTION, self::NEW_PUZZLE, 'Quokka Borrower', '');
        $this->remove(self::NEW_PUZZLE, self::OTHER_COLLECTION);
        $browser->submit($browser->request('GET', '/en/collection/' . self::OTHER_COLLECTION)->filter('#organization-collection-off-the-list [data-testid="organization-collection-return"]')->form());
        $this->put(self::NEW_PUZZLE, self::COLLECTION, '-9 days');

        // Theirs, but private to the librarian
        $this->lend($browser, self::COLLECTION, self::NEW_PUZZLE, '#PLAYER2', '');

        self::assertSame(
            [[self::OTHER_COLLECTION, 'initial_lend'], [self::COLLECTION, 'pass'], [self::COLLECTION, 'return'], [self::OTHER_COLLECTION, 'initial_lend'], [self::OTHER_COLLECTION, 'return'], [self::COLLECTION, 'initial_lend']],
            $this->database()->fetchAllNumeric('SELECT collection_id, transfer_type FROM lent_puzzle_transfer WHERE organization_id = :id AND collection_id IS NOT NULL ORDER BY id', ['id' => self::ORGANIZATION]),
        );

        $offered = function (string $playerId) use ($browser): array {
            $browser->restart();
            TestingLogin::asPlayer($browser, $playerId);

            return $browser->request('GET', '/en/collection/' . self::COLLECTION . '/lend/' . self::PUZZLE)->filter('optgroup[label="Lent to before"] option')->each(static fn (Crawler $option): string => $option->text());
        };

        self::assertSame(['Numbat Borrower'], $offered(self::LIBRARIAN));
        self::assertCount(5, $offered(self::TEAM));

        // Without the collection the history stays - for the team
        $this->database()->update('lent_puzzle_transfer', ['collection_id' => null], ['collection_id' => self::COLLECTION]);
        self::assertSame([], $offered(self::LIBRARIAN));
        self::assertCount(5, $offered(self::TEAM));
    }

    /**
     * A loan from before it said its collection, of a puzzle on no shelf of the organization by now: no card anywhere, so the
     * team records its return below the list of any collection. A librarian is not told of it - nobody knows whose it was.
     */
    public function testAnOldLoanOnNoShelfIsRecordedByTheTeam(): void
    {
        $browser = $this->browser();
        $this->makeLibrarian(self::LIBRARIAN, self::COLLECTION);
        $loanId = $this->lentOut();
        $this->database()->update('lent_puzzle', ['collection_id' => null, 'current_holder_name' => 'Emu Borrower', 'current_holder_player_id' => null], ['id' => $loanId]);
        $offTheList = function (string $playerId, string $collectionId) use ($browser): Crawler {
            $browser->restart();
            TestingLogin::asPlayer($browser, $playerId);

            return $browser->request('GET', '/en/collection/' . $collectionId)->filter('[data-testid="organization-collection-off-the-list"]');
        };

        // On a shelf of the organization it has its card there
        self::assertCount(0, $offTheList(self::TEAM, self::OTHER_COLLECTION));

        $this->remove(self::PUZZLE);
        self::assertCount(0, $offTheList(self::LIBRARIAN, self::COLLECTION));
        self::assertStringContainsString('Lent to Emu Borrower', $offTheList(self::TEAM, self::OTHER_COLLECTION)->text());
        $row = $offTheList(self::TEAM, self::COLLECTION);
        self::assertStringContainsString('Lent to Emu Borrower', $row->text());
        $browser->submit($row->filter('[data-testid="organization-collection-return"]')->form());
        self::assertFalse($this->isOut($loanId));
    }

    /**
     * A competition took a lent puzzle for a secret one: whoever is not its organiser reads no name, also not in the answer to
     * the return - which is recorded all the same.
     */
    public function testAPuzzleMadeSecretWhileOutComesBackUnnamed(): void
    {
        $browser = $this->browser();
        $this->makeLibrarian(self::LIBRARIAN, self::COLLECTION);
        $secret = PuzzleFixture::PUZZLE_UNAPPROVED;
        $this->put($secret);
        $loanId = $this->lentOut($secret);
        $this->database()->update('lent_puzzle', ['collection_id' => self::COLLECTION], ['id' => $loanId]);
        $this->remove($secret);
        $name = $this->database()->fetchOne('SELECT name FROM puzzle WHERE id = :id', ['id' => $secret]);
        self::assertIsString($name);
        $row = static fn (): Crawler => $browser->request('GET', '/en/collection/' . self::COLLECTION)->filter('[data-testid="organization-collection-off-the-list"]');

        TestingLogin::asPlayer($browser, self::LIBRARIAN);
        self::assertStringContainsString($name, $row()->text());

        $this->database()->update('puzzle', ['hide_until' => TestClock::now()->modify('+3 days')->format('Y-m-d H:i:s'), 'added_by_user_id' => null], ['id' => $secret]);
        self::assertTrue(self::getContainer()->get(SecretPuzzleAccess::class)->isHiddenFromPlayer($secret, self::LIBRARIAN));

        foreach ([self::TEAM, self::LIBRARIAN] as $who) {
            $browser->restart();
            TestingLogin::asPlayer($browser, $who);
            self::assertStringContainsString('Secret puzzle', $row()->text(), $who);
            self::assertStringNotContainsString($name, $row()->html(), $who);
            self::assertStringNotContainsString($secret, $row()->html(), $who);
        }

        $browser->submit($row()->filter('[data-testid="organization-collection-return"]')->form(), [], ['HTTP_ACCEPT' => 'text/vnd.turbo-stream.html, text/html']);
        self::assertResponseRedirects();
        self::assertStringNotContainsString($name, $browser->followRedirect()->filter('body')->html());
        self::assertFalse($this->isOut($loanId));
    }

    /**
     * Private to the librarian: unnamed below the list as on the cards - and nobody else reads that list at all
     */
    public function testWhatWasTakenOffWhileOutIsForTheTeamAndItsLibrarianOnly(): void
    {
        $browser = $this->browser();
        $this->makeLibrarian(self::LIBRARIAN, self::COLLECTION);
        $this->database()->update('collection', ['visibility' => 'public'], ['id' => self::COLLECTION]);
        $this->database()->update('lent_puzzle', ['collection_id' => self::COLLECTION, 'current_holder_name' => null, 'current_holder_player_id' => PlayerFixture::PLAYER_PRIVATE], ['id' => $this->lentOut()]);
        $this->remove(self::PUZZLE);

        foreach ([self::TEAM => 'Lent to Jane Smith', self::LIBRARIAN => 'Lent out', self::OTHER => null] as $who => $says) {
            $browser->restart();
            TestingLogin::asPlayer($browser, $who);
            $page = $browser->request('GET', '/en/collection/' . self::COLLECTION);
            $list = $page->filter('[data-testid="organization-collection-off-the-list"]');
            self::assertCount($says === null ? 0 : 1, $list, $who);
            self::assertStringContainsString($says ?? '', $list->count() > 0 ? $list->text() : '');
            self::assertSame($who === self::TEAM, str_contains($page->filter('main')->html(), 'Jane Smith'), $who);
        }
    }

    /**
     * A borrower private to the librarian, or with a block between the two, has no name there - the return is recorded all
     * the same. The team lent it: it reads the name.
     */
    public function testABorrowerPrivateToALibrarianIsNotNamed(): void
    {
        $browser = $this->browser();
        $this->makeLibrarian(self::LIBRARIAN, self::COLLECTION);
        $loanId = $this->lentOut();
        $this->database()->update('lent_puzzle', ['current_holder_name' => null, 'current_holder_player_id' => PlayerFixture::PLAYER_PRIVATE], ['id' => $loanId]);

        TestingLogin::asPlayer($browser, self::TEAM);
        self::assertStringContainsString('Lent to Jane Smith', $this->card($browser, self::PUZZLE)->text());

        $browser->restart();
        TestingLogin::asPlayer($browser, self::LIBRARIAN);
        $window = '/en/collection/' . self::COLLECTION . '/lend/' . self::PUZZLE;

        foreach ([$this->card($browser, self::PUZZLE), $browser->request('GET', $window)->filter('turbo-frame#modal-frame')] as $shown) {
            self::assertStringContainsStringIgnoringCase('lent out', $shown->text());
            self::assertStringNotContainsString('Jane Smith', $shown->html());
            self::assertStringNotContainsString(PlayerFixture::PLAYER_PRIVATE, $shown->html());
        }

        $this->lend($browser, self::COLLECTION, self::PUZZLE, '#player1', '');
        self::assertStringNotContainsString('Jane Smith', $browser->followRedirect()->filter('main')->text());
        self::assertTrue($this->isOut($loanId));

        // A public one they have a block with
        $this->database()->update('lent_puzzle', ['current_holder_player_id' => self::OTHER], ['id' => $loanId]);
        self::assertStringContainsString('Lent to ', $this->card($browser, self::PUZZLE)->text());
        $this->database()->insert('user_block', ['id' => Uuid::uuid7()->toString(), 'blocker_id' => self::OTHER, 'blocked_id' => self::LIBRARIAN, 'blocked_at' => TestClock::sqlParameter(), 'source' => 'self']);
        $card = $this->card($browser, self::PUZZLE);
        self::assertStringNotContainsString('Lent to ', $card->text());
        $browser->submit($card->filter('[data-testid="organization-collection-return"]')->form());
        self::assertFalse($this->isOut($loanId));
    }

    /**
     * The holder's own field on a puzzle keeps it on the list - said in the organization's name to everybody outside its team
     */
    public function testARefusedRemovalNamesTheOrganizationNotTheHolder(): void
    {
        $browser = $this->browser();
        $this->makeLibrarian(self::LIBRARIAN, self::COLLECTION);
        $this->database()->update('collection_item', ['custom_values' => '{"' . Uuid::uuid7()->toString() . '": "Shelf 3"}'], ['collection_id' => self::COLLECTION, 'puzzle_id' => self::PUZZLE]);

        foreach ([self::LIBRARIAN => 'Only the team of ' . OrganizationFixture::ORGANIZATION_RIVERBEND_NAME . ' can remove', self::TEAM => 'Only ' . PlayerFixture::PLAYER_WITH_STRIPE_NAME . ' can remove'] as $who => $says) {
            $browser->restart();
            TestingLogin::asPlayer($browser, $who);
            $browser->submit($this->card($browser, self::PUZZLE)->filter('form[action$="/remove"]')->form());
            $text = $browser->followRedirect()->filter('main')->text();
            self::assertStringContainsString($says, $text);
            self::assertTrue($this->holds(self::PUZZLE));
        }
    }

    /**
     * API v1 answers an add with the item: the "solves" of it are its owner's - of an organization's collection nobody's
     */
    public function testTheApiTellsNobodyTheHoldersSolves(): void
    {
        $browser = $this->browser();
        $this->makeLibrarian(self::LIBRARIAN, self::COLLECTION);

        // The control: on their own collection the owner reads their own solves
        foreach ([self::LIBRARIAN => false, self::TEAM => false, self::HOLDER => true] as $who => $readsSolves) {
            $this->remove(self::NEW_PUZZLE);

            // Added, and once more: a puzzle on the list already is answered the same way
            foreach (['added', 'on it already'] as $time) {
                $browser->request(
                    'POST',
                    '/api/v1/me/collections/' . self::COLLECTION . '/items',
                    server: ['HTTP_AUTHORIZATION' => 'Token ' . PatTestHelper::createToken($browser, $who), 'CONTENT_TYPE' => 'application/json'],
                    content: json_encode(['puzzle_id' => self::NEW_PUZZLE], JSON_THROW_ON_ERROR),
                );
                self::assertResponseIsSuccessful();
                $item = json_decode((string) $browser->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
                self::assertIsArray($item);
                self::assertSame(self::NEW_PUZZLE, $item['puzzle_id']);
                self::assertSame($readsSolves, isset($item['solves']), "{$who}, {$time}");
            }
        }
    }

    /**
     * @param array{organization: string, shared: string, edit: string, sharing: string} $tokens
     */
    private function assertOnlyLentOut(KernelBrowser $browser, string $loanId, array $tokens): void
    {
        $card = $this->card($browser);
        self::assertStringContainsStringIgnoringCase('lent out', $card->text());
        self::assertStringNotContainsString('Wombat Borrower', $card->text());
        // Not since when and not the note either - only who takes care of it
        self::assertSame('Lent out - the team records the return', $card->filter('.org-loan')->text());
        self::assertCount(0, $card->filter('.org-loan button, .org-loan a'));

        // The window of a page that is out of date: no name, nothing to send
        $window = $browser->request('GET', '/en/collection/' . self::COLLECTION . '/lend/' . self::NEW_PUZZLE)->filter('turbo-frame#modal-frame');
        self::assertCount(1, $window->filter('[data-testid="organization-collection-out"]'));
        self::assertStringNotContainsString('Wombat Borrower', $window->text());
        self::assertStringNotContainsString('The loan is the organization', $window->text());
        self::assertCount(0, $window->filter('form'));

        foreach (['Quokka Borrower', '#player1'] as $borrower) {
            $this->lend($browser, self::COLLECTION, self::NEW_PUZZLE, $borrower, $tokens['edit']);
            self::assertStringNotContainsString('Wombat Borrower', $browser->followRedirect()->filter('main')->text());
        }

        $browser->request('POST', '/en/collection/' . self::COLLECTION . '/returned/' . $loanId, ['_token' => $tokens['organization']]);
        self::assertSame('Wombat Borrower', $this->database()->fetchOne('SELECT current_holder_name FROM lent_puzzle WHERE id = :id', ['id' => $loanId]));
    }

    /**
     * The puzzle's card on the collection page
     */
    private function card(KernelBrowser $browser, string $puzzleId = self::NEW_PUZZLE): Crawler
    {
        $card = $browser->request('GET', '/en/collection/' . self::COLLECTION)->filter('[data-puzzle-id="' . $puzzleId . '"]');
        self::assertGreaterThan(0, $card->count(), 'The puzzle has no card on the page.');

        return $card->first();
    }

    /**
     * "Lend to player" from the window while it offers it, else what a page that was open before would send
     */
    private function lend(KernelBrowser $browser, string $collectionId, string $puzzleId, string $borrower, string $token): void
    {
        $url = '/en/collection/' . $collectionId . '/lend/' . $puzzleId;
        $form = $browser->request('GET', $url)->filter('form[name="lend_puzzle_form"]');

        if ($form->count() > 0) {
            // What is typed becomes an option in the browser only
            $fields = $form->form();
            $fields->disableValidation();
            $browser->submit($fields, ['lend_puzzle_form[borrowerCode]' => $borrower]);
        } else {
            $browser->request('POST', $url, ['lend_puzzle_form' => ['_token' => $token, 'borrowerCode' => $borrower]]);
        }
    }

    private function isOut(string $loanId): bool
    {
        return $this->database()->fetchOne('SELECT 1 FROM lent_puzzle WHERE id = :id', ['id' => $loanId]) !== false;
    }

    /**
     * Each write route of the collection once, by a signed-in player holding real tokens: did it change anything?
     *
     * @param array{organization: string, shared: string, edit: string, sharing: string} $tokens
     * @return array<string, bool>
     */
    private function tryEverything(KernelBrowser $browser, string $actorId, array $tokens, string $loanId): array
    {
        $collection = '/en/collection/' . self::COLLECTION;
        $post = static function (string $url, array $parameters) use ($browser): void {
            $browser->request('POST', $url, $parameters);
        };
        $done = [];
        $this->remove(self::NEW_PUZZLE);

        $post($collection . '/add-puzzles', ['_token' => $tokens['shared'], 'puzzleId' => self::NEW_PUZZLE]);
        $done['add'] = $this->holds(self::NEW_PUZZLE);
        $this->put(self::NEW_PUZZLE);
        $post('/en/shared-collection/' . self::COLLECTION . '/remove', ['_token' => $tokens['shared'], 'puzzleId' => self::NEW_PUZZLE]);
        $done['remove'] = $this->holds(self::NEW_PUZZLE) === false;

        // Lent out already: "Lend to player" hands it on
        $this->lend($browser, self::COLLECTION, self::PUZZLE, 'Quokka Borrower', $tokens['edit']);
        $done['lend'] = $this->database()->fetchOne('SELECT current_holder_name FROM lent_puzzle WHERE id = :id', ['id' => $loanId]) === 'Quokka Borrower';

        // The loan's id under a collection they do look after must not help
        foreach ([self::COLLECTION, self::OTHER_COLLECTION] as $under) {
            $post('/en/collection/' . $under . '/returned/' . $loanId, ['_token' => $tokens['organization']]);
        }
        $done['return'] = $this->database()->fetchOne('SELECT 1 FROM lent_puzzle WHERE id = :id', ['id' => $loanId]) === false;

        // The tab "Lent out" of the page "Lending", and its Undo
        $out = $done['return'] ? $this->lentOut() : $loanId;
        $isOut = fn (): bool => $this->database()->fetchOne('SELECT 1 FROM lent_puzzle WHERE id = :id', ['id' => $out]) !== false;
        $tab = '/en/organizations/' . OrganizationFixture::ORGANIZATION_RIVERBEND_SLUG . '/lending/' . $out;
        $post($tab . '/returned', ['_token' => $tokens['organization']]);
        $done['return on Lent out'] = $isOut() === false;
        $post($tab . '/put-back', ['_token' => $tokens['organization'], 'undoFor' => $actorId]);
        $done['undo a return'] = $done['return on Lent out'] && $isOut();

        if ($done['undo a return']) {
            // At home again, as after the return above
            $this->database()->delete('lent_puzzle', ['id' => $out]);
        }

        $post('/en/edit-collection/' . self::COLLECTION, ['collection_form' => ['_token' => $tokens['edit'], 'name' => 'Renamed by ' . $actorId, 'type' => 'owned', 'visibility' => 'public']]);
        // An extra field (who can see it) refuses the whole form; without it the rest is saved
        $post('/en/edit-collection/' . self::COLLECTION, ['collection_form' => ['_token' => $tokens['edit'], 'name' => 'Renamed by ' . $actorId, 'type' => 'owned']]);
        $done['edit'] = $this->database()->fetchOne('SELECT name FROM collection WHERE id = :id', ['id' => self::COLLECTION]) === 'Renamed by ' . $actorId;

        // API v1
        $this->remove(self::NEW_PUZZLE);
        $server = ['HTTP_AUTHORIZATION' => 'Token ' . PatTestHelper::createToken($browser, $actorId), 'CONTENT_TYPE' => 'application/json'];
        $items = '/api/v1/me/collections/' . self::COLLECTION . '/items';
        $browser->request('POST', $items, server: $server, content: json_encode(['puzzle_id' => self::NEW_PUZZLE], JSON_THROW_ON_ERROR));
        self::assertNotSame(401, $browser->getResponse()->getStatusCode(), 'The token is not accepted - a refusal would say nothing.');
        $done['API add'] = $this->holds(self::NEW_PUZZLE);
        $this->put(self::NEW_PUZZLE);
        $itemId = $this->database()->fetchOne('SELECT id FROM collection_item WHERE collection_id = :id AND puzzle_id = :puzzle', ['id' => self::COLLECTION, 'puzzle' => self::NEW_PUZZLE]);
        self::assertIsString($itemId);
        $browser->request('DELETE', $items . '/' . $itemId, server: $server);
        $done['API remove'] = $this->holds(self::NEW_PUZZLE) === false;

        // Below: the team's alone
        $done['change who can see it'] = $this->database()->fetchOne('SELECT visibility FROM collection WHERE id = :id', ['id' => self::COLLECTION]) !== 'private';

        $post('/en/who-can-see-collection/' . self::COLLECTION . '/' . PlayerFixture::PLAYER_PRIVATE . '/add', ['_token' => $tokens['sharing']]);
        $done['choose people'] = $this->database()->delete('collection_viewer', ['collection_id' => self::COLLECTION, 'viewer_id' => PlayerFixture::PLAYER_PRIVATE]) > 0;

        $librarians = $this->librarians();
        $post($collection . '/librarians/add', ['share_collection_form' => ['_token' => $tokens['edit'], 'players' => PlayerFixture::PLAYER_PRIVATE]]);
        $done['choose librarians'] = $this->librarians() !== $librarians;
        $this->database()->delete('collection_librarian', ['collection_id' => self::COLLECTION, 'player_id' => PlayerFixture::PLAYER_PRIVATE]);
        $someone = $this->makeLibrarian(PlayerFixture::PLAYER_PRIVATE, self::COLLECTION);
        $post($collection . '/librarians/' . $someone . '/remove', ['_token' => $tokens['organization']]);
        $done['remove a librarian'] = in_array(PlayerFixture::PLAYER_PRIVATE, $this->librarians(), true) === false;
        $this->database()->delete('collection_librarian', ['id' => $someone]);

        // Somebody asks the club for a puzzle of this collection. The token is real, from an ask of the player's own
        [$ownRequest] = $this->askedForPuzzle($actorId);
        [$request, $item] = $this->askedForPuzzle(PlayerFixture::PLAYER_PRIVATE);
        $token = $browser->request('GET', '/en/borrow-requests/' . $ownRequest)->filter('main input[name="_token"]');
        self::assertGreaterThan(0, $token->count(), 'No token on the page of their own ask.');
        $post('/en/borrow-requests/' . $request, ['_token' => (string) $token->first()->attr('value'), 'answers' => [$item => 'declined']]);
        $done['answer a borrow request'] = $this->database()->fetchOne('SELECT status FROM borrow_request_item WHERE id = :id', ['id' => $item]) !== 'waiting';
        $this->database()->delete('borrow_request', ['id' => $request]);
        $this->database()->delete('borrow_request', ['id' => $ownRequest]);

        $post($collection . '/organization', ['_token' => $tokens['organization'], 'action' => 'followers', 'shownToFollowers' => '1']);
        $done['show it to followers'] = $this->database()->fetchOne('SELECT shown_to_followers FROM collection WHERE id = :id', ['id' => self::COLLECTION]) === true;

        $post($collection . '/organization', ['_token' => $tokens['organization'], 'action' => 'librarians_answer', 'librariansAnswerRequests' => '1']);
        $done['let librarians answer requests'] = $this->database()->fetchOne('SELECT librarians_answer_requests FROM collection WHERE id = :id', ['id' => self::COLLECTION]) === true;

        $post($collection . '/organization', ['_token' => $tokens['organization'], 'action' => 'hand_over', 'newHolderId' => self::TEAM]);
        $done['hand over'] = $this->database()->fetchOne('SELECT player_id FROM collection WHERE id = :id', ['id' => self::COLLECTION]) === self::TEAM;
        $this->database()->update('collection', ['player_id' => self::HOLDER], ['id' => self::COLLECTION]);
        $this->database()->update('collection_item', ['player_id' => self::HOLDER], ['collection_id' => self::COLLECTION]);

        $post($collection . '/organization', ['_token' => $tokens['organization'], 'action' => 'detach']);
        $done['detach'] = $this->database()->fetchOne('SELECT organization_id FROM collection WHERE id = :id', ['id' => self::COLLECTION]) === null;

        // An organization's collection is nobody's to delete - the holder may once it is theirs again
        $post('/en/delete-collection/' . self::COLLECTION, []);
        $done['delete'] = $this->database()->fetchOne('SELECT 1 FROM collection WHERE id = :id', ['id' => self::COLLECTION]) === false;

        return $done;
    }

    /**
     * Real tokens, read from the pages of a collection the player looks after right now
     *
     * @param null|string $teamPage the organization's page of the collection - a librarian has their "stop" button instead
     * @return array{organization: string, shared: string, edit: string, sharing: string}
     */
    private function tokens(KernelBrowser $browser, string $collectionId, null|string $teamPage = null): array
    {
        $read = static function (string $url, string $selector) use ($browser): string {
            $token = $browser->request('GET', $url)->filter($selector);
            self::assertGreaterThan(0, $token->count(), "No token on {$url}.");

            return (string) $token->first()->attr('value');
        };

        return [
            'organization' => $teamPage !== null
                ? $read($teamPage, 'main form[action="' . $teamPage . '"] input[name="_token"]')
                : $read('/en/collection/' . $collectionId, 'form[data-testid="organization-collection-librarian"] input[name="_token"]'),
            'shared' => $read('/en/collection/' . $collectionId . '/add-puzzles?q=Puzzle', 'form input[name="_token"][value]'),
            'edit' => $read('/en/edit-collection/' . $collectionId, 'input[name="collection_form[_token]"]'),
            'sharing' => $read('/en/who-can-see-collection/main', 'main form input[name="_token"]'),
        ];
    }

    private function opens(KernelBrowser $browser): bool
    {
        $browser->request('GET', '/en/collection/' . self::COLLECTION);

        return $browser->getResponse()->isSuccessful();
    }

    /**
     * @return array{string, string} the request and its one puzzle
     */
    private function askedForPuzzle(string $askerId): array
    {
        [$request, $item] = [Uuid::uuid7()->toString(), Uuid::uuid7()->toString()];
        $this->database()->insert('borrow_request', ['id' => $request, 'send_id' => Uuid::uuid7()->toString(), 'asker_id' => $askerId, 'organization_id' => self::ORGANIZATION, 'created_at' => TestClock::sqlParameter(), 'expires_at' => TestClock::now()->modify('+30 days')->format('Y-m-d H:i:s')]);
        $this->database()->insert('borrow_request_item', ['id' => $item, 'request_id' => $request, 'asker_id' => $askerId, 'organization_id' => self::ORGANIZATION, 'puzzle_id' => self::PUZZLE, 'status' => 'waiting']);

        return [$request, $item];
    }

    private function lentOut(string $puzzleId = self::PUZZLE): string
    {
        $id = Uuid::uuid7()->toString();
        $this->database()->insert('lent_puzzle', [
            'id' => $id,
            'puzzle_id' => $puzzleId,
            'organization_id' => self::ORGANIZATION,
            'current_holder_name' => 'Wombat Borrower',
            'lent_at' => TestClock::sqlParameter(),
        ]);

        return $id;
    }

    private function makeLibrarian(string $playerId, string $collectionId): string
    {
        $id = Uuid::uuid7()->toString();
        $this->database()->insert('collection_librarian', ['id' => $id, 'collection_id' => $collectionId, 'player_id' => $playerId, 'added_at' => TestClock::sqlParameter()]);

        return $id;
    }

    private function entryOf(string $playerId): string
    {
        $id = $this->database()->fetchOne('SELECT id FROM collection_librarian WHERE collection_id = :collection AND player_id = :player', ['collection' => self::COLLECTION, 'player' => $playerId]);
        self::assertIsString($id);

        return $id;
    }

    /**
     * @return list<string>
     */
    private function librarians(): array
    {
        /** @var list<string> $ids */
        $ids = $this->database()->fetchFirstColumn('SELECT player_id FROM collection_librarian WHERE collection_id = :id ORDER BY player_id', ['id' => self::COLLECTION]);

        return $ids;
    }

    private function holds(string $puzzleId): bool
    {
        return $this->database()->fetchOne('SELECT 1 FROM collection_item WHERE collection_id = :id AND puzzle_id = :puzzle', ['id' => self::COLLECTION, 'puzzle' => $puzzleId]) !== false;
    }

    private function put(string $puzzleId, string $collectionId = self::COLLECTION, string $when = '+0 seconds'): void
    {
        if ($collectionId !== self::COLLECTION || $this->holds($puzzleId) === false) {
            $this->database()->insert('collection_item', [
                'id' => Uuid::uuid7()->toString(),
                'collection_id' => $collectionId,
                'player_id' => $collectionId === self::COLLECTION ? self::HOLDER : self::TEAM,
                'puzzle_id' => $puzzleId,
                'added_at' => TestClock::now()->modify($when)->format('Y-m-d H:i:s'),
                'copies' => 1,
            ]);
        }
    }

    private function remove(string $puzzleId, string $collectionId = self::COLLECTION): void
    {
        $this->database()->delete('collection_item', ['collection_id' => $collectionId, 'puzzle_id' => $puzzleId]);
    }

    private function browser(): KernelBrowser
    {
        $browser = self::getClient();
        self::assertInstanceOf(KernelBrowser::class, $browser);

        return $browser;
    }

    private function database(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
