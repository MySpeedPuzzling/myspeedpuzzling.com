<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Entity\CollectionViewer;
use SpeedPuzzling\Web\Exceptions\CollectionNotFound;
use SpeedPuzzling\Web\Exceptions\CollectionViewersLimitReached;
use SpeedPuzzling\Web\Message\BlockUser;
use SpeedPuzzling\Web\Message\ChangeCollectionViewerLevel;
use SpeedPuzzling\Web\Message\ShareCollectionWith;
use SpeedPuzzling\Web\Message\StopSharingCollectionWith;
use SpeedPuzzling\Web\Query\GetCollectionViewers;
use SpeedPuzzling\Web\Results\CollectionViewerOverview;
use SpeedPuzzling\Web\Services\CollectionPeople;
use SpeedPuzzling\Web\Tests\DataFixtures\CollectionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\CollectionLevel;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Sharing a collection with chosen people (docs/features/collections/home-collection/sharing.md).
 * PLAYER_WITH_STRIPE owns COLLECTION_STRIPE_TREFL; COLLECTION_PRIVATE belongs to PLAYER_REGULAR.
 */
final class CollectionSharingHandlersTest extends KernelTestCase
{
    private const string OWNER = PlayerFixture::PLAYER_WITH_STRIPE;
    private const string COLLECTION = CollectionFixture::COLLECTION_STRIPE_TREFL;

    private MessageBusInterface $messageBus;
    private GetCollectionViewers $getCollectionViewers;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->messageBus = self::getContainer()->get(MessageBusInterface::class);
        $this->getCollectionViewers = self::getContainer()->get(GetCollectionViewers::class);
    }

    public function testSharingAddsThePersonOnceForThatCollectionOnly(): void
    {
        $this->messageBus->dispatch(new ShareCollectionWith(self::OWNER, self::COLLECTION, PlayerFixture::PLAYER_ADMIN));
        $this->messageBus->dispatch(new ShareCollectionWith(self::OWNER, self::COLLECTION, PlayerFixture::PLAYER_ADMIN));

        self::assertSame([PlayerFixture::PLAYER_ADMIN], $this->viewersOf(self::COLLECTION));
        self::assertSame([], $this->viewersOf(null));
        self::assertSame(1, $this->getCollectionViewers->countOf(self::OWNER, self::COLLECTION));
    }

    /**
     * The collection form saves its people in the same submit: the same people again leave each one's level alone
     */
    public function testSavingTheSamePeopleKeepsTheirLevels(): void
    {
        $this->messageBus->dispatch(new ShareCollectionWith(self::OWNER, self::COLLECTION, PlayerFixture::PLAYER_ADMIN));
        $this->messageBus->dispatch(new ChangeCollectionViewerLevel(self::OWNER, self::COLLECTION, PlayerFixture::PLAYER_ADMIN, CollectionLevel::Manage));

        self::getContainer()->get(CollectionPeople::class)->save(self::OWNER, self::COLLECTION, [PlayerFixture::PLAYER_ADMIN, PlayerFixture::PLAYER_REGULAR]);
        $this->messageBus->dispatch(new ShareCollectionWith(self::OWNER, self::COLLECTION, PlayerFixture::PLAYER_ADMIN));

        $levels = self::getContainer()->get(Connection::class)->fetchAllKeyValue('SELECT viewer_id, level FROM collection_viewer WHERE collection_id = :id', ['id' => self::COLLECTION]);
        self::assertEqualsCanonicalizing([PlayerFixture::PLAYER_ADMIN => 'manage', PlayerFixture::PLAYER_REGULAR => 'see'], $levels);
    }

    public function testTheMainCollectionHasItsOwnList(): void
    {
        $this->messageBus->dispatch(new ShareCollectionWith(self::OWNER, null, PlayerFixture::PLAYER_ADMIN));
        $this->messageBus->dispatch(new ShareCollectionWith(self::OWNER, null, PlayerFixture::PLAYER_ADMIN));

        self::assertSame([PlayerFixture::PLAYER_ADMIN], $this->viewersOf(null));
        self::assertSame([], $this->viewersOf(self::COLLECTION));
        self::assertSame(['main' => 1], $this->getCollectionViewers->countsByCollectionOf(self::OWNER));
    }

    public function testNobodySharesWithThemselves(): void
    {
        $this->messageBus->dispatch(new ShareCollectionWith(self::OWNER, self::COLLECTION, self::OWNER));
        $this->messageBus->dispatch(new ShareCollectionWith(self::OWNER, null, self::OWNER));

        self::assertSame([], $this->viewersOf(self::COLLECTION));
        self::assertSame([], $this->viewersOf(null));
    }

    public function testAnotherOwnersCollectionIsNotFound(): void
    {
        // A 404 (UnwrapHttpExceptionMiddleware hands the HTTP exception itself to the controller)
        try {
            $this->messageBus->dispatch(new ShareCollectionWith(self::OWNER, CollectionFixture::COLLECTION_PRIVATE, PlayerFixture::PLAYER_ADMIN));
            self::fail('Sharing somebody else\'s collection was allowed.');
        } catch (CollectionNotFound) {
        }

        $rows = self::getContainer()->get(Connection::class)
            ->executeQuery('SELECT COUNT(*) FROM collection_viewer WHERE collection_id = :id', ['id' => CollectionFixture::COLLECTION_PRIVATE])
            ->fetchOne();
        self::assertSame(0, $rows);
    }

    public function testABlockDoesNotRefuseTheShareAndTheRowGrantsNothingWhileItStands(): void
    {
        $this->messageBus->dispatch(new BlockUser(PlayerFixture::PLAYER_ADMIN, self::OWNER));

        // Stored without an error - an admin-imposed block is never given away by a refusal
        $this->messageBus->dispatch(new ShareCollectionWith(self::OWNER, self::COLLECTION, PlayerFixture::PLAYER_ADMIN));

        self::assertSame([PlayerFixture::PLAYER_ADMIN], $this->viewersOf(self::COLLECTION));
    }

    public function testStopSharingRemovesThePersonAndIsIdempotent(): void
    {
        $this->messageBus->dispatch(new ShareCollectionWith(self::OWNER, self::COLLECTION, PlayerFixture::PLAYER_ADMIN));
        $this->messageBus->dispatch(new ShareCollectionWith(self::OWNER, null, PlayerFixture::PLAYER_ADMIN));

        $this->messageBus->dispatch(new StopSharingCollectionWith(self::OWNER, self::COLLECTION, PlayerFixture::PLAYER_ADMIN));
        $this->messageBus->dispatch(new StopSharingCollectionWith(self::OWNER, self::COLLECTION, PlayerFixture::PLAYER_ADMIN));

        self::assertSame([], $this->viewersOf(self::COLLECTION));
        self::assertSame([PlayerFixture::PLAYER_ADMIN], $this->viewersOf(null));
    }

    public function testTheListIsCappedPerCollection(): void
    {
        $database = self::getContainer()->get(Connection::class);
        $now = TestClock::SQL_NOW;
        $database->executeStatement(
            <<<SQL
INSERT INTO player (id, code, registered_at)
SELECT gen_random_uuid(), 'share' || n, {$now} FROM generate_series(1, :count) AS n
SQL,
            ['count' => CollectionViewer::MAX_PER_COLLECTION],
        );
        $database->executeStatement(
            "INSERT INTO collection_viewer (id, owner_id, collection_id, viewer_id, added_at) SELECT gen_random_uuid(), :owner, :collection, id, {$now} FROM player WHERE code LIKE 'share%'",
            ['owner' => self::OWNER, 'collection' => self::COLLECTION],
        );

        try {
            $this->messageBus->dispatch(new ShareCollectionWith(self::OWNER, self::COLLECTION, PlayerFixture::PLAYER_ADMIN));
            self::fail('The cap was not enforced.');
        } catch (HandlerFailedException $exception) {
            self::assertInstanceOf(CollectionViewersLimitReached::class, $exception->getPrevious());
        }

        // The main collection's list is a list of its own
        $this->messageBus->dispatch(new ShareCollectionWith(self::OWNER, null, PlayerFixture::PLAYER_ADMIN));
        self::assertSame([PlayerFixture::PLAYER_ADMIN], $this->viewersOf(null));
    }

    /**
     * @return list<string>
     */
    private function viewersOf(null|string $collectionId): array
    {
        return array_map(
            static fn (CollectionViewerOverview $viewer): string => $viewer->playerId,
            $this->getCollectionViewers->of(self::OWNER, $collectionId),
        );
    }
}
