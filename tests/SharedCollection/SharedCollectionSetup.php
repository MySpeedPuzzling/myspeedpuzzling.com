<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\SharedCollection;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use PHPUnit\Framework\Assert;
use SpeedPuzzling\Web\Tests\DataFixtures\CollectionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OAuth2ClientFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\OAuth2TestHelper;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\CollectionLevel;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/**
 * PLAYER_WITH_STRIPE (a member) shares COLLECTION_STRIPE_TREFL - PUZZLE_1000_04, 500_02 and 1000_05 are on it. Rows are written
 * directly: who may do it and how is CollectionSharingHandlersTest's.
 */
final class SharedCollectionSetup
{
    public const string OWNER = PlayerFixture::PLAYER_WITH_STRIPE;
    public const string LIST = CollectionFixture::COLLECTION_STRIPE_TREFL;

    public static function share(Connection $database, string $viewerId, CollectionLevel $level, null|string $collectionId = self::LIST): void
    {
        $database->executeStatement("UPDATE collection SET visibility = 'shared' WHERE id = :id", ['id' => self::LIST]);
        $database->insert('collection_viewer', [
            'id' => Uuid::uuid7()->toString(),
            'owner_id' => self::OWNER,
            'collection_id' => $collectionId,
            'viewer_id' => $viewerId,
            'added_at' => TestClock::sqlParameter(),
            'level' => $level->value,
        ]);
    }

    /**
     * What a person who manages `$collectionId` (shared with them for this) gets: its page, the adding page searching for
     * `$puzzleId`, the puzzle's "Add to collection" window, its items in API v1, and the API's answer to adding `$addedId`.
     * For the privacy canaries: nothing of the owner's private side may be in any of them, at the highest level.
     *
     * @return array<string, string> where => content
     */
    public static function whatAManagerGets(KernelBrowser $browser, string $viewerId, string $collectionId, string $puzzleId, string $addedId): array
    {
        // @phpstan-ignore symfonyContainer.privateService (the test container exposes it)
        $database = $browser->getContainer()->get(Connection::class);
        $ownerId = $database->fetchOne('SELECT player_id FROM collection WHERE id = :id', ['id' => $collectionId]);
        $puzzleName = $database->fetchOne('SELECT name FROM puzzle WHERE id = :id', ['id' => $puzzleId]);
        assert(is_string($ownerId) && is_string($puzzleName));
        $database->update('collection', ['visibility' => 'shared'], ['id' => $collectionId]);
        $database->insert('collection_viewer', [
            'id' => Uuid::uuid7()->toString(),
            'owner_id' => $ownerId,
            'collection_id' => $collectionId,
            'viewer_id' => $viewerId,
            'added_at' => TestClock::sqlParameter(),
            'level' => CollectionLevel::Manage->value,
        ]);

        $browser->setServerParameters([]);
        $browser->restart();
        TestingLogin::asPlayer($browser, $viewerId);
        $pages = [];

        foreach (['/en/collection/' . $collectionId, '/en/collection/' . $collectionId . '/add-puzzles?q=' . urlencode($puzzleName), '/en/collections/' . $puzzleId . '/add'] as $url) {
            $browser->request('GET', $url);
            Assert::assertSame(200, $browser->getResponse()->getStatusCode(), $url);
            $pages[$url] = (string) $browser->getResponse()->getContent();
        }

        Assert::assertStringContainsString('data-testid="add-to-shared-collections"', $pages['/en/collections/' . $puzzleId . '/add'], 'No canary: the window offers no shared collection.');

        $browser->restart();
        OAuth2TestHelper::addBearerToken($browser, OAuth2TestHelper::createAccessToken($browser, OAuth2ClientFixture::CONFIDENTIAL_CLIENT_ID, $viewerId, ['collections:read', 'collections:write', 'results:read']));
        $api = '/api/v1/players/' . $ownerId . '/collections/' . $collectionId . '/items';
        $browser->request('GET', $api);
        Assert::assertSame(200, $browser->getResponse()->getStatusCode(), $api);
        $pages[$api] = (string) $browser->getResponse()->getContent();
        $browser->request('POST', '/api/v1/me/collections/' . $collectionId . '/items', server: ['CONTENT_TYPE' => 'application/json'], content: (string) json_encode(['puzzle_id' => $addedId]));
        Assert::assertSame(201, $browser->getResponse()->getStatusCode(), 'the API add');
        $pages['POST ' . $api] = (string) $browser->getResponse()->getContent();

        return $pages;
    }

    public static function block(Connection $database, string $blocker, string $blocked): void
    {
        $database->insert('user_block', [
            'id' => Uuid::uuid7()->toString(),
            'blocker_id' => $blocker,
            'blocked_id' => $blocked,
            'blocked_at' => TestClock::sqlParameter(),
            'source' => 'self',
        ]);
    }

    public static function endMembership(Connection $database): void
    {
        $database->executeStatement(
            'UPDATE membership SET ends_at = :past, billing_period_ends_at = NULL, granted_until = NULL WHERE player_id = :owner',
            ['past' => TestClock::now()->modify('-1 day')->format('Y-m-d H:i:s'), 'owner' => self::OWNER],
        );
    }

    /**
     * @return null|array<string, mixed>
     */
    public static function item(Connection $database, string $puzzleId, string $listId = self::LIST): null|array
    {
        $item = $database->fetchAssociative(
            'SELECT id, player_id, comment, done_at, done_by_result_id, open_since, added_by_id, added_by_someone_else, earlier_done_at FROM collection_item WHERE collection_id = :list AND puzzle_id = :puzzle',
            ['list' => $listId, 'puzzle' => $puzzleId],
        );

        return $item === false ? null : $item;
    }

    /**
     * An organization's collection (docs/features/collections/organization-collections.md): the collection is attached to
     * the organization and `$teamMemberId` - on its team, not its holder - opens every page the team gets for it.
     *
     * @return array<string, string> url => content
     */
    public static function whatTheTeamGets(KernelBrowser $browser, string $teamMemberId, string $collectionId, string $organizationId, string $puzzleId): array
    {
        // @phpstan-ignore symfonyContainer.privateService (the test container exposes it)
        $database = $browser->getContainer()->get(Connection::class);
        $database->update('collection', ['organization_id' => $organizationId], ['id' => $collectionId]);
        $puzzleName = $database->fetchOne('SELECT name FROM puzzle WHERE id = :id', ['id' => $puzzleId]);
        assert(is_string($puzzleName));

        $browser->setServerParameters([]);
        $browser->restart();
        TestingLogin::asPlayer($browser, $teamMemberId);
        $pages = [];

        $urls = [
            '/en/collection/' . $collectionId,
            '/en/collection/' . $collectionId . '/organization',
            '/en/collection/' . $collectionId . '/add-puzzles?q=' . urlencode($puzzleName),
            '/en/collection/' . $collectionId . '/lend/' . $puzzleId,
        ];

        foreach ($urls as $url) {
            $browser->request('GET', $url);
            Assert::assertSame(200, $browser->getResponse()->getStatusCode(), $url);
            $pages[$url] = (string) $browser->getResponse()->getContent();
        }

        $editUrl = '/en/edit-collection/' . $collectionId . '?returnTo=detail';
        $browser->request('GET', $editUrl, server: ['HTTP_TURBO_FRAME' => 'modal-frame']);
        Assert::assertSame(200, $browser->getResponse()->getStatusCode(), $editUrl);
        $pages[$editUrl] = (string) $browser->getResponse()->getContent();

        Assert::assertStringContainsString('organization-collection-lend', $pages['/en/collection/' . $collectionId], 'No canary: the team member does not manage the collection.');

        return $pages;
    }
}
