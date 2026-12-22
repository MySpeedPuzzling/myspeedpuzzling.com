<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Tests\DataFixtures\CollectionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OrganizationFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\PatTestHelper;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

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

    protected function setUp(): void
    {
        parent::setUp();
        self::createClient();
        // Only for the team - what a librarian may open says the most then
        $this->database()->executeStatement(
            "UPDATE collection SET organization_id = :org, visibility = 'private' WHERE id IN (:a, :b)",
            ['org' => self::ORGANIZATION, 'a' => self::COLLECTION, 'b' => self::OTHER_COLLECTION],
        );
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
            'edit' => true,
            'choose librarians' => false,
            'remove a librarian' => false,
            'detach' => false,
            'API add' => true,
            'API remove' => true,
        ], $this->tryEverything($browser, self::LIBRARIAN, $this->tokens($browser, self::COLLECTION), $loanId));
        self::assertSame('private', $this->database()->fetchOne('SELECT visibility FROM collection WHERE id = :id', ['id' => self::COLLECTION]), 'A librarian changed who can see the collection.');
    }

    public function testALibrarianOfAnotherCollectionAndAFormerOneAreRefusedEverywhere(): void
    {
        $browser = $this->browser();
        $this->makeLibrarian(self::OTHER, self::OTHER_COLLECTION);
        $formerId = $this->makeLibrarian(self::LIBRARIAN, self::COLLECTION);
        $loanId = $this->lentOut();
        $nothing = array_fill_keys(['add', 'remove', 'lend', 'return', 'edit', 'choose librarians', 'remove a librarian', 'detach', 'API add', 'API remove'], false);

        TestingLogin::asPlayer($browser, self::OTHER);
        $tokens = $this->tokens($browser, self::OTHER_COLLECTION);
        self::assertSame($nothing, $this->tryEverything($browser, self::OTHER, $tokens, $loanId), 'A librarian of another collection got in.');
        self::assertFalse($this->opens($browser));
        // "Stop looking after it" of somebody who does not: the answer would name the collection
        $browser->request('POST', '/en/collection/' . self::COLLECTION . '/librarians/' . self::OTHER . '/remove', ['_token' => $tokens['organization']]);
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
        self::assertStringContainsString('on the team already', $page->text());
        self::assertEqualsCanonicalizing([PlayerFixture::PLAYER_PRIVATE, self::LIBRARIAN], $this->librarians());

        $list = $page->filter('[data-testid="organization-collection-librarians"]');
        self::assertStringContainsString(PlayerFixture::PLAYER_REGULAR_NAME, $list->text());
        // Private: a row to remove, never the name or a way to the profile
        self::assertStringNotContainsString('Jane Smith', $list->html());
        self::assertCount(0, $list->filter('a[href*="' . PlayerFixture::PLAYER_PRIVATE . '"]'));

        $browser->submit($list->filter('form[action$="/librarians/' . PlayerFixture::PLAYER_PRIVATE . '/remove"]')->form());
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
     * Each write route of the collection once, by a signed-in player holding real tokens: did it change anything?
     *
     * @param array{organization: string, shared: string, edit: string} $tokens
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

        // Lent out already: the club hands it on
        $lend = $browser->request('GET', $collection . '/lend/' . self::PUZZLE)->filter('[data-testid="organization-collection-borrow-myself"]');
        if ($lend->count() > 0) {
            $browser->submit($lend->form());
        } else {
            $post($collection . '/lend/' . self::PUZZLE, ['borrow_myself' => '1', 'lend_puzzle_form' => ['_token' => $tokens['edit']]]);
        }
        $done['lend'] = $this->database()->fetchOne('SELECT current_holder_player_id FROM lent_puzzle WHERE id = :id', ['id' => $loanId]) === $actorId;

        // The loan's id under a collection they do look after must not help
        foreach ([self::COLLECTION, self::OTHER_COLLECTION] as $under) {
            $post('/en/collection/' . $under . '/returned/' . $loanId, ['_token' => $tokens['organization']]);
        }
        $done['return'] = $this->database()->fetchOne('SELECT 1 FROM lent_puzzle WHERE id = :id', ['id' => $loanId]) === false;

        $post('/en/edit-collection/' . self::COLLECTION, ['collection_form' => ['_token' => $tokens['edit'], 'name' => 'Renamed by ' . $actorId, 'type' => 'owned', 'visibility' => 'public']]);
        // An extra field (who can see it) refuses the whole form; without it the rest is saved
        $post('/en/edit-collection/' . self::COLLECTION, ['collection_form' => ['_token' => $tokens['edit'], 'name' => 'Renamed by ' . $actorId, 'type' => 'owned']]);
        $done['edit'] = $this->database()->fetchOne('SELECT name FROM collection WHERE id = :id', ['id' => self::COLLECTION]) === 'Renamed by ' . $actorId;

        $librarians = $this->librarians();
        $post($collection . '/librarians/add', ['share_collection_form' => ['_token' => $tokens['edit'], 'players' => PlayerFixture::PLAYER_PRIVATE]]);
        $done['choose librarians'] = $this->librarians() !== $librarians;
        $someone = $this->makeLibrarian(PlayerFixture::PLAYER_PRIVATE, self::COLLECTION);
        $post($collection . '/librarians/' . PlayerFixture::PLAYER_PRIVATE . '/remove', ['_token' => $tokens['organization']]);
        $done['remove a librarian'] = in_array(PlayerFixture::PLAYER_PRIVATE, $this->librarians(), true) === false;
        $this->database()->delete('collection_librarian', ['id' => $someone]);

        $post($collection . '/organization', ['_token' => $tokens['organization'], 'action' => 'detach']);
        $done['detach'] = $this->database()->fetchOne('SELECT organization_id FROM collection WHERE id = :id', ['id' => self::COLLECTION]) === null;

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

        return $done;
    }

    /**
     * Real tokens, read from the pages of a collection the player looks after right now
     *
     * @return array{organization: string, shared: string, edit: string}
     */
    private function tokens(KernelBrowser $browser, string $collectionId): array
    {
        $read = static function (string $url, string $selector) use ($browser): string {
            $token = $browser->request('GET', $url)->filter($selector);
            self::assertGreaterThan(0, $token->count(), "No token on {$url}.");

            return (string) $token->first()->attr('value');
        };

        return [
            'organization' => $read('/en/collection/' . $collectionId, 'form[data-testid="organization-collection-librarian"] input[name="_token"]'),
            'shared' => $read('/en/collection/' . $collectionId . '/add-puzzles?q=Puzzle', 'form input[name="_token"][value]'),
            'edit' => $read('/en/edit-collection/' . $collectionId, 'input[name="collection_form[_token]"]'),
        ];
    }

    private function opens(KernelBrowser $browser): bool
    {
        $browser->request('GET', '/en/collection/' . self::COLLECTION);

        return $browser->getResponse()->isSuccessful();
    }

    private function lentOut(): string
    {
        $id = Uuid::uuid7()->toString();
        $this->database()->insert('lent_puzzle', [
            'id' => $id,
            'puzzle_id' => self::PUZZLE,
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

    private function put(string $puzzleId): void
    {
        if ($this->holds($puzzleId) === false) {
            $this->database()->insert('collection_item', ['id' => Uuid::uuid7()->toString(), 'collection_id' => self::COLLECTION, 'player_id' => self::HOLDER, 'puzzle_id' => $puzzleId, 'added_at' => TestClock::sqlParameter(), 'copies' => 1]);
        }
    }

    private function remove(string $puzzleId): void
    {
        $this->database()->delete('collection_item', ['collection_id' => self::COLLECTION, 'puzzle_id' => $puzzleId]);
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
