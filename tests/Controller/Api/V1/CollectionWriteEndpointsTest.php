<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Api\V1;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Tests\DataFixtures\CollectionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\CollectionItemFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OAuth2ClientFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\OAuth2TestHelper;
use SpeedPuzzling\Web\Tests\PatTestHelper;
use SpeedPuzzling\Web\Tests\SharedCollection\SharedCollectionSetup;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\CollectionLevel;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;

final class CollectionWriteEndpointsTest extends WebTestCase
{
    public function testUpdateCollectionRenamesIt(): void
    {
        $browser = $this->patBrowser(PlayerFixture::PLAYER_WITH_STRIPE);

        $browser->request(
            'PUT',
            '/api/v1/me/collections/' . CollectionFixture::COLLECTION_PUBLIC,
            server: ['CONTENT_TYPE' => 'application/json'],
            content: (string) json_encode(['name' => 'Renamed collection']),
        );

        $this->assertResponseIsSuccessful();

        /** @var array{collection_id: string, name: string} $response */
        $response = json_decode((string) $browser->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame(CollectionFixture::COLLECTION_PUBLIC, $response['collection_id']);
        self::assertSame('Renamed collection', $response['name']);

        $name = $this->database()->fetchOne(
            'SELECT name FROM collection WHERE id = :id',
            ['id' => CollectionFixture::COLLECTION_PUBLIC],
        );

        self::assertSame('Renamed collection', $name);
    }

    /**
     * Left out is not null: a program that only renames a collection takes nothing away and changes nobody's view of it
     */
    public function testADescriptionAndWhoSeesItStayWhenLeftOut(): void
    {
        $browser = $this->patBrowser(PlayerFixture::PLAYER_WITH_STRIPE);
        $id = CollectionFixture::COLLECTION_PUBLIC;
        $stored = ['description' => 'On the top shelf', 'visibility' => 'shared'];

        $cases = [
            'left out' => [[], []],
            'description null' => [['description' => null], ['description' => null]],
            'description' => [['description' => 'In the cellar'], ['description' => 'In the cellar']],
            'visibility' => [['visibility' => 'public'], ['visibility' => 'public']],
            'unknown visibility' => [['visibility' => 'friends'], ['visibility' => 'private']],
        ];

        foreach ($cases as $case => [$body, $changes]) {
            $this->database()->update('collection', $stored, ['id' => $id]);
            $before = $this->database()->fetchAssociative('SELECT * FROM collection WHERE id = :id', ['id' => $id]);
            self::assertNotFalse($before);

            $response = $this->json($browser, 'PUT', '/api/v1/me/collections/' . $id, ['name' => 'Renamed', ...$body]);

            self::assertResponseIsSuccessful($case);
            $after = $this->database()->fetchAssociative('SELECT * FROM collection WHERE id = :id', ['id' => $id]);
            self::assertSame([...$before, 'name' => 'Renamed', ...$changes], $after, $case);
            self::assertSame([...$stored, ...$changes], ['description' => $response['description'], 'visibility' => $response['visibility']], $case);
        }

        // Null is no visibility: refused as before
        $this->json($browser, 'PUT', '/api/v1/me/collections/' . $id, ['name' => 'Refused', 'visibility' => null]);
        self::assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);
    }

    /**
     * Type, icon and colour (docs/features/collections/types-and-look.md): accepted on create and update, in every answer;
     * the Wishlist waits like in the form, anything unknown is a 422 naming what is allowed
     */
    public function testATypeAndALookOnCreateAndUpdate(): void
    {
        $browser = $this->patBrowser(PlayerFixture::PLAYER_WITH_STRIPE);

        $response = $this->json($browser, 'POST', '/api/v1/me/collections', ['name' => 'To solve this winter', 'type' => 'to_do', 'icon' => 'snow']);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        self::assertSame(['to_do', 'snow', 'indigo', '#4e54c8'], [$response['type'], $response['icon'], $response['color'], $response['color_hex']]);
        $id = $response['collection_id'];
        self::assertIsString($id);

        // Left out = unchanged; the type changes, its own icon stays, the colour follows the type
        $response = $this->json($browser, 'PUT', '/api/v1/me/collections/' . $id, ['name' => 'To solve this winter', 'type' => 'wishlist']);
        self::assertResponseIsSuccessful();
        self::assertSame(['wishlist', 'snow', 'pink'], [$response['type'], $response['icon'], $response['color']]);

        // GET lists them the same way, the default collection too
        $browser->request('GET', '/api/v1/me/collections');
        /** @var array{collections: list<array<string, mixed>>} $list */
        $list = json_decode((string) $browser->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);
        $byId = array_column($list['collections'], null, 'collection_id');
        self::assertSame('wishlist', $byId[$id]['type']);
        self::assertSame('snow', $byId[$id]['icon']);

        foreach ([['type' => 'sometimes'], ['icon' => 'unicorn'], ['color' => 'neon']] as $wrong) {
            $response = $this->json($browser, 'POST', '/api/v1/me/collections', ['name' => 'Wrong'] + $wrong);
            self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY, (string) json_encode($wrong));
            self::assertStringContainsString('Allowed:', (string) json_encode($response));
        }

        self::assertFalse($this->database()->fetchOne("SELECT COUNT(*) > 0 FROM collection WHERE name = 'Wrong'"));
    }

    /**
     * "Adding together" (docs/features/collections/types-and-look.md): a chosen person with a level adds to and removes from
     * somebody else's shared collection - no membership of theirs needed, the owner's is
     */
    public function testAChosenPersonAddsToASharedCollectionAndRemoves(): void
    {
        $list = SharedCollectionSetup::LIST;
        $url = '/api/v1/me/collections/' . $list . '/items';
        $browser = $this->patBrowser(PlayerFixture::PLAYER_WITH_FAVORITES);
        $database = $this->database();
        $add = fn (string $puzzleId, null|string $comment = null): array => $this->json($browser, 'POST', $url, ['puzzle_id' => $puzzleId] + ($comment === null ? [] : ['comment' => $comment]));

        // The same answer for a collection that is not there
        $add(PuzzleFixture::PUZZLE_500_04);
        self::assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);

        SharedCollectionSetup::share($database, PlayerFixture::PLAYER_WITH_FAVORITES, CollectionLevel::See);
        $add(PuzzleFixture::PUZZLE_500_04);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);

        $database->update('collection_viewer', ['level' => 'add'], ['collection_id' => $list]);
        $add(PuzzleFixture::PUZZLE_500_04, 'Mine is blue');
        self::assertResponseStatusCodeSame(Response::HTTP_UNPROCESSABLE_ENTITY);
        self::assertNull(SharedCollectionSetup::item($database, PuzzleFixture::PUZZLE_500_04));

        $item = $add(PuzzleFixture::PUZZLE_500_04);
        self::assertResponseStatusCodeSame(Response::HTTP_CREATED);
        self::assertIsArray($item['added_by']);
        self::assertSame([PlayerFixture::PLAYER_WITH_FAVORITES, false], [$item['added_by']['player_id'] ?? null, $item['added_by']['former_player'] ?? null]);
        self::assertIsString($item['collection_item_id']);

        $remove = function (string $itemId) use ($browser, $url): int {
            $browser->request('DELETE', $url . '/' . $itemId);

            return $browser->getResponse()->getStatusCode();
        };
        // ITEM_17 is the owner's own
        self::assertSame(Response::HTTP_FORBIDDEN, $remove(CollectionItemFixture::ITEM_17));
        self::assertSame(Response::HTTP_NO_CONTENT, $remove($item['collection_item_id']));
        self::assertNull(SharedCollectionSetup::item($database, PuzzleFixture::PUZZLE_500_04));

        $database->update('collection_viewer', ['level' => 'manage'], ['collection_id' => $list]);
        $database->update('collection_item', ['custom_values' => '{"' . Uuid::uuid7()->toString() . '": "Shelf 3"}'], ['id' => CollectionItemFixture::ITEM_17]);
        self::assertSame(Response::HTTP_CONFLICT, $remove(CollectionItemFixture::ITEM_17));
        self::assertStringNotContainsString('Shelf', (string) $browser->getResponse()->getContent());

        // Under the owner's Done: like one that is not there
        $database->update('collection', ['type' => 'to_do'], ['id' => $list]);
        $database->update('collection_item', ['custom_values' => null, 'done_at' => TestClock::sqlParameter()], ['id' => CollectionItemFixture::ITEM_17]);
        self::assertSame(Response::HTTP_NOT_FOUND, $remove(CollectionItemFixture::ITEM_17));

        SharedCollectionSetup::endMembership($database);
        $add(PuzzleFixture::PUZZLE_500_04);
        self::assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }

    public function testUpdateForeignCollectionReturnsNotFound(): void
    {
        $browser = $this->patBrowser(PlayerFixture::PLAYER_WITH_STRIPE);

        $browser->request(
            'PUT',
            '/api/v1/me/collections/' . CollectionFixture::COLLECTION_PRIVATE,
            server: ['CONTENT_TYPE' => 'application/json'],
            content: (string) json_encode(['name' => 'Hijacked']),
        );

        $this->assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    public function testUpdateUnknownCollectionReturnsNotFound(): void
    {
        $browser = $this->patBrowser(PlayerFixture::PLAYER_WITH_STRIPE);

        $browser->request(
            'PUT',
            '/api/v1/me/collections/00000000-0000-0000-0000-000000000000',
            server: ['CONTENT_TYPE' => 'application/json'],
            content: (string) json_encode(['name' => 'Whatever']),
        );

        $this->assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    public function testUpdateCollectionWithoutWriteScopeReturnsForbidden(): void
    {
        $browser = self::createClient();

        $token = OAuth2TestHelper::createAccessToken(
            $browser,
            OAuth2ClientFixture::CONFIDENTIAL_CLIENT_ID,
            PlayerFixture::PLAYER_WITH_STRIPE,
            ['collections:read'],
        );

        OAuth2TestHelper::addBearerToken($browser, $token);

        $browser->request(
            'PUT',
            '/api/v1/me/collections/' . CollectionFixture::COLLECTION_PUBLIC,
            server: ['CONTENT_TYPE' => 'application/json'],
            content: (string) json_encode(['name' => 'No write scope']),
        );

        $this->assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }

    public function testDeleteCollectionRemovesIt(): void
    {
        $browser = $this->patBrowser(PlayerFixture::PLAYER_WITH_STRIPE);

        $browser->request('DELETE', '/api/v1/me/collections/' . CollectionFixture::COLLECTION_STRIPE_TREFL);

        $this->assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);

        $exists = $this->database()->fetchOne(
            'SELECT COUNT(*) FROM collection WHERE id = :id',
            ['id' => CollectionFixture::COLLECTION_STRIPE_TREFL],
        );

        self::assertSame(0, is_numeric($exists) ? (int) $exists : null);
    }

    public function testDeleteForeignCollectionReturnsNotFound(): void
    {
        $browser = $this->patBrowser(PlayerFixture::PLAYER_WITH_STRIPE);

        $browser->request('DELETE', '/api/v1/me/collections/' . CollectionFixture::COLLECTION_PRIVATE);

        $this->assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    public function testDeleteDefaultCollectionReturnsBadRequest(): void
    {
        $browser = $this->patBrowser(PlayerFixture::PLAYER_WITH_STRIPE);

        $browser->request('DELETE', '/api/v1/me/collections/default');

        $this->assertResponseStatusCodeSame(Response::HTTP_BAD_REQUEST);
    }

    public function testAddItemReturnsCreatedItemData(): void
    {
        $browser = $this->patBrowser(PlayerFixture::PLAYER_WITH_STRIPE);

        $browser->request(
            'POST',
            '/api/v1/me/collections/' . CollectionFixture::COLLECTION_PUBLIC . '/items',
            server: ['CONTENT_TYPE' => 'application/json'],
            content: (string) json_encode(['puzzle_id' => PuzzleFixture::PUZZLE_1000_01]),
        );

        $this->assertResponseIsSuccessful();

        /** @var array{collection_item_id: string, puzzle_id: string, puzzle_name: string, pieces_count: int} $response */
        $response = json_decode((string) $browser->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertTrue(Uuid::isValid($response['collection_item_id']));
        self::assertSame(PuzzleFixture::PUZZLE_1000_01, $response['puzzle_id']);
        self::assertNotSame('', $response['puzzle_name']);
        self::assertSame(1000, $response['pieces_count']);

        $itemId = $this->database()->fetchOne(
            'SELECT id FROM collection_item WHERE collection_id = :collectionId AND puzzle_id = :puzzleId AND player_id = :playerId',
            [
                'collectionId' => CollectionFixture::COLLECTION_PUBLIC,
                'puzzleId' => PuzzleFixture::PUZZLE_1000_01,
                'playerId' => PlayerFixture::PLAYER_WITH_STRIPE,
            ],
        );

        self::assertSame($itemId, $response['collection_item_id']);
    }

    public function testAddItemWithUnknownPuzzleReturnsNotFound(): void
    {
        $browser = $this->patBrowser(PlayerFixture::PLAYER_WITH_STRIPE);

        $browser->request(
            'POST',
            '/api/v1/me/collections/' . CollectionFixture::COLLECTION_PUBLIC . '/items',
            server: ['CONTENT_TYPE' => 'application/json'],
            content: (string) json_encode(['puzzle_id' => '00000000-0000-0000-0000-000000000000']),
        );

        $this->assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    public function testAddItemToForeignCollectionReturnsNotFound(): void
    {
        $browser = $this->patBrowser(PlayerFixture::PLAYER_WITH_STRIPE);

        $browser->request(
            'POST',
            '/api/v1/me/collections/' . CollectionFixture::COLLECTION_PRIVATE . '/items',
            server: ['CONTENT_TYPE' => 'application/json'],
            content: (string) json_encode(['puzzle_id' => PuzzleFixture::PUZZLE_1000_01]),
        );

        $this->assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    public function testDeleteCollectionItemRemovesIt(): void
    {
        $browser = $this->patBrowser(PlayerFixture::PLAYER_WITH_STRIPE);

        $browser->request(
            'DELETE',
            '/api/v1/me/collections/' . CollectionFixture::COLLECTION_PUBLIC . '/items/' . CollectionItemFixture::ITEM_21,
        );

        $this->assertResponseStatusCodeSame(Response::HTTP_NO_CONTENT);

        $exists = $this->database()->fetchOne(
            'SELECT COUNT(*) FROM collection_item WHERE id = :id',
            ['id' => CollectionItemFixture::ITEM_21],
        );

        self::assertSame(0, is_numeric($exists) ? (int) $exists : null);
    }

    public function testDeleteCollectionItemViaWrongCollectionReturnsNotFound(): void
    {
        $browser = $this->patBrowser(PlayerFixture::PLAYER_WITH_STRIPE);

        $browser->request(
            'DELETE',
            '/api/v1/me/collections/default/items/' . CollectionItemFixture::ITEM_21,
        );

        $this->assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    public function testDeleteForeignCollectionItemReturnsForbidden(): void
    {
        $browser = $this->patBrowser(PlayerFixture::PLAYER_WITH_STRIPE);

        $browser->request(
            'DELETE',
            '/api/v1/me/collections/default/items/' . CollectionItemFixture::ITEM_25,
        );

        $this->assertResponseStatusCodeSame(Response::HTTP_FORBIDDEN);
    }

    public function testDeleteUnknownCollectionItemReturnsNotFound(): void
    {
        $browser = $this->patBrowser(PlayerFixture::PLAYER_WITH_STRIPE);

        $browser->request(
            'DELETE',
            '/api/v1/me/collections/default/items/00000000-0000-0000-0000-000000000000',
        );

        $this->assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    public function testItemsListWithGarbageCollectionIdReturnsNotFound(): void
    {
        $browser = $this->patBrowser(PlayerFixture::PLAYER_WITH_STRIPE);

        $browser->request('GET', '/api/v1/me/collections/undefined/items');

        $this->assertResponseStatusCodeSame(Response::HTTP_NOT_FOUND);
    }

    private function patBrowser(string $playerId): KernelBrowser
    {
        $browser = self::createClient();

        $token = PatTestHelper::createToken($browser, $playerId);
        PatTestHelper::addBearerToken($browser, $token);

        return $browser;
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private function json(KernelBrowser $browser, string $method, string $uri, array $body): array
    {
        $browser->request($method, $uri, server: ['CONTENT_TYPE' => 'application/json'], content: (string) json_encode($body));

        /** @var array<string, mixed> $response */
        $response = json_decode((string) $browser->getResponse()->getContent(), true, 512, JSON_THROW_ON_ERROR);

        return $response;
    }

    private function database(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
