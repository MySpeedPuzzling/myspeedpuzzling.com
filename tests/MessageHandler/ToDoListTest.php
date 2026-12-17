<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\AddPuzzleSolvingTime;
use SpeedPuzzling\Web\Message\AddPuzzleToCollection;
use SpeedPuzzling\Web\Message\AddPuzzleTracking;
use SpeedPuzzling\Web\Message\AddUnfinishedPuzzleSolvingTime;
use SpeedPuzzling\Web\Message\ApprovePuzzleMergeRequest;
use SpeedPuzzling\Web\Message\CopyPuzzlesToCollection;
use SpeedPuzzling\Web\Message\DeletePuzzleSolvingTime;
use SpeedPuzzling\Web\Message\EditPuzzleSolvingTime;
use SpeedPuzzling\Web\Message\MarkCollectionItemDone;
use SpeedPuzzling\Web\Message\MarkPuzzlesSolved;
use SpeedPuzzling\Web\Message\MovePuzzleToCollection;
use SpeedPuzzling\Web\Message\OpenCollectionItemAgain;
use SpeedPuzzling\Web\Message\RevertPuzzleMergeRequest;
use SpeedPuzzling\Web\Message\SettleToDoItems;
use SpeedPuzzling\Web\Message\SettleToDoList;
use SpeedPuzzling\Web\Message\EditCollection;
use SpeedPuzzling\Web\Value\CollectionType;
use SpeedPuzzling\Web\Value\CollectionVisibility;
use SpeedPuzzling\Web\Message\SubmitPuzzleMergeRequest;
use SpeedPuzzling\Web\Tests\DataFixtures\CollectionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\CollectionItemFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\ManufacturerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * A puzzle on a To do list is done once the player solves it, and follows the result from then on
 * (docs/features/collections/types-and-look.md "Done (To do, Ordered, Wishlist)"). COLLECTION_STRIPE_TREFL of PLAYER_WITH_STRIPE is
 * the To do list: ITEM_17 = PUZZLE_1000_04, there for 65 days, never solved by them.
 */
final class ToDoListTest extends KernelTestCase
{
    private const string PLAYER = PlayerFixture::PLAYER_WITH_STRIPE;
    private const string LIST = CollectionFixture::COLLECTION_STRIPE_TREFL;
    private const string ITEM = CollectionItemFixture::ITEM_17;
    private const string PUZZLE = PuzzleFixture::PUZZLE_1000_04;

    private MessageBusInterface $messageBus;
    private Connection $database;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->messageBus = self::getContainer()->get(MessageBusInterface::class);
        $this->database = self::getContainer()->get(Connection::class);
        $this->database->update('collection', ['type' => 'to_do'], ['id' => self::LIST]);
    }

    public function testAResultFinishesItAndTheItemFollowsIt(): void
    {
        $result = $this->solve(self::PUZZLE, 'today');
        self::assertNull($this->finishedBy(self::ITEM), 'Saving the result only queues the work');

        $this->settle();
        self::assertSame($result, $this->finishedBy(self::ITEM));
        self::assertSame(TestClock::sqlParameter(), $this->database->fetchOne('SELECT done_at FROM collection_item WHERE id = :id', ['id' => self::ITEM]));

        // Twice, or late: the same answer
        $this->messageBus->dispatch(new SettleToDoItems([$result]), [new ReceivedStamp('async')]);
        self::assertSame($result, $this->finishedBy(self::ITEM));

        // Its day turns out to be long before the puzzle came onto the list
        $this->edit($result, self::PUZZLE, '-1 year');
        self::assertNull($this->finishedBy(self::ITEM));

        $this->edit($result, self::PUZZLE, 'yesterday');
        self::assertSame($result, $this->finishedBy(self::ITEM));

        // Another puzzle was meant - PUZZLE_1000_05 is on the same list (ITEM_30)
        $this->edit($result, PuzzleFixture::PUZZLE_1000_05, 'yesterday');
        self::assertNull($this->finishedBy(self::ITEM));
        self::assertSame($result, $this->finishedBy(CollectionItemFixture::ITEM_30));

        $this->messageBus->dispatch(new DeletePuzzleSolvingTime(PlayerFixture::PLAYER_WITH_STRIPE_USER_ID, $result));
        $this->settle();
        self::assertNull($this->finishedBy(CollectionItemFixture::ITEM_30));
        self::assertFalse($this->isDone(CollectionItemFixture::ITEM_30));
    }

    /**
     * Decided 2026-12-17: a list switched to To do checks the results there are already - by the same rule, from the day
     * each puzzle came onto it. Queued; nothing of it in the request that switches.
     */
    public function testSwitchingAListToToDoChecksTheResultsThereAre(): void
    {
        $this->database->update('collection', ['type' => 'list'], ['id' => self::LIST]);
        $result = $this->solve(self::PUZZLE, '-3 days');
        $this->solve(PuzzleFixture::PUZZLE_1000_05, '-1 year');
        $this->settle();
        self::assertFalse($this->isDone(self::ITEM), 'Just a list: nothing is done');

        $this->switchTo(CollectionType::ToDo);
        self::assertFalse($this->isDone(self::ITEM), 'Switching only queues the work');

        $this->settle();
        self::assertSame($result, $this->finishedBy(self::ITEM));
        // Solved long before it came onto the list (ITEM_30, 65 days ago): not done
        self::assertFalse($this->isDone(CollectionItemFixture::ITEM_30));

        // Switched away and back: Done stays what the results say, nothing is queued twice for a type it had
        $this->switchTo(CollectionType::Practice);
        $this->switchTo(CollectionType::ToDo);
        $this->settle();
        self::assertSame($result, $this->finishedBy(self::ITEM));
    }

    public function testAnOldResultFinishesNothing(): void
    {
        $this->solve(self::PUZZLE, '-1 year');
        $this->settle();

        self::assertFalse($this->isDone(self::ITEM));
    }

    public function testTheSecondResultTakesOverFromADeletedOne(): void
    {
        $first = $this->solve(self::PUZZLE, '-3 days');
        $second = $this->solve(self::PUZZLE, 'today', '01:10:00');
        $this->settle();
        self::assertSame($first, $this->finishedBy(self::ITEM));

        $this->messageBus->dispatch(new DeletePuzzleSolvingTime(PlayerFixture::PLAYER_WITH_STRIPE_USER_ID, $first));
        $this->settle();
        self::assertSame($second, $this->finishedBy(self::ITEM));
    }

    public function testARelaxSolveAndABulkMarkCountAnUnfinishedPuzzleDoesNot(): void
    {
        $this->messageBus->dispatch(new AddUnfinishedPuzzleSolvingTime(
            timeId: Uuid::uuid7(),
            userId: PlayerFixture::PLAYER_WITH_STRIPE_USER_ID,
            puzzleId: self::PUZZLE,
            competitionId: CompetitionFixture::COMPETITION_CZECH_NATIONALS_2024,
            piecesPlaced: 400,
            totalTime: null,
            comment: null,
            finishedPuzzlesPhoto: null,
            groupPlayers: [],
            finishedAt: TestClock::now(),
            firstAttempt: false,
            unboxed: false,
            timeLimitMinutes: 90,
        ));
        $this->settle();
        self::assertFalse($this->isDone(self::ITEM));

        $this->messageBus->dispatch(new MarkPuzzlesSolved(self::PLAYER, [self::PUZZLE, PuzzleFixture::PUZZLE_1000_05]));
        $this->settle();
        self::assertTrue($this->isDone(self::ITEM));
        self::assertTrue($this->isDone(CollectionItemFixture::ITEM_30));
    }

    /**
     * "Relax" of the add form: no time, its own message
     */
    public function testARelaxSolveOfTheAddFormCounts(): void
    {
        $this->messageBus->dispatch(new AddPuzzleTracking(
            trackingId: $tracking = Uuid::uuid7(),
            userId: PlayerFixture::PLAYER_WITH_STRIPE_USER_ID,
            puzzleId: self::PUZZLE,
            comment: null,
            finishedPuzzlesPhoto: null,
            groupPlayers: [],
            finishedAt: TestClock::now(),
        ));
        $this->settle();

        self::assertSame($tracking->toString(), $this->finishedBy(self::ITEM));
    }

    public function testATeamMatesResultFinishesItForTheWholeTeam(): void
    {
        // Logged by somebody else, the list's owner is in the team
        $result = $this->solve(self::PUZZLE, 'today', groupPlayers: ['#' . $this->codeOf(self::PLAYER)], userId: PlayerFixture::PLAYER_REGULAR_USER_ID);
        $this->settle();
        self::assertSame($result, $this->finishedBy(self::ITEM));

        // Taken out of the team: it was not their solve
        $this->edit($result, self::PUZZLE, 'today', PlayerFixture::PLAYER_REGULAR_USER_ID);
        self::assertFalse($this->isDone(self::ITEM));
    }

    public function testByHandWinsOverResults(): void
    {
        $this->messageBus->dispatch(new MarkCollectionItemDone(self::ITEM, self::PLAYER));
        $result = $this->solve(self::PUZZLE, 'today');
        $this->settle();
        self::assertTrue($this->isDone(self::ITEM));
        self::assertNull($this->finishedBy(self::ITEM));

        $this->messageBus->dispatch(new DeletePuzzleSolvingTime(PlayerFixture::PLAYER_WITH_STRIPE_USER_ID, $result));
        $this->settle();
        self::assertTrue($this->isDone(self::ITEM));
    }

    public function testPutBackOnTheListItStaysThereUntilTheNextSolve(): void
    {
        // An hour ago, so that "put back now" is after it
        $result = $this->solve(self::PUZZLE, 'today');
        $this->database->update('puzzle_solving_time', ['tracked_at' => TestClock::now()->modify('-1 hour')->format('Y-m-d H:i:s')], ['id' => $result]);
        $this->settle();
        $this->messageBus->dispatch(new OpenCollectionItemAgain(self::ITEM, self::PLAYER));
        self::assertFalse($this->isDone(self::ITEM));

        // Its comment edited, nothing else
        $this->edit($result, self::PUZZLE, 'today');
        self::assertFalse($this->isDone(self::ITEM));

        $next = $this->solve(self::PUZZLE, 'today', '00:58:00');
        $this->settle();
        self::assertSame($next, $this->finishedBy(self::ITEM));
    }

    public function testAddedOnceMoreItIsOpenAgain(): void
    {
        $this->messageBus->dispatch(new MarkCollectionItemDone(self::ITEM, self::PLAYER));
        $this->messageBus->dispatch(new AddPuzzleToCollection(self::PLAYER, self::PUZZLE, self::LIST, null));

        self::assertFalse($this->isDone(self::ITEM));
    }

    public function testDoneIsOfOneList(): void
    {
        $own = CollectionFixture::COLLECTION_PUBLIC;
        $this->messageBus->dispatch(new MarkCollectionItemDone(self::ITEM, self::PLAYER));
        $this->messageBus->dispatch(new MarkCollectionItemDone(CollectionItemFixture::ITEM_30, self::PLAYER));

        // Copied elsewhere the copy is open, copied back (PUZZLE_1000_05 is in both) the done one is open again
        $this->messageBus->dispatch(new CopyPuzzlesToCollection(self::PLAYER, [self::PUZZLE], self::LIST, $own));
        self::assertSame(1, $this->database->fetchOne('SELECT COUNT(*) FROM collection_item WHERE collection_id = :own AND puzzle_id = :puzzle AND done_at IS NULL', ['own' => $own, 'puzzle' => self::PUZZLE]));
        self::assertTrue($this->isDone(self::ITEM));
        $this->messageBus->dispatch(new CopyPuzzlesToCollection(self::PLAYER, [PuzzleFixture::PUZZLE_1000_05], $own, self::LIST));
        self::assertFalse($this->isDone(CollectionItemFixture::ITEM_30));

        // Moved into the main collection it is simply there
        $this->messageBus->dispatch(new MovePuzzleToCollection(self::PLAYER, self::PUZZLE, self::LIST, null, null));
        self::assertFalse($this->isDone(self::ITEM));
    }

    public function testAMergedPuzzleKeepsWhatWasDoneAndTheRevertToo(): void
    {
        // Both puzzles of the merge on the list: the duplicate solved, the survivor not
        $this->messageBus->dispatch(new AddPuzzleToCollection(self::PLAYER, PuzzleFixture::PUZZLE_500_04, self::LIST, null));
        $this->messageBus->dispatch(new AddPuzzleToCollection(self::PLAYER, PuzzleFixture::PUZZLE_500_05, self::LIST, null));
        $result = $this->solve(PuzzleFixture::PUZZLE_500_05, 'today');
        $this->settle();

        $request = Uuid::uuid7()->toString();
        $this->messageBus->dispatch(new SubmitPuzzleMergeRequest($request, PuzzleFixture::PUZZLE_500_04, self::PLAYER, [PuzzleFixture::PUZZLE_500_05]));
        $this->messageBus->dispatch(new ApprovePuzzleMergeRequest(
            mergeRequestId: $request,
            reviewerId: PlayerFixture::PLAYER_ADMIN,
            survivorPuzzleId: PuzzleFixture::PUZZLE_500_04,
            mergedName: 'Merged',
            mergedEans: null,
            mergedBrandCodes: null,
            mergedPiecesCount: 500,
            mergedManufacturerId: ManufacturerFixture::MANUFACTURER_RAVENSBURGER,
            selectedImagePuzzleId: null,
        ));
        $this->settle();

        $onList = 'SELECT puzzle_id, done_by_result_id FROM collection_item WHERE collection_id = :list AND puzzle_id IN (:a, :b)';
        $puzzles = ['list' => self::LIST, 'a' => PuzzleFixture::PUZZLE_500_04, 'b' => PuzzleFixture::PUZZLE_500_05];
        self::assertSame([['puzzle_id' => PuzzleFixture::PUZZLE_500_04, 'done_by_result_id' => $result]], $this->database->fetchAllAssociative($onList, $puzzles));

        // The result goes back to its puzzle, so the survivor waits again
        self::getContainer()->get('doctrine')->getManager()->clear();
        $this->messageBus->dispatch(new RevertPuzzleMergeRequest($request, PlayerFixture::PLAYER_ADMIN, PuzzleFixture::PUZZLE_500_04, 'Two boxes'));
        $this->settle();
        self::assertSame([['puzzle_id' => PuzzleFixture::PUZZLE_500_04, 'done_by_result_id' => null]], $this->database->fetchAllAssociative($onList . ' AND puzzle_id = :a', $puzzles));
    }

    public function testOtherListsDoNotCare(): void
    {
        $this->database->update('collection', ['type' => 'practice'], ['id' => self::LIST]);
        $this->solve(self::PUZZLE, 'today');
        $this->settle();

        self::assertFalse($this->isDone(self::ITEM));
    }

    /**
     * @param array<string> $groupPlayers
     */
    private function solve(string $puzzleId, string $day, string $time = '01:20:00', array $groupPlayers = [], string $userId = PlayerFixture::PLAYER_WITH_STRIPE_USER_ID): string
    {
        $timeId = Uuid::uuid7();
        $this->messageBus->dispatch(new AddPuzzleSolvingTime(
            timeId: $timeId,
            userId: $userId,
            puzzleId: $puzzleId,
            competitionId: null,
            time: $time,
            comment: null,
            finishedPuzzlesPhoto: null,
            groupPlayers: $groupPlayers,
            finishedAt: TestClock::now()->modify($day)->setTime(0, 0),
            firstAttempt: false,
            unboxed: false,
        ));

        return $timeId->toString();
    }

    private function edit(string $result, string $puzzleId, string $day, string $userId = PlayerFixture::PLAYER_WITH_STRIPE_USER_ID): void
    {
        $this->messageBus->dispatch(new EditPuzzleSolvingTime(
            currentUserId: $userId,
            puzzleSolvingTimeId: $result,
            competitionId: null,
            time: '01:20:00',
            comment: 'Edited ' . $day,
            groupPlayers: [],
            finishedAt: TestClock::now()->modify($day)->setTime(0, 0),
            finishedPuzzlesPhoto: null,
            firstAttempt: false,
            unboxed: false,
            puzzleId: $puzzleId,
        ));
        $this->settle();
    }

    /**
     * Hands the queued SettleToDoItems over, as the consumer does
     */
    private function settle(): void
    {
        $transport = self::getContainer()->get('messenger.transport.async');
        assert($transport instanceof InMemoryTransport);

        foreach ($transport->getSent() as $envelope) {
            if ($envelope->getMessage() instanceof SettleToDoItems || $envelope->getMessage() instanceof SettleToDoList) {
                $this->messageBus->dispatch($envelope->getMessage(), [new ReceivedStamp('async')]);
            }
        }

        $transport->reset();
    }

    private function switchTo(CollectionType $type): void
    {
        $this->messageBus->dispatch(new EditCollection(
            collectionId: self::LIST,
            playerId: self::PLAYER,
            name: 'Trefl to do',
            description: null,
            visibility: CollectionVisibility::Private,
            type: $type,
            icon: null,
            color: null,
        ));
    }

    private function finishedBy(string $itemId): mixed
    {
        return $this->database->fetchOne('SELECT done_by_result_id FROM collection_item WHERE id = :id', ['id' => $itemId]);
    }

    private function isDone(string $itemId): mixed
    {
        return $this->database->fetchOne('SELECT done_at IS NOT NULL FROM collection_item WHERE id = :id', ['id' => $itemId]);
    }

    private function codeOf(string $playerId): string
    {
        $code = $this->database->fetchOne('SELECT code FROM player WHERE id = :id', ['id' => $playerId]);
        self::assertIsString($code);

        return $code;
    }
}
