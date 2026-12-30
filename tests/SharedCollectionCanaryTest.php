<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Tests\DataFixtures\CollectionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OAuth2ClientFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OrganizationFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * "Only people I choose" (docs/features/collections/home-collection/sharing.md) must fail closed: a shared
 * collection is visible to its owner and the chosen players only - never to a guest, a stranger (an admin included),
 * a chosen player with a block between the two (either direction), or a chosen player of a private profile who is
 * not on the profile's allow list. A `collection_viewer` row alone grants nothing once the collection is no longer
 * shared. Covers both detail pages, the library, and API v1. **Add every new surface that shows a collection.**
 *
 * Cast: OWNER = PLAYER_WITH_STRIPE (member) shares "My Trefl Collection" (COLLECTION_STRIPE_TREFL, the only
 * collection holding PUZZLE_1000_04) and her main collection (the only one of hers holding PUZZLE_2000) with
 * CHOSEN = PLAYER_WITH_FAVORITES; STRANGER = PLAYER_ADMIN (signed in, not chosen). Every "not visible" assertion has
 * its positive control (the chosen player sees the very same sentinel).
 */
final class SharedCollectionCanaryTest extends WebTestCase
{
    private const string OWNER = PlayerFixture::PLAYER_WITH_STRIPE;
    private const string CHOSEN = PlayerFixture::PLAYER_WITH_FAVORITES;
    private const string STRANGER = PlayerFixture::PLAYER_ADMIN;
    private const string ADDER = PlayerFixture::PLAYER_REGULAR;

    private const string SHARED_COLLECTION = CollectionFixture::COLLECTION_STRIPE_TREFL;
    private const string SHARED_COLLECTION_NAME = 'My Trefl Collection';
    private const string CUSTOM_SENTINEL = PuzzleFixture::PUZZLE_1000_04;
    private const string MAIN_SENTINEL = PuzzleFixture::PUZZLE_2000;

    private const string CUSTOM_URL = '/en/collection/' . self::SHARED_COLLECTION;
    private const string MAIN_URL = '/en/puzzle-collection/' . self::OWNER;
    private const string LIBRARY_URL = '/en/puzzle-library/' . self::OWNER;

    public function testGuestSeesBothSharedCollectionsAsPrivate(): void
    {
        $browser = self::createClient();
        $this->share();

        $this->assertHidden($browser, null);
    }

    public function testAStrangerSeesBothSharedCollectionsAsPrivate(): void
    {
        $browser = self::createClient();
        $this->share();

        $this->assertHidden($browser, self::STRANGER);
    }

    public function testTheChosenPlayerSeesBothAndTheResponsesAreNeverShared(): void
    {
        $browser = self::createClient();
        $this->share();

        $this->assertVisible($browser, self::CHOSEN);
    }

    public function testTheOwnerSeesBoth(): void
    {
        $browser = self::createClient();
        $this->share();

        $this->signIn($browser, self::OWNER);
        self::assertStringContainsString(self::CUSTOM_SENTINEL, $this->page($browser, self::CUSTOM_URL));
        self::assertStringContainsString(self::MAIN_SENTINEL, $this->page($browser, self::MAIN_URL));
    }

    public function testTheOwnerBlockingTheChosenPlayerOutranksTheChoice(): void
    {
        $browser = self::createClient();
        $this->share();
        $this->assertVisible($browser, self::CHOSEN);

        $this->block(self::OWNER, self::CHOSEN);

        $this->assertHidden($browser, self::CHOSEN);
    }

    public function testTheChosenPlayerBlockingTheOwnerOutranksTheChoice(): void
    {
        $browser = self::createClient();
        $this->share();
        $this->assertVisible($browser, self::CHOSEN);

        $this->block(self::CHOSEN, self::OWNER);

        // The blocker does not even get the owner's pages - nothing of the collections in any case
        $this->signIn($browser, self::CHOSEN);
        foreach ([self::CUSTOM_URL => self::CUSTOM_SENTINEL, self::MAIN_URL => self::MAIN_SENTINEL] as $url => $sentinel) {
            $browser->request('GET', $url);
            self::assertStringNotContainsString($sentinel, (string) $browser->getResponse()->getContent(), $url);
        }

        // API v1: the owner is not there for the blocker at all
        $this->authenticate($browser, self::CHOSEN);
        foreach (['/library', '/collections', '/collections/default/items', '/collections/' . self::SHARED_COLLECTION . '/items'] as $path) {
            $browser->request('GET', '/api/v1/players/' . self::OWNER . $path);
            $content = (string) $browser->getResponse()->getContent();
            self::assertStringNotContainsString(self::CUSTOM_SENTINEL, $content, $path);
            self::assertStringNotContainsString(self::MAIN_SENTINEL, $content, $path);
            self::assertStringNotContainsString('"collection_id":"' . self::SHARED_COLLECTION . '","name"', $content, $path);
        }
    }

    public function testARowAloneGrantsNothingOnceTheCollectionIsNoLongerShared(): void
    {
        $browser = self::createClient();
        $this->share();
        $this->assertVisible($browser, self::CHOSEN);

        $database = $this->database();
        $database->executeStatement("UPDATE collection SET visibility = 'private' WHERE id = :id", ['id' => self::SHARED_COLLECTION]);
        $database->executeStatement("UPDATE player SET puzzle_collection_visibility = 'private' WHERE id = :id", ['id' => self::OWNER]);

        $this->assertHidden($browser, self::CHOSEN);

        // ...and choosing "Only people I choose" again brings the same people back
        $database->executeStatement("UPDATE collection SET visibility = 'shared' WHERE id = :id", ['id' => self::SHARED_COLLECTION]);
        $database->executeStatement("UPDATE player SET puzzle_collection_visibility = 'shared' WHERE id = :id", ['id' => self::OWNER]);

        $this->assertVisible($browser, self::CHOSEN);
    }

    public function testBeingChosenNeverRevealsAPrivateProfile(): void
    {
        $browser = self::createClient();
        $this->share();
        $database = $this->database();
        $database->executeStatement('UPDATE player SET is_private = true WHERE id = :id', ['id' => self::OWNER]);

        // Chosen, but not on the owner's profile allow list: the collection stays closed, the name masked
        $this->assertHidden($browser, self::CHOSEN);
        $this->signIn($browser, self::CHOSEN);
        self::assertStringNotContainsString(PlayerFixture::PLAYER_WITH_STRIPE_NAME, $this->page($browser, self::CUSTOM_URL));

        // On the profile allow list too: the collection opens
        $database->executeStatement(
            'INSERT INTO private_profile_viewer (id, owner_id, viewer_id, added_at) VALUES (:id, :owner, :viewer, ' . TestClock::SQL_NOW . ')',
            ['id' => Uuid::uuid7()->toString(), 'owner' => self::OWNER, 'viewer' => self::CHOSEN],
        );

        $this->assertVisible($browser, self::CHOSEN);
    }

    /**
     * The card menus carry the owner's own collection names (UserPuzzleStatuses) - a chosen viewer must never see
     * them: a private collection of the owner holding a puzzle of the shared one stays unnamed.
     */
    public function testTheChosenPlayerNeverSeesTheOwnersOtherCollectionNames(): void
    {
        $browser = self::createClient();
        $this->share();
        $database = $this->database();
        $secretId = Uuid::uuid7()->toString();
        $database->executeStatement(
            "INSERT INTO collection (id, player_id, name, description, visibility, created_at) VALUES (:id, :owner, 'Zzyzx Secret Shelf', NULL, 'private', " . TestClock::SQL_NOW . ')',
            ['id' => $secretId, 'owner' => self::OWNER],
        );
        $database->executeStatement(
            'INSERT INTO collection_item (id, added_at, collection_id, player_id, puzzle_id) VALUES (:id, ' . TestClock::SQL_NOW . ', :collection, :owner, :puzzle)',
            ['id' => Uuid::uuid7()->toString(), 'collection' => $secretId, 'owner' => self::OWNER, 'puzzle' => self::CUSTOM_SENTINEL],
        );

        $this->signIn($browser, self::CHOSEN);
        foreach ([self::CUSTOM_URL, self::MAIN_URL, self::LIBRARY_URL] as $url) {
            $content = $this->page($browser, $url);
            self::assertStringNotContainsString('Zzyzx', $content, $url);
        }

        // Positive control: the owner's own menus do name it
        $this->signIn($browser, self::OWNER);
        self::assertStringContainsString('Zzyzx', $this->page($browser, self::CUSTOM_URL));
    }

    public function testTheChosenPlayersOwnLibraryListsWhatIsSharedWithThem(): void
    {
        $browser = self::createClient();
        $this->share();

        $this->signIn($browser, self::CHOSEN);
        $content = $this->page($browser, '/en/puzzle-library/' . self::CHOSEN);
        self::assertStringContainsString('library-shared-with-you-section', $content);
        self::assertStringContainsString(self::SHARED_COLLECTION_NAME, $content);
        self::assertStringContainsString('/en/puzzle-collection/' . self::OWNER, $content);
        self::assertStringContainsString('no-store', (string) $browser->getResponse()->headers->get('Cache-Control'));

        // A stranger's own library has no such section; a block takes it away at once
        $this->signIn($browser, self::STRANGER);
        self::assertStringNotContainsString('library-shared-with-you-section', $this->page($browser, '/en/puzzle-library/' . self::STRANGER));

        $this->block(self::OWNER, self::CHOSEN);
        $this->signIn($browser, self::CHOSEN);
        $content = $this->page($browser, '/en/puzzle-library/' . self::CHOSEN);
        self::assertStringNotContainsString('library-shared-with-you-section', $content);
        self::assertStringNotContainsString(self::SHARED_COLLECTION_NAME, $content);
    }

    public function testApiV1ShowsSharedCollectionsAsPrivateToEverybodyButTheOwner(): void
    {
        $browser = self::createClient();
        $this->share();

        // The chosen token sees them, reported as "private" - never the new value
        $library = $this->apiLibrary($browser, self::CHOSEN);
        self::assertSame(['private'], array_values(array_unique(array_map(
            static fn (array $collection): string => is_string($collection['visibility'] ?? null) ? $collection['visibility'] : '',
            array_filter($library, static fn (array $collection): bool => in_array($collection['collection_id'], ['default', self::SHARED_COLLECTION], true)),
        ))));

        // The owner sees "shared"
        $own = $this->apiLibrary($browser, self::OWNER);
        foreach ($own as $collection) {
            if (in_array($collection['collection_id'], ['default', self::SHARED_COLLECTION], true)) {
                self::assertSame('shared', $collection['visibility']);
            }
        }
    }

    /**
     * The owner's solves on her shared collection ("Solved by …" chips, the card's line and data-owner-solved -
     * docs/features/collections/home-collection/README.md "Solved by the owner"), her Solved puzzles list public: the
     * chosen player gets them (she solved MAIN_SENTINEL); a guest and a stranger get the private page; a block or her
     * private profile without the allow list take them away with the collection.
     */
    public function testTheOwnersSolvesReachOnlyTheChosenPlayer(): void
    {
        $browser = self::createClient();
        $this->share();
        $database = $this->database();
        $database->executeStatement("UPDATE player SET solved_puzzles_visibility = 'public' WHERE id = :id", ['id' => self::OWNER]);
        $solvedCard = '/data-puzzle-id="' . self::MAIN_SENTINEL . '"[^>]*data-owner-solved="1"/s';

        $this->signIn($browser, self::CHOSEN);
        self::assertMatchesRegularExpression($solvedCard, $this->page($browser, self::MAIN_URL), 'No canary: the chosen player does not get her solves.');
        self::assertStringContainsString('data-owner-solved', $this->page($browser, self::CUSTOM_URL));

        $this->assertNoOwnerSolves($browser, null);
        $this->assertNoOwnerSolves($browser, self::STRANGER);

        // Her private profile, the chosen player not on its allow list: nothing - then on it: her solves again
        $database->executeStatement('UPDATE player SET is_private = true WHERE id = :id', ['id' => self::OWNER]);
        $this->assertNoOwnerSolves($browser, self::CHOSEN);
        $database->executeStatement(
            'INSERT INTO private_profile_viewer (id, owner_id, viewer_id, added_at) VALUES (:id, :owner, :viewer, ' . TestClock::SQL_NOW . ')',
            ['id' => Uuid::uuid7()->toString(), 'owner' => self::OWNER, 'viewer' => self::CHOSEN],
        );
        $this->signIn($browser, self::CHOSEN);
        self::assertMatchesRegularExpression($solvedCard, $this->page($browser, self::MAIN_URL));

        $this->block(self::OWNER, self::CHOSEN);
        $this->assertNoOwnerSolves($browser, self::CHOSEN);
    }

    private function assertNoOwnerSolves(KernelBrowser $browser, null|string $viewer): void
    {
        if ($viewer !== null) {
            $this->signIn($browser, $viewer);
        } else {
            $browser->setServerParameters([]);
            $browser->restart();
        }

        foreach ([self::CUSTOM_URL, self::MAIN_URL] as $url) {
            $browser->request('GET', $url);
            $content = (string) $browser->getResponse()->getContent();

            foreach (['data-owner-solved', 'collection-owner-solved', 'ownerSolvedChip'] as $needle) {
                self::assertStringNotContainsString($needle, $content, ($viewer ?? 'guest') . ' ' . $url . ': ' . $needle);
            }
        }
    }

    /**
     * "Added by …" (docs/features/collections/types-and-look.md "Adding together"): the owner and the chosen people know who put a
     * puzzle there - but a person blocked either way or private to the one looking is "Hidden Puzzler" without a trace in the
     * markup or the API, an ended account is a former player, and once the collection is public nobody but its owner learns
     * that anybody else added anything.
     */
    /**
     * An organization's collection shared with chosen people, shown on its followers' wishlists (organization-collections.md
     * O29): a follower who is not chosen gets no line, no filter and no number there
     */
    public function testAFollowersWishlistNamesItOnlyForTheChosenPlayer(): void
    {
        $browser = self::createClient();
        $this->share();
        $database = $this->database();
        $organization = OrganizationFixture::ORGANIZATION_RIVERBEND;
        // On its team they could not ask for it
        $database->delete('organization_maintainer', ['organization_id' => $organization]);
        $database->update('collection', ['organization_id' => $organization, 'shown_to_followers' => 'true'], ['id' => self::SHARED_COLLECTION]);

        foreach ([self::CHOSEN => 1, self::STRANGER => 0] as $follower => $lines) {
            $database->delete('wish_list_item', ['player_id' => $follower]);
            $database->delete('collection_item', ['player_id' => $follower, 'puzzle_id' => self::CUSTOM_SENTINEL]);
            $database->insert('wish_list_item', ['id' => Uuid::uuid7()->toString(), 'player_id' => $follower, 'puzzle_id' => self::CUSTOM_SENTINEL, 'added_at' => TestClock::sqlParameter()]);
            $database->insert('followed_competition', ['id' => Uuid::uuid7()->toString(), 'player_id' => $follower, 'organization_id' => $organization, 'created_at' => TestClock::sqlParameter()]);
            $this->signIn($browser, $follower);
            $content = $this->page($browser, '/en/wish-list/' . $follower);
            self::assertSame($lines, substr_count($content, 'data-testid="wishlist-organization"'));
            self::assertStringContainsString('data-organizations="' . $lines . '"', $content);
            self::assertSame($lines === 1, str_contains($content, OrganizationFixture::ORGANIZATION_RIVERBEND_NAME));
        }
    }

    public function testWhoAddedAPuzzleIsKnownOnlyToThoseOnTheListAndNeverNamesAHiddenPerson(): void
    {
        $browser = self::createClient();
        $this->share();
        $database = $this->database();
        $database->executeStatement('UPDATE collection_item SET added_by_id = :adder, added_by_someone_else = true WHERE collection_id = :list AND puzzle_id = :puzzle', [
            'adder' => self::ADDER,
            'list' => self::SHARED_COLLECTION,
            'puzzle' => self::CUSTOM_SENTINEL,
        ]);

        foreach ([self::OWNER, self::CHOSEN] as $viewer) {
            self::assertSame(['Added by ' . PlayerFixture::PLAYER_REGULAR_NAME], $this->addedBy($browser, $viewer), 'No canary: the name is not there.');
            self::assertStringContainsString(mb_strtolower(PlayerFixture::PLAYER_REGULAR_NAME), $this->fetched($browser), 'No canary: nor in the data.');
            self::assertSame([self::ADDER, false], $this->apiAddedBy($browser, $viewer));
        }

        foreach (['private', 'blocked by the one looking', 'blocked the one looking'] as $how) {
            foreach ([self::OWNER, self::CHOSEN] as $viewer) {
                $database->executeStatement('DELETE FROM user_block WHERE blocker_id = :adder OR blocked_id = :adder', ['adder' => self::ADDER]);
                $database->executeStatement('UPDATE player SET is_private = false WHERE id = :adder', ['adder' => self::ADDER]);

                match ($how) {
                    'private' => $database->executeStatement('UPDATE player SET is_private = true WHERE id = :adder', ['adder' => self::ADDER]),
                    'blocked by the one looking' => $this->block($viewer, self::ADDER),
                    default => $this->block(self::ADDER, $viewer),
                };

                self::assertSame(['Added by Hidden Puzzler'], $this->addedBy($browser, $viewer), $how);
                $this->assertNoTraceOfTheAdder((string) $browser->getResponse()->getContent(), $how);
                $this->assertNoTraceOfTheAdder($this->fetched($browser), $how . ', what the page fetches');
                self::assertSame([null, false], $this->apiAddedBy($browser, $viewer), $how);
                $this->assertNoTraceOfTheAdder((string) $browser->getResponse()->getContent(), $how);
            }
        }

        $database->executeStatement('DELETE FROM user_block WHERE blocker_id = :adder OR blocked_id = :adder', ['adder' => self::ADDER]);
        $database->executeStatement('UPDATE player SET is_private = false WHERE id = :adder', ['adder' => self::ADDER]);

        // Made public: whoever added did it for the people on the list. A row of the list gives nothing then.
        $database->executeStatement("UPDATE collection SET visibility = 'public' WHERE id = :id", ['id' => self::SHARED_COLLECTION]);
        foreach ([null, self::STRANGER, self::CHOSEN, self::ADDER] as $viewer) {
            self::assertSame([], $this->addedBy($browser, $viewer));
            self::assertStringContainsString(self::CUSTOM_SENTINEL, (string) $browser->getResponse()->getContent());

            if ($viewer !== self::ADDER) {
                $this->assertNoTraceOfTheAdder((string) $browser->getResponse()->getContent(), 'public');
                $this->assertNoTraceOfTheAdder($this->fetched($browser), 'public, what the page fetches');
            }

            if ($viewer !== null) {
                self::assertNull($this->apiAddedBy($browser, $viewer));
            }
        }
        self::assertSame(['Added by ' . PlayerFixture::PLAYER_REGULAR_NAME], $this->addedBy($browser, self::OWNER));

        $database->executeStatement("UPDATE collection SET visibility = 'shared' WHERE id = :id", ['id' => self::SHARED_COLLECTION]);
        $database->executeStatement('UPDATE collection_item SET added_by_id = NULL WHERE collection_id = :list', ['list' => self::SHARED_COLLECTION]);
        self::assertSame(['Added by a former player'], $this->addedBy($browser, self::CHOSEN));
        self::assertSame([null, true], $this->apiAddedBy($browser, self::CHOSEN));
    }

    private function fetched(KernelBrowser $browser): string
    {
        return CollectionListAnswers::everything($browser, self::CUSTOM_URL, [self::CUSTOM_SENTINEL]);
    }

    private function share(): void
    {
        $database = $this->database();
        $database->executeStatement("UPDATE collection SET visibility = 'shared' WHERE id = :id", ['id' => self::SHARED_COLLECTION]);
        $database->executeStatement("UPDATE player SET puzzle_collection_visibility = 'shared' WHERE id = :id", ['id' => self::OWNER]);

        foreach ([self::SHARED_COLLECTION, null] as $collectionId) {
            $database->executeStatement(
                'INSERT INTO collection_viewer (id, owner_id, collection_id, viewer_id, added_at) VALUES (:id, :owner, :collection, :viewer, ' . TestClock::SQL_NOW . ')',
                ['id' => Uuid::uuid7()->toString(), 'owner' => self::OWNER, 'collection' => $collectionId, 'viewer' => self::CHOSEN],
            );
        }
    }

    private function block(string $blocker, string $blocked): void
    {
        $this->database()->executeStatement(
            "INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (:id, :blocker, :blocked, " . TestClock::SQL_NOW . ", 'self')",
            ['id' => Uuid::uuid7()->toString(), 'blocker' => $blocker, 'blocked' => $blocked],
        );
    }

    /**
     * @return list<string>
     */
    private function addedBy(KernelBrowser $browser, null|string $viewer): array
    {
        if ($viewer === null) {
            $browser->restart();
        } else {
            $this->signIn($browser, $viewer);
        }

        $this->page($browser, self::CUSTOM_URL);

        return $browser->getCrawler()->filter('[data-testid="collection-added-by"]')->each(static fn (Crawler $who): string => trim($who->text()));
    }

    /**
     * @return null|array{mixed, mixed} the person's id and whether the account is gone
     */
    private function apiAddedBy(KernelBrowser $browser, string $viewer): null|array
    {
        $this->authenticate($browser, $viewer);
        $browser->request('GET', '/api/v1/players/' . self::OWNER . '/collections/' . self::SHARED_COLLECTION . '/items');
        $items = $this->json($browser)['items'] ?? [];
        self::assertIsArray($items);
        $addedBy = array_values(array_filter(array_column($items, 'added_by')));

        if ($addedBy === []) {
            return null;
        }

        self::assertCount(1, $addedBy);
        self::assertIsArray($addedBy[0]);

        return [$addedBy[0]['player_id'] ?? null, $addedBy[0]['former_player'] ?? null];
    }

    private function assertNoTraceOfTheAdder(string $content, string $why): void
    {
        self::assertStringNotContainsString(self::ADDER, $content, $why);
        // The data of a list holds names in small letters
        self::assertStringNotContainsStringIgnoringCase(PlayerFixture::PLAYER_REGULAR_NAME, $content, $why);
    }

    private function assertVisible(KernelBrowser $browser, string $viewer): void
    {
        $this->signIn($browser, $viewer);

        $content = $this->page($browser, self::CUSTOM_URL);
        self::assertStringContainsString(self::CUSTOM_SENTINEL, $content, 'No canary: the chosen player does not see the shared custom collection.');
        self::assertStringContainsString('collection-shared-with-you', $content);
        $this->assertNeverShared($browser);

        self::assertStringContainsString(self::MAIN_SENTINEL, $this->page($browser, self::MAIN_URL), 'No canary: the chosen player does not see the shared main collection.');
        $this->assertNeverShared($browser);
        // What the pages fetch
        self::assertStringContainsString(self::CUSTOM_SENTINEL, CollectionListAnswers::everything($browser, self::CUSTOM_URL, [self::CUSTOM_SENTINEL]));
        self::assertStringContainsString(self::MAIN_SENTINEL, CollectionListAnswers::everything($browser, self::MAIN_URL, [self::MAIN_SENTINEL]));

        $library = $this->page($browser, self::LIBRARY_URL);
        self::assertStringContainsString(self::SHARED_COLLECTION_NAME, $library);
        self::assertStringContainsString('href="' . self::MAIN_URL . '"', $library);
        self::assertStringContainsString('library-shared-with-you', $library);
        $this->assertNeverShared($browser);

        $ids = $this->apiCollectionIds($browser, $viewer);
        self::assertContains(self::SHARED_COLLECTION, $ids);
        self::assertContains('default', $ids);
        self::assertGreaterThan(0, $this->apiItemCount($browser, $viewer, self::SHARED_COLLECTION));
        self::assertGreaterThan(0, $this->apiItemCount($browser, $viewer, 'default'));
    }

    private function assertHidden(KernelBrowser $browser, null|string $viewer): void
    {
        if ($viewer !== null) {
            $this->signIn($browser, $viewer);
        } else {
            $browser->setServerParameters([]);
            $browser->restart();
        }

        $browser->request('GET', self::CUSTOM_URL);
        $content = (string) $browser->getResponse()->getContent();
        self::assertStringNotContainsString(self::CUSTOM_SENTINEL, $content, 'A shared custom collection was shown to somebody not chosen.');
        if ($browser->getResponse()->isSuccessful()) {
            self::assertStringContainsString('This collection is private', $content);
        }

        $browser->request('GET', self::MAIN_URL);
        $content = (string) $browser->getResponse()->getContent();
        self::assertStringNotContainsString(self::MAIN_SENTINEL, $content, 'A shared main collection was shown to somebody not chosen.');
        self::assertSame('', CollectionListAnswers::everything($browser, self::CUSTOM_URL, [self::CUSTOM_SENTINEL]));
        self::assertSame('', CollectionListAnswers::everything($browser, self::MAIN_URL, [self::MAIN_SENTINEL]));

        $browser->request('GET', self::LIBRARY_URL);
        $content = (string) $browser->getResponse()->getContent();
        self::assertStringNotContainsString(self::SHARED_COLLECTION_NAME, $content);
        self::assertStringNotContainsString('href="' . self::MAIN_URL . '"', $content);
        self::assertStringNotContainsString('library-shared-with-you"', $content);

        if ($viewer !== null) {
            $ids = $this->apiCollectionIds($browser, $viewer);
            self::assertNotContains(self::SHARED_COLLECTION, $ids);
            self::assertNotContains('default', $ids);
            self::assertSame(0, $this->apiItemCount($browser, $viewer, self::SHARED_COLLECTION));
            self::assertSame(0, $this->apiItemCount($browser, $viewer, 'default'));
        } else {
            // A machine token has no player - it sees what a guest sees
            $this->authenticateClientCredentials($browser);
            $browser->request('GET', '/api/v1/players/' . self::OWNER . '/collections/' . self::SHARED_COLLECTION . '/items');
            self::assertSame(0, $this->countIn($browser));
            $browser->request('GET', '/api/v1/players/' . self::OWNER . '/collections/default/items');
            self::assertSame(0, $this->countIn($browser));
            $browser->request('GET', '/api/v1/players/' . self::OWNER . '/collections');
            self::assertStringNotContainsString(self::SHARED_COLLECTION, (string) $browser->getResponse()->getContent());
        }
    }

    /**
     * A website session, without the bearer header an API call before left on the browser.
     */
    private function signIn(KernelBrowser $browser, string $playerId): void
    {
        $browser->setServerParameters([]);
        $browser->restart();
        TestingLogin::asPlayer($browser, $playerId);
    }

    private function assertNeverShared(KernelBrowser $browser): void
    {
        $cacheControl = (string) $browser->getResponse()->headers->get('Cache-Control');
        self::assertStringContainsString('no-store', $cacheControl);
        self::assertStringNotContainsString('public', $cacheControl);
    }

    private function page(KernelBrowser $browser, string $url): string
    {
        $browser->request('GET', $url);
        self::assertResponseIsSuccessful($url);

        return (string) $browser->getResponse()->getContent();
    }

    /**
     * The collections API v1 lists for the token of `$viewer`: /players/{owner}/library and /players/{owner}/collections.
     *
     * @return list<string>
     */
    private function apiCollectionIds(KernelBrowser $browser, string $viewer): array
    {
        $ids = array_map(static fn (array $collection): mixed => $collection['collection_id'], $this->apiLibrary($browser, $viewer));

        $this->authenticate($browser, $viewer);
        $browser->request('GET', '/api/v1/players/' . self::OWNER . '/collections');
        $collections = $this->json($browser)['collections'] ?? [];
        self::assertIsArray($collections);
        foreach ($collections as $collection) {
            self::assertIsArray($collection);
            $ids[] = $collection['collection_id'] ?? null;
        }

        return array_values(array_unique(array_filter($ids, is_string(...))));
    }

    /**
     * @return list<array<mixed>>
     */
    private function apiLibrary(KernelBrowser $browser, string $viewer): array
    {
        $this->authenticate($browser, $viewer);
        $browser->request('GET', '/api/v1/players/' . self::OWNER . '/library');

        $collections = $this->json($browser)['collections'] ?? [];
        self::assertIsArray($collections);

        return array_values(array_filter($collections, is_array(...)));
    }

    private function apiItemCount(KernelBrowser $browser, string $viewer, string $collectionId): int
    {
        $this->authenticate($browser, $viewer);
        $browser->request('GET', '/api/v1/players/' . self::OWNER . '/collections/' . $collectionId . '/items');
        $count = $this->json($browser)['count'] ?? null;
        self::assertIsInt($count);

        return $count;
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

    private function authenticateClientCredentials(KernelBrowser $browser): void
    {
        $browser->restart();
        OAuth2TestHelper::addBearerToken($browser, OAuth2TestHelper::createAccessToken(
            $browser,
            OAuth2ClientFixture::CONFIDENTIAL_CLIENT_ID,
            OAuth2ClientFixture::CONFIDENTIAL_CLIENT_ID,
            ['collections:read'],
        ));
    }

    private function countIn(KernelBrowser $browser): mixed
    {
        $json = $this->json($browser);

        return $json['count'] ?? null;
    }

    /**
     * @return array<mixed>
     */
    private function json(KernelBrowser $browser): array
    {
        self::assertResponseIsSuccessful();
        $decoded = json_decode((string) $browser->getResponse()->getContent(), true);
        self::assertIsArray($decoded);

        return $decoded;
    }

    private function database(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
