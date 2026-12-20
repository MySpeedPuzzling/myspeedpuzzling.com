<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Services\CollectionAccess;
use SpeedPuzzling\Web\Tests\DataFixtures\CollectionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OrganizationFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingViewer;
use SpeedPuzzling\Web\Value\CollectionVisibility;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * CollectionAccess (docs/features/collections/home-collection/sharing.md): PLAYER_WITH_STRIPE shares
 * COLLECTION_STRIPE_TREFL and her main collection with PLAYER_WITH_FAVORITES in setUp.
 */
final class CollectionAccessTest extends KernelTestCase
{
    private const string OWNER = PlayerFixture::PLAYER_WITH_STRIPE;
    private const string CHOSEN = PlayerFixture::PLAYER_WITH_FAVORITES;
    private const string COLLECTION = CollectionFixture::COLLECTION_STRIPE_TREFL;

    private CollectionAccess $access;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->access = self::getContainer()->get(CollectionAccess::class);

        $database = self::getContainer()->get(Connection::class);
        $database->executeStatement("UPDATE collection SET visibility = 'shared' WHERE id = :id", ['id' => self::COLLECTION]);
        $database->executeStatement("UPDATE player SET puzzle_collection_visibility = 'shared' WHERE id = :id", ['id' => self::OWNER]);
        foreach ([self::COLLECTION, null] as $collectionId) {
            $database->executeStatement(
                'INSERT INTO collection_viewer (id, owner_id, collection_id, viewer_id, added_at) VALUES (:id, :owner, :collection, :viewer, ' . TestClock::SQL_NOW . ')',
                ['id' => Uuid::uuid7()->toString(), 'owner' => self::OWNER, 'collection' => $collectionId, 'viewer' => self::CHOSEN],
            );
        }
    }

    public function testPublicIsForEverybodyAndAnythingElseNeedsASignedInViewer(): void
    {
        self::assertTrue($this->access->canView(self::OWNER, self::COLLECTION, CollectionVisibility::Public, null, true));
        self::assertFalse($this->access->canView(self::OWNER, self::COLLECTION, CollectionVisibility::Shared, null, true));
        self::assertFalse($this->access->canView(self::OWNER, null, CollectionVisibility::Private, null, true));
        self::assertFalse($this->access->hasShownSharedCollection());
    }

    public function testTheOwnerSeesEverythingOfTheirs(): void
    {
        $this->signIn(self::OWNER);

        self::assertTrue($this->access->canView(strtoupper(self::OWNER), self::COLLECTION, CollectionVisibility::Private, null, true));
        self::assertTrue($this->access->canView(self::OWNER, null, CollectionVisibility::Shared, null, true));
        self::assertFalse($this->access->hasShownSharedCollection());
    }

    public function testTheChosenViewerSeesOnlyWhileShared(): void
    {
        $this->signIn(self::CHOSEN);

        self::assertTrue($this->access->canView(self::OWNER, self::COLLECTION, CollectionVisibility::Shared, null, true));
        self::assertTrue($this->access->canView(self::OWNER, null, CollectionVisibility::Shared, null, true));
        self::assertTrue($this->access->hasShownSharedCollection());

        // The row outlives a switch to private - it grants nothing then
        self::assertFalse($this->access->canView(self::OWNER, self::COLLECTION, CollectionVisibility::Private, null, true));
        self::getContainer()->get(Connection::class)->executeStatement("UPDATE collection SET visibility = 'private' WHERE id = :id", ['id' => self::COLLECTION]);
        $this->access->reset();
        // ...even when a caller passes a stale "shared" - the set is built from what is stored
        self::assertFalse($this->access->canView(self::OWNER, self::COLLECTION, CollectionVisibility::Shared, null, true));
        self::assertTrue($this->access->canView(self::OWNER, null, CollectionVisibility::Shared, null, true));
        // Another collection of the same owner is not shared with them
        self::assertFalse($this->access->canView(self::OWNER, CollectionFixture::COLLECTION_PUBLIC, CollectionVisibility::Shared, null, true));
    }

    public function testAStrangerIsNeverLetIn(): void
    {
        $this->signIn(PlayerFixture::PLAYER_ADMIN);

        self::assertFalse($this->access->canView(self::OWNER, self::COLLECTION, CollectionVisibility::Shared, null, true));
        self::assertFalse($this->access->canView(self::OWNER, null, CollectionVisibility::Shared, null, true));
        self::assertFalse($this->access->hasShownSharedCollection());
    }

    public function testTheSetIsReadOnceARequest(): void
    {
        $this->signIn(self::CHOSEN);
        $database = self::getContainer()->get(Connection::class);

        self::assertTrue($this->access->canView(self::OWNER, self::COLLECTION, CollectionVisibility::Shared, null, true));
        $database->executeStatement('DELETE FROM collection_viewer WHERE viewer_id = :viewer', ['viewer' => self::CHOSEN]);

        // Memoised for the request...
        self::assertTrue($this->access->canView(self::OWNER, null, CollectionVisibility::Shared, null, true));

        // ...and forgotten by the reset between requests
        $this->access->reset();
        self::assertFalse($this->access->canView(self::OWNER, null, CollectionVisibility::Shared, null, true));
    }

    /**
     * FrankenPHP worker mode keeps the instance between requests: a viewer or a set that survived reset() would
     * show one player's shared collections to the next visitor.
     */
    public function testResetForgetsTheViewerAndTheFlag(): void
    {
        $this->signIn(self::CHOSEN);
        self::assertTrue($this->access->canView(self::OWNER, self::COLLECTION, CollectionVisibility::Shared, null, true));
        self::assertTrue($this->access->hasShownSharedCollection());

        TestingViewer::signOut(self::getContainer());
        $this->access->reset();

        self::assertNull($this->access->viewerId());
        self::assertFalse($this->access->hasShownSharedCollection());
        self::assertFalse($this->access->canView(self::OWNER, self::COLLECTION, CollectionVisibility::Shared, null, true));
    }

    public function testItIsRegisteredForTheResetBetweenRequests(): void
    {
        $resetter = self::getContainer()->get('services_resetter');

        $services = (fn (): array => iterator_to_array($this->resettableServices))->call($resetter);

        self::assertContains($this->access, $services, 'CollectionAccess must be reset between requests.');
    }

    public function testABlockInEitherDirectionOutranksTheChoice(): void
    {
        $database = self::getContainer()->get(Connection::class);

        foreach ([[self::OWNER, self::CHOSEN], [self::CHOSEN, self::OWNER]] as [$blocker, $blocked]) {
            $blockId = Uuid::uuid7()->toString();
            $database->executeStatement(
                "INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (:id, :blocker, :blocked, " . TestClock::SQL_NOW . ", 'self')",
                ['id' => $blockId, 'blocker' => $blocker, 'blocked' => $blocked],
            );

            $this->signIn(self::CHOSEN);
            self::assertFalse($this->access->canView(self::OWNER, self::COLLECTION, CollectionVisibility::Shared, null, true));
            self::assertFalse($this->access->canView(self::OWNER, null, CollectionVisibility::Shared, null, true));

            $database->executeStatement('DELETE FROM user_block WHERE id = :id', ['id' => $blockId]);
        }

        // Unblocking brings the choice back - a block never deletes it
        $this->signIn(self::CHOSEN);
        self::assertTrue($this->access->canView(self::OWNER, self::COLLECTION, CollectionVisibility::Shared, null, true));
    }

    public function testAPrivateOwnerLetsInOnlyViewersOnTheProfileAllowList(): void
    {
        $database = self::getContainer()->get(Connection::class);
        $database->executeStatement('UPDATE player SET is_private = true WHERE id = :id', ['id' => self::OWNER]);

        $this->signIn(self::CHOSEN);
        self::assertFalse($this->access->canView(self::OWNER, self::COLLECTION, CollectionVisibility::Shared, null, true));

        $database->executeStatement(
            'INSERT INTO private_profile_viewer (id, owner_id, viewer_id, added_at) VALUES (:id, :owner, :viewer, ' . TestClock::SQL_NOW . ')',
            ['id' => Uuid::uuid7()->toString(), 'owner' => self::OWNER, 'viewer' => self::CHOSEN],
        );

        $this->signIn(self::CHOSEN);
        self::assertTrue($this->access->canView(self::OWNER, self::COLLECTION, CollectionVisibility::Shared, null, true));
    }

    /**
     * An organization's collection (docs/features/collections/organization-collections.md O12): its team always sees
     * it, anybody else only while the organization is publicly visible - then the collection's own visibility decides
     */
    public function testAnOrganizationsCollectionFollowsTheOrganizationAndItsTeamAlwaysSeesIt(): void
    {
        $organization = OrganizationFixture::ORGANIZATION_RIVERBEND;

        self::assertTrue($this->access->canView(self::OWNER, self::COLLECTION, CollectionVisibility::Public, $organization, true));
        self::assertFalse($this->access->canView(self::OWNER, self::COLLECTION, CollectionVisibility::Public, $organization, false));
        self::assertFalse($this->access->canView(self::OWNER, self::COLLECTION, CollectionVisibility::Private, $organization, true));

        // PLAYER_WITH_FAVORITES maintains the organization
        $this->signIn(self::CHOSEN);
        self::assertTrue($this->access->canView(self::OWNER, self::COLLECTION, CollectionVisibility::Private, $organization, false));
        self::assertTrue($this->access->canAdd(self::OWNER, self::COLLECTION, CollectionVisibility::Private, $organization));

        $this->signIn(PlayerFixture::PLAYER_REGULAR);
        self::assertFalse($this->access->canView(self::OWNER, self::COLLECTION, CollectionVisibility::Private, $organization, true));
        self::assertFalse($this->access->canAdd(self::OWNER, self::COLLECTION, CollectionVisibility::Public, $organization));
    }

    private function signIn(string $playerId): void
    {
        TestingViewer::signIn(self::getContainer(), $playerId);
        $this->access->reset();
    }
}
