<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Query;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\ListCanNotBeShared;
use SpeedPuzzling\Web\Query\GetCollectionsSharedWithViewer;
use SpeedPuzzling\Web\Query\GetPlayerCollections;
use SpeedPuzzling\Web\Query\GetPlayerCollectionsWithCounts;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Results\CollectionOverview;
use SpeedPuzzling\Web\Results\CollectionOverviewWithCount;
use SpeedPuzzling\Web\Services\CollectionAccess;
use SpeedPuzzling\Web\Tests\DataFixtures\CollectionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingViewer;
use SpeedPuzzling\Web\Value\CollectionVisibility;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The readers of "Only people I choose" (docs/features/collections/home-collection/sharing.md). PLAYER_WITH_STRIPE
 * owns COLLECTION_PUBLIC (public) and COLLECTION_STRIPE_TREFL, made shared with PLAYER_WITH_FAVORITES in setUp.
 */
final class SharedCollectionQueriesTest extends KernelTestCase
{
    private const string OWNER = PlayerFixture::PLAYER_WITH_STRIPE;
    private const string CHOSEN = PlayerFixture::PLAYER_WITH_FAVORITES;
    private const string SHARED = CollectionFixture::COLLECTION_STRIPE_TREFL;

    protected function setUp(): void
    {
        self::bootKernel();
        $database = self::getContainer()->get(Connection::class);
        $database->executeStatement("UPDATE collection SET visibility = 'shared' WHERE id = :id", ['id' => self::SHARED]);
        $database->executeStatement(
            'INSERT INTO collection_viewer (id, owner_id, collection_id, viewer_id, added_at) VALUES (:id, :owner, :collection, :viewer, ' . TestClock::SQL_NOW . ')',
            ['id' => Uuid::uuid7()->toString(), 'owner' => self::OWNER, 'collection' => self::SHARED, 'viewer' => self::CHOSEN],
        );
    }

    public function testTheLibraryListsForTheViewer(): void
    {
        // A guest: public only, nothing flagged
        self::assertSame([CollectionFixture::COLLECTION_PUBLIC], $this->listedCustomIds());
        self::assertFalse($this->access()->hasShownSharedCollection());

        $this->signIn(PlayerFixture::PLAYER_ADMIN);
        self::assertSame([CollectionFixture::COLLECTION_PUBLIC], $this->listedCustomIds());

        $this->signIn(self::CHOSEN);
        self::assertEqualsCanonicalizing([CollectionFixture::COLLECTION_PUBLIC, self::SHARED], $this->listedCustomIds());
        self::assertTrue($this->access()->hasShownSharedCollection());

        $this->signIn(self::OWNER);
        $all = array_map(
            static fn (CollectionOverviewWithCount $collection): null|string => $collection->collectionId,
            self::getContainer()->get(GetPlayerCollectionsWithCounts::class)->byPlayerId(self::OWNER),
        );
        self::assertEqualsCanonicalizing($all, $this->listedCustomIds());
    }

    public function testTheCollectionPickerListForTheViewerKeepsTheSameRule(): void
    {
        $query = self::getContainer()->get(GetPlayerCollections::class);
        $ids = static fn (): array => array_values(array_map(
            static fn (CollectionOverview $collection): null|string => $collection->collectionId,
            $query->byPlayerIdForViewer(self::OWNER),
        ));

        self::assertNotContains(self::SHARED, $ids());

        $this->signIn(self::CHOSEN);
        self::assertContains(self::SHARED, $ids());
    }

    public function testSharedWithYouListsWhatTheViewerMayOpenNow(): void
    {
        $query = self::getContainer()->get(GetCollectionsSharedWithViewer::class);
        $database = self::getContainer()->get(Connection::class);

        $shared = $query->forViewer(self::CHOSEN);
        self::assertCount(1, $shared);
        self::assertSame(self::SHARED, $shared[0]->collectionId);
        self::assertSame(self::OWNER, $shared[0]->ownerId);
        self::assertSame(PlayerFixture::PLAYER_WITH_STRIPE_NAME, $shared[0]->ownerName);
        self::assertGreaterThan(0, $shared[0]->itemCount);

        self::assertSame([], $query->forViewer(PlayerFixture::PLAYER_ADMIN));
        self::assertSame([], $query->forViewer('not-a-uuid'));

        // The main collection joins the list once it is shared too, with its own count
        $database->executeStatement("UPDATE player SET puzzle_collection_visibility = 'shared' WHERE id = :id", ['id' => self::OWNER]);
        $database->executeStatement(
            'INSERT INTO collection_viewer (id, owner_id, collection_id, viewer_id, added_at) VALUES (:id, :owner, NULL, :viewer, ' . TestClock::SQL_NOW . " + INTERVAL '1 minute')",
            ['id' => Uuid::uuid7()->toString(), 'owner' => self::OWNER, 'viewer' => self::CHOSEN],
        );
        $shared = $query->forViewer(self::CHOSEN);
        self::assertCount(2, $shared);
        self::assertNull($shared[0]->collectionId, 'Newest share first');
        self::assertNull($shared[0]->collectionName);

        // Switched away from shared: the row stays, the list forgets it
        $database->executeStatement("UPDATE collection SET visibility = 'public' WHERE id = :id", ['id' => self::SHARED]);
        self::assertCount(1, $query->forViewer(self::CHOSEN));
    }

    public function testTheFourListsRefuseShared(): void
    {
        $player = self::getContainer()->get(PlayerRepository::class)->get(self::OWNER);
        $player->changePuzzleCollectionVisibility(CollectionVisibility::Shared);

        $changes = [
            static fn () => $player->changeUnsolvedPuzzlesVisibility(CollectionVisibility::Shared),
            static fn () => $player->changeWishListVisibility(CollectionVisibility::Shared),
            static fn () => $player->changeLendBorrowListVisibility(CollectionVisibility::Shared),
            static fn () => $player->changeSolvedPuzzlesVisibility(CollectionVisibility::Shared),
        ];

        foreach ($changes as $change) {
            try {
                $change();
                self::fail('A list without a sharing page accepted "shared".');
            } catch (ListCanNotBeShared) {
            }
        }

        self::assertSame(CollectionVisibility::Shared, $player->puzzleCollectionVisibility);
    }

    /**
     * @return list<null|string>
     */
    private function listedCustomIds(): array
    {
        return array_values(array_map(
            static fn (CollectionOverviewWithCount $collection): null|string => $collection->collectionId,
            self::getContainer()->get(GetPlayerCollectionsWithCounts::class)->byPlayerIdForViewer(self::OWNER),
        ));
    }

    private function signIn(string $playerId): void
    {
        TestingViewer::signIn(self::getContainer(), $playerId);
        $this->access()->reset();
    }

    private function access(): CollectionAccess
    {
        return self::getContainer()->get(CollectionAccess::class);
    }
}
