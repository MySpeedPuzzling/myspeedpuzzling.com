<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\SharedCollection;

use Closure;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\CopyPhoto;
use SpeedPuzzling\Web\Exceptions\CollectionChangeNotAllowed;
use SpeedPuzzling\Web\Exceptions\CollectionNotFound;
use SpeedPuzzling\Web\Exceptions\OnlyOwnerRemovesPuzzle;
use SpeedPuzzling\Web\Exceptions\PuzzleNotFound;
use SpeedPuzzling\Web\Exceptions\PuzzleNotRevealedYet;
use SpeedPuzzling\Web\Message\AddPuzzleSolvingTime;
use SpeedPuzzling\Web\Message\AddPuzzleToCollection;
use SpeedPuzzling\Web\Message\AddPuzzleToSharedCollection;
use SpeedPuzzling\Web\Message\ApprovePuzzleMergeRequest;
use SpeedPuzzling\Web\Message\ChangeCollectionViewerLevel;
use SpeedPuzzling\Web\Message\CopyPuzzlesToCollection;
use SpeedPuzzling\Web\Message\CreateCollection;
use SpeedPuzzling\Web\Message\DeletePlayer;
use SpeedPuzzling\Web\Message\DeletePuzzleSolvingTime;
use SpeedPuzzling\Web\Message\MarkCollectionItemDone;
use SpeedPuzzling\Web\Message\MovePuzzlesToCollection;
use SpeedPuzzling\Web\Message\RemovePuzzleFromSharedCollection;
use SpeedPuzzling\Web\Message\RevertPuzzleMergeRequest;
use SpeedPuzzling\Web\Message\SettleToDoItems;
use SpeedPuzzling\Web\Message\SubmitPuzzleMergeRequest;
use SpeedPuzzling\Web\Query\GetGettingStartedProgress;
use SpeedPuzzling\Web\Query\GetPlayerProfile;
use SpeedPuzzling\Web\Query\GetWhoAddedPuzzles;
use SpeedPuzzling\Web\Repository\CollectionItemRepository;
use SpeedPuzzling\Web\Tests\DataFixtures\ManufacturerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\CollectionLevel;
use SpeedPuzzling\Web\Value\CollectionVisibility;
use SpeedPuzzling\Web\Value\CopyPhotoLimits;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * "Adding together" (docs/features/collections/types-and-look.md) through the handlers: CHOSEN, who has no membership, and
 * OTHER add to and remove from OWNER's list.
 */
final class AddingTogetherTest extends KernelTestCase
{
    private const string OWNER = SharedCollectionSetup::OWNER;
    private const string LIST = SharedCollectionSetup::LIST;
    private const string CHOSEN = PlayerFixture::PLAYER_WITH_FAVORITES;
    private const string OTHER = PlayerFixture::PLAYER_REGULAR;
    /** On the list, put there by the owner */
    private const string OWNERS = PuzzleFixture::PUZZLE_1000_04;
    private const string NEW = PuzzleFixture::PUZZLE_500_04;

    private MessageBusInterface $messageBus;
    private Connection $database;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->messageBus = self::getContainer()->get(MessageBusInterface::class);
        $this->database = self::getContainer()->get(Connection::class);
    }

    public function testEachLevelMayDoWhatItSays(): void
    {
        $this->share(self::OTHER, CollectionLevel::Manage);
        $this->add(self::OTHER, self::NEW);

        foreach ([null, CollectionLevel::See] as $level) {
            if ($level !== null) {
                $this->share(self::CHOSEN, $level);
            }

            $refusal = $level === null ? CollectionNotFound::class : CollectionChangeNotAllowed::class;
            $this->assertRefused($refusal, fn () => $this->add(self::CHOSEN, PuzzleFixture::PUZZLE_500_05));
            $this->assertRefused($refusal, fn () => $this->remove(self::CHOSEN, self::OWNERS));
        }

        $this->messageBus->dispatch(new ChangeCollectionViewerLevel(self::OWNER, self::LIST, self::CHOSEN, CollectionLevel::Add));
        $this->add(self::CHOSEN, PuzzleFixture::PUZZLE_500_05);
        $this->assertRefused(CollectionChangeNotAllowed::class, fn () => $this->remove(self::CHOSEN, self::OWNERS));
        $this->assertRefused(CollectionChangeNotAllowed::class, fn () => $this->remove(self::CHOSEN, self::NEW));
        $this->remove(self::CHOSEN, PuzzleFixture::PUZZLE_500_05);
        self::assertNull($this->item(PuzzleFixture::PUZZLE_500_05));

        $this->messageBus->dispatch(new ChangeCollectionViewerLevel(self::OWNER, self::LIST, self::CHOSEN, CollectionLevel::Manage));
        $this->remove(self::CHOSEN, self::OWNERS);
        $this->remove(self::CHOSEN, self::NEW);
        self::assertNull($this->item(self::OWNERS));
        self::assertNull($this->item(self::NEW));
        // Not there any more: nothing to do
        $this->remove(self::CHOSEN, self::NEW);
    }

    /**
     * @return iterable<string, array{Closure(Connection): mixed, class-string}>
     */
    public static function whatEndsIt(): iterable
    {
        yield 'private' => [static fn (Connection $database) => $database->update('collection', ['visibility' => 'private'], ['id' => self::LIST]), CollectionNotFound::class];
        yield 'public' => [static fn (Connection $database) => $database->update('collection', ['visibility' => 'public'], ['id' => self::LIST]), CollectionNotFound::class];
        yield 'taken off the list' => [static fn (Connection $database) => $database->delete('collection_viewer', ['viewer_id' => self::CHOSEN]), CollectionNotFound::class];
        yield 'blocked by the owner' => [static fn (Connection $database) => SharedCollectionSetup::block($database, self::OWNER, self::CHOSEN), CollectionNotFound::class];
        yield 'blocked the owner' => [static fn (Connection $database) => SharedCollectionSetup::block($database, self::CHOSEN, self::OWNER), CollectionNotFound::class];
        yield 'the owner became private' => [static fn (Connection $database) => $database->executeStatement('UPDATE player SET is_private = true WHERE id = :id', ['id' => self::OWNER]), CollectionNotFound::class];
        yield 'the owner is no member any more' => [static fn (Connection $database) => SharedCollectionSetup::endMembership($database), CollectionChangeNotAllowed::class];
    }

    /**
     * @param Closure(Connection): mixed $ends
     * @param class-string $refusal
     */
    #[DataProvider('whatEndsIt')]
    public function testTheRightEndsAtOnceAndWhatTheyAddedStays(Closure $ends, string $refusal): void
    {
        $this->share(self::CHOSEN, CollectionLevel::Manage);
        $this->add(self::CHOSEN, self::NEW);

        $ends($this->database);

        $this->assertRefused($refusal, fn () => $this->add(self::CHOSEN, PuzzleFixture::PUZZLE_500_05));
        $this->assertRefused($refusal, fn () => $this->remove(self::CHOSEN, self::NEW));
        self::assertSame(self::CHOSEN, $this->item(self::NEW)['added_by_id'] ?? null);
    }

    /**
     * The owner's list of puzzles they have: for them it is as if they had added it themselves - and for the person who did,
     * nothing happens anywhere.
     */
    public function testWhatAnAddDoesIsTheOwners(): void
    {
        $this->share(self::CHOSEN, CollectionLevel::Add);

        foreach ([self::OWNER, self::CHOSEN] as $playerId) {
            $this->database->executeStatement('DELETE FROM collection_item WHERE player_id = :player AND puzzle_id = :puzzle', ['player' => $playerId, 'puzzle' => self::NEW]);
            $this->database->executeStatement('DELETE FROM wish_list_item WHERE player_id = :player', ['player' => $playerId]);
            $this->database->insert('wish_list_item', ['id' => Uuid::uuid7()->toString(), 'player_id' => $playerId, 'puzzle_id' => self::NEW, 'remove_on_collection_add' => 'true', 'added_at' => TestClock::sqlParameter()]);
        }

        $ordered = Uuid::uuid7()->toString();
        $this->messageBus->dispatch(new CreateCollection($ordered, self::OWNER, 'On the way', null, CollectionVisibility::Private));
        $this->database->update('collection', ['type' => 'ordered'], ['id' => $ordered]);
        $this->messageBus->dispatch(new AddPuzzleToCollection(self::OWNER, self::NEW, $ordered, null));
        $before = [$this->footprintOf(self::CHOSEN), $this->footprintOf(self::OWNER)];

        $this->add(self::CHOSEN, self::NEW);

        $item = $this->item(self::NEW);
        self::assertSame([self::OWNER, self::CHOSEN, true, null], [$item['player_id'] ?? null, $item['added_by_id'] ?? null, $item['added_by_someone_else'] ?? null, $item['comment'] ?? null]);
        self::assertSame([self::CHOSEN], $this->database->fetchFirstColumn('SELECT player_id FROM wish_list_item WHERE puzzle_id = :puzzle AND player_id IN (:owner, :chosen)', ['puzzle' => self::NEW, 'owner' => self::OWNER, 'chosen' => self::CHOSEN]));
        self::assertNotNull(SharedCollectionSetup::item($this->database, self::NEW, $ordered)['done_at'] ?? null, 'The owner\'s order has arrived');
        // Nothing earned or announced by anybody: the owner did not add it, and nothing lands with the person who did
        self::assertSame($before[0], $this->footprintOf(self::CHOSEN));
        $after = $this->footprintOf(self::OWNER);
        self::assertSame(array_diff_key($before[1], ['collection_item' => 0]), array_diff_key($after, ['collection_item' => 0]));
        self::assertIsInt($before[1]['collection_item']);
        self::assertSame($before[1]['collection_item'] + 1, $after['collection_item']);

        // "Add a puzzle you own" of Getting started is ticked by the owner's own add alone
        $this->database->executeStatement('DELETE FROM collection_item WHERE player_id = :owner AND NOT added_by_someone_else', ['owner' => self::OWNER]);
        $profile = self::getContainer()->get(GetPlayerProfile::class)->byId(self::OWNER);
        self::assertFalse(self::getContainer()->get(GetGettingStartedProgress::class)->forPlayer($profile)->hasPuzzleInLibrary);
    }

    public function testTheSecondPersonChangesNothing(): void
    {
        $this->share(self::CHOSEN, CollectionLevel::Add);
        $this->share(self::OTHER, CollectionLevel::Add);
        $this->database->update('collection_item', ['comment' => 'From my sister'], ['collection_id' => self::LIST, 'puzzle_id' => self::OWNERS]);
        $owners = $this->item(self::OWNERS);

        $this->add(self::CHOSEN, self::OWNERS);
        self::assertSame($owners, $this->item(self::OWNERS));

        $this->add(self::CHOSEN, self::NEW);
        $this->add(self::OTHER, self::NEW);
        self::assertSame(self::CHOSEN, $this->item(self::NEW)['added_by_id'] ?? null);

        // Nor does the owner's own add, which may bring a comment
        $this->messageBus->dispatch(new AddPuzzleToCollection(self::OWNER, self::NEW, self::LIST, 'Lovely'));
        $after = $this->item(self::NEW);
        self::assertSame([self::CHOSEN, 'Lovely'], [$after['added_by_id'], $after['comment']]);
    }

    /**
     * @return iterable<string, array{CollectionLevel}>
     */
    public static function levelsThatAdd(): iterable
    {
        yield 'Can add' => [CollectionLevel::Add];
        yield 'Can manage' => [CollectionLevel::Manage];
    }

    #[DataProvider('levelsThatAdd')]
    public function testAFinishedPuzzleOpensAsANewOneAndGoesBackToTheOwnersDone(CollectionLevel $level): void
    {
        $this->database->update('collection', ['type' => 'to_do'], ['id' => self::LIST]);
        $this->share(self::CHOSEN, $level);
        $result = $this->solve();
        $this->settle();
        $done = $this->item(self::OWNERS);
        self::assertSame($result, $done['done_by_result_id'] ?? null);

        // Under Done it looks like a puzzle that is not there
        $this->remove(self::CHOSEN, self::OWNERS);
        self::assertSame($done, $this->item(self::OWNERS));

        $this->add(self::CHOSEN, self::OWNERS);
        $open = $this->item(self::OWNERS);
        self::assertSame([$done['id'], null, null, TestClock::sqlParameter(), self::CHOSEN], [$open['id'] ?? null, $open['done_at'] ?? null, $open['done_by_result_id'] ?? null, $open['open_since'] ?? null, $open['added_by_id'] ?? null]);

        $this->remove(self::CHOSEN, self::OWNERS);
        $back = $this->item(self::OWNERS);
        self::assertSame([$done['id'], $done['done_at'], $result, null, false, null], [$back['id'] ?? null, $back['done_at'] ?? null, $back['done_by_result_id'] ?? null, $back['added_by_id'] ?? null, $back['added_by_someone_else'] ?? null, $back['earlier_done_at'] ?? null]);
    }

    public function testAResultSavedMeanwhileSettlesTheReopenedPuzzle(): void
    {
        $this->database->update('collection', ['type' => 'to_do'], ['id' => self::LIST]);
        $this->share(self::CHOSEN, CollectionLevel::Add);
        $first = $this->solve('-3 days');
        $this->settle();
        $this->add(self::CHOSEN, self::OWNERS);
        $this->settlePuzzle($first);
        self::assertNull($this->item(self::OWNERS)['done_at'] ?? null, 'The old result finishes nothing once more');

        $second = $this->solve('today');
        $this->settle();
        self::assertSame($second, $this->item(self::OWNERS)['done_by_result_id'] ?? null);
        $this->remove(self::CHOSEN, self::OWNERS);
        self::assertSame($second, $this->item(self::OWNERS)['done_by_result_id'] ?? null);

        // The new one was a mistake: the puzzle waits again, and taken off it is the owner's old Done
        $this->delete($second);
        self::assertSame([null, self::CHOSEN], [$this->item(self::OWNERS)['done_at'] ?? null, $this->item(self::OWNERS)['added_by_id'] ?? null]);
        $this->remove(self::CHOSEN, self::OWNERS);
        self::assertSame($first, $this->item(self::OWNERS)['done_by_result_id'] ?? null);
    }

    public function testWithTheOldResultGoneThePuzzleWasTheOwnersOpenOneAllAlong(): void
    {
        $this->database->update('collection', ['type' => 'to_do'], ['id' => self::LIST]);
        $this->share(self::CHOSEN, CollectionLevel::Add);
        $result = $this->solve();
        $this->settle();
        $this->add(self::CHOSEN, self::OWNERS);

        $this->delete($result);

        $item = $this->item(self::OWNERS);
        self::assertSame([null, null, false, null], [$item['done_at'] ?? null, $item['added_by_id'] ?? null, $item['added_by_someone_else'] ?? null, $item['earlier_done_at'] ?? null]);
        $this->assertRefused(CollectionChangeNotAllowed::class, fn () => $this->remove(self::CHOSEN, self::OWNERS));
    }

    public function testAPuzzleThatWasTheOwnersIsNotDeletedWhenTheListStopsKeepingDone(): void
    {
        $this->database->update('collection', ['type' => 'to_do'], ['id' => self::LIST]);
        $this->share(self::CHOSEN, CollectionLevel::Add);
        $itemId = $this->item(self::OWNERS)['id'] ?? null;
        self::assertIsString($itemId);
        $this->messageBus->dispatch(new MarkCollectionItemDone($itemId, self::OWNER));
        $this->add(self::CHOSEN, self::OWNERS);
        $this->database->update('collection', ['type' => 'owned'], ['id' => self::LIST]);

        $this->assertRefused(OnlyOwnerRemovesPuzzle::class, fn () => $this->remove(self::CHOSEN, self::OWNERS));
        self::assertNotNull($this->item(self::OWNERS));
    }

    /**
     * Added while the page was open, on a puzzle the person added themselves: it still counts
     */
    public function testWhatTheOwnerKeepsPrivatelyWithAPuzzleKeepsItThere(): void
    {
        $this->share(self::CHOSEN, CollectionLevel::Add);
        $this->share(self::OTHER, CollectionLevel::Manage);
        $this->add(self::CHOSEN, self::NEW);
        $itemId = $this->item(self::NEW)['id'] ?? null;
        self::assertIsString($itemId);

        $this->database->update('collection_item', ['custom_values' => '{"' . Uuid::uuid7()->toString() . '": "Shelf 3"}'], ['id' => $itemId]);

        foreach ([self::CHOSEN, self::OTHER] as $playerId) {
            $this->assertRefused(OnlyOwnerRemovesPuzzle::class, fn () => $this->remove($playerId, self::NEW));
        }

        $this->database->update('collection_item', ['custom_values' => null], ['id' => $itemId]);
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->clear();
        $item = self::getContainer()->get(CollectionItemRepository::class)->get($itemId);
        $entityManager->persist(new CopyPhoto(Uuid::uuid7(), $item, CopyPhotoLimits::directoryOf(self::OWNER) . 'a.jpg', CopyPhotoLimits::directoryOf(self::OWNER) . 'a-thumb.jpg', 0, null, null, TestClock::now()));
        $entityManager->flush();

        foreach ([self::CHOSEN, self::OTHER] as $playerId) {
            $this->assertRefused(OnlyOwnerRemovesPuzzle::class, fn () => $this->remove($playerId, self::NEW));
        }

        self::assertNotNull($this->item(self::NEW));
    }

    /**
     * Decided 2026-12-17: the owner is not told, whatever the level - no row and nothing on its way
     */
    #[DataProvider('levelsThatAdd')]
    public function testNobodyIsNotifiedOfAnAddOrARemoval(CollectionLevel $level): void
    {
        $this->share(self::CHOSEN, $level);
        $this->share(self::OTHER, CollectionLevel::See);
        $transport = self::getContainer()->get('messenger.transport.async');
        assert($transport instanceof InMemoryTransport);
        $transport->reset();
        $before = $this->database->fetchOne('SELECT COUNT(*) FROM notification');

        $this->add(self::CHOSEN, self::NEW);
        self::assertNotNull($this->item(self::NEW));
        $this->remove(self::CHOSEN, self::NEW);
        self::assertNull($this->item(self::NEW));

        self::assertSame($before, $this->database->fetchOne('SELECT COUNT(*) FROM notification'));
        self::assertSame([], array_map(static fn (Envelope $envelope): string => $envelope->getMessage()::class, $transport->getSent()));
        self::assertEmailCount(0);
    }

    /**
     * A puzzle an event keeps secret: refused like one that is not there - and the person who knows it, because they prepare
     * the event with it, cannot give it away to the owner or the others on the list either
     */
    public function testASecretPuzzleIsNotAddedByAnybody(): void
    {
        $this->share(self::CHOSEN, CollectionLevel::Manage);
        $this->database->executeStatement('UPDATE puzzle SET approved = false, added_by_user_id = :other, hide_until = :until WHERE id = :id', [
            'other' => self::OTHER,
            'until' => TestClock::now()->modify('+1 day')->format('Y-m-d H:i:s'),
            'id' => self::NEW,
        ]);

        $this->assertRefused(PuzzleNotFound::class, fn () => $this->add(self::CHOSEN, self::NEW));

        $this->database->update('puzzle', ['added_by_user_id' => self::CHOSEN], ['id' => self::NEW]);
        $this->assertRefused(PuzzleNotRevealedYet::class, fn () => $this->add(self::CHOSEN, self::NEW));
        self::assertNull($this->item(self::NEW));
    }

    /**
     * "Former player" comes from what is stored on the puzzle - the owner's own adds have no person either
     */
    public function testADeletedAccountIsNotTheOwner(): void
    {
        $this->share(self::CHOSEN, CollectionLevel::Add);
        $this->add(self::CHOSEN, self::NEW);

        $this->messageBus->dispatch(new DeletePlayer(self::CHOSEN));

        $item = $this->item(self::NEW);
        self::assertSame([null, true], [$item['added_by_id'] ?? null, $item['added_by_someone_else'] ?? null]);
        $whoAdded = self::getContainer()->get(GetWhoAddedPuzzles::class)->inCollection(self::LIST, self::OWNER);
        self::assertCount(1, $whoAdded, 'The owner\'s own puzzles are nobody\'s add');
        self::assertTrue(array_first($whoAdded)->isFormer);
    }

    public function testWhatTheOwnerMovesOrCopiesIsTheirs(): void
    {
        $this->share(self::CHOSEN, CollectionLevel::Add);
        $this->add(self::CHOSEN, self::NEW);
        $target = Uuid::uuid7()->toString();
        $this->messageBus->dispatch(new CreateCollection($target, self::OWNER, 'Elsewhere', null, CollectionVisibility::Private));

        $this->messageBus->dispatch(new CopyPuzzlesToCollection(self::OWNER, [self::NEW], self::LIST, $target));
        self::assertFalse(SharedCollectionSetup::item($this->database, self::NEW, $target)['added_by_someone_else'] ?? null);
        self::assertTrue($this->item(self::NEW)['added_by_someone_else'] ?? null);

        $this->database->delete('collection_item', ['collection_id' => $target]);
        $this->messageBus->dispatch(new MovePuzzlesToCollection(self::OWNER, [self::NEW], self::LIST, $target));
        $moved = SharedCollectionSetup::item($this->database, self::NEW, $target);
        self::assertSame([null, false], [$moved['added_by_id'] ?? null, $moved['added_by_someone_else'] ?? null]);
    }

    public function testTwoMergedPuzzlesKeepThePersonOnlyWhenBothAreTheirs(): void
    {
        $this->share(self::CHOSEN, CollectionLevel::Add);
        $this->add(self::CHOSEN, PuzzleFixture::PUZZLE_500_04);
        $this->add(self::CHOSEN, PuzzleFixture::PUZZLE_500_05);
        $this->merge(PuzzleFixture::PUZZLE_500_04, PuzzleFixture::PUZZLE_500_05, 500);
        self::assertSame(self::CHOSEN, $this->item(PuzzleFixture::PUZZLE_500_04)['added_by_id'] ?? null);

        // PUZZLE_1000_05 is the owner's own
        $this->add(self::CHOSEN, PuzzleFixture::PUZZLE_1000_03);
        $this->merge(PuzzleFixture::PUZZLE_1000_03, PuzzleFixture::PUZZLE_1000_05, 1000);
        $item = $this->item(PuzzleFixture::PUZZLE_1000_03);
        self::assertSame([null, false], [$item['added_by_id'] ?? null, $item['added_by_someone_else'] ?? null]);
    }

    /**
     * A merge moves the item with who added it, and its revert moves the same item back
     */
    public function testAMergeAndItsRevertKeepWhoAddedThePuzzle(): void
    {
        $this->share(self::CHOSEN, CollectionLevel::Add);
        $this->add(self::CHOSEN, PuzzleFixture::PUZZLE_500_05);
        $itemId = $this->item(PuzzleFixture::PUZZLE_500_05)['id'] ?? null;

        $request = $this->merge(PuzzleFixture::PUZZLE_500_04, PuzzleFixture::PUZZLE_500_05, 500);
        $merged = $this->item(PuzzleFixture::PUZZLE_500_04);
        self::assertSame([$itemId, self::CHOSEN], [$merged['id'] ?? null, $merged['added_by_id'] ?? null]);

        $this->forgetWhatIsLoaded();
        $this->messageBus->dispatch(new RevertPuzzleMergeRequest($request, PlayerFixture::PLAYER_ADMIN, PuzzleFixture::PUZZLE_500_04, 'Two boxes'));
        $back = $this->item(PuzzleFixture::PUZZLE_500_05);
        self::assertSame([$itemId, self::CHOSEN, true], [$back['id'] ?? null, $back['added_by_id'] ?? null, $back['added_by_someone_else'] ?? null]);
        self::assertNull($this->item(PuzzleFixture::PUZZLE_500_04));
    }

    private function share(string $playerId, CollectionLevel $level): void
    {
        SharedCollectionSetup::share($this->database, $playerId, $level);
    }

    private function add(string $playerId, string $puzzleId): void
    {
        $this->forgetWhatIsLoaded();
        $this->messageBus->dispatch(new AddPuzzleToSharedCollection($playerId, self::LIST, $puzzleId));
    }

    private function remove(string $playerId, string $puzzleId): void
    {
        $this->forgetWhatIsLoaded();
        $this->messageBus->dispatch(new RemovePuzzleFromSharedCollection($playerId, self::LIST, $puzzleId));
    }

    /**
     * Every message comes in a request of its own - and the rows changed by hand above are read again
     */
    private function forgetWhatIsLoaded(): void
    {
        self::getContainer()->get(EntityManagerInterface::class)->clear();
    }

    /**
     * @return null|array<string, mixed>
     */
    private function item(string $puzzleId): null|array
    {
        return SharedCollectionSetup::item($this->database, $puzzleId);
    }

    /**
     * @param class-string $refusal
     * @param Closure(): mixed $attempt
     */
    private function assertRefused(string $refusal, Closure $attempt): void
    {
        try {
            $attempt();
        } catch (\Throwable $exception) {
            self::assertInstanceOf($refusal, $exception);

            return;
        }

        self::fail('Not refused: ' . $refusal);
    }

    /**
     * What a player has or earned, to see that nothing of it moved
     *
     * @return array<string, mixed>
     */
    private function footprintOf(string $playerId): array
    {
        $footprint = [];

        foreach (['collection_item' => 'player_id', 'badge' => 'player_id', 'xp_entry' => 'player_id', 'notification' => 'player_id', 'feed_event' => 'actor_id'] as $table => $column) {
            $footprint[$table] = $this->database->fetchOne("SELECT COUNT(*) FROM {$table} WHERE {$column} = :player", ['player' => $playerId]);
        }

        $footprint['player'] = $this->database->fetchAssociative('SELECT xp_total, karma FROM player WHERE id = :player', ['player' => $playerId]);

        return $footprint;
    }

    private function solve(string $day = 'today'): string
    {
        $timeId = Uuid::uuid7();
        $this->messageBus->dispatch(new AddPuzzleSolvingTime(
            timeId: $timeId,
            userId: PlayerFixture::PLAYER_WITH_STRIPE_USER_ID,
            puzzleId: self::OWNERS,
            competitionId: null,
            time: '01:2' . random_int(0, 9) . ':00',
            comment: null,
            finishedPuzzlesPhoto: null,
            groupPlayers: [],
            finishedAt: TestClock::now()->modify($day)->setTime(0, 0),
            firstAttempt: false,
            unboxed: false,
        ));

        return $timeId->toString();
    }

    private function delete(string $result): void
    {
        $this->messageBus->dispatch(new DeletePuzzleSolvingTime(PlayerFixture::PLAYER_WITH_STRIPE_USER_ID, $result));
        $this->settle();
    }

    private function settlePuzzle(string $result): void
    {
        $this->messageBus->dispatch(new SettleToDoItems([$result]), [new ReceivedStamp('async')]);
    }

    /**
     * Hands the queued SettleToDoItems over, as the consumer does
     */
    private function settle(): void
    {
        $transport = self::getContainer()->get('messenger.transport.async');
        assert($transport instanceof InMemoryTransport);

        foreach ($transport->getSent() as $envelope) {
            if ($envelope->getMessage() instanceof SettleToDoItems) {
                $this->messageBus->dispatch($envelope->getMessage(), [new ReceivedStamp('async')]);
            }
        }

        $transport->reset();
    }

    private function merge(string $survivor, string $merged, int $pieces): string
    {
        $request = Uuid::uuid7()->toString();
        $this->messageBus->dispatch(new SubmitPuzzleMergeRequest($request, $survivor, PlayerFixture::PLAYER_ADMIN, [$merged]));
        $this->messageBus->dispatch(new ApprovePuzzleMergeRequest(
            mergeRequestId: $request,
            reviewerId: PlayerFixture::PLAYER_ADMIN,
            survivorPuzzleId: $survivor,
            mergedName: 'Merged',
            mergedEans: null,
            mergedBrandCodes: null,
            mergedPiecesCount: $pieces,
            mergedManufacturerId: ManufacturerFixture::MANUFACTURER_RAVENSBURGER,
            selectedImagePuzzleId: null,
        ));

        return $request;
    }
}
