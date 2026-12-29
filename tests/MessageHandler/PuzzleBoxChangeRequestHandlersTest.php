<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\PuzzleBoxChangeRequest;
use SpeedPuzzling\Web\Exceptions\InvalidPuzzleBox;
use SpeedPuzzling\Web\Exceptions\PuzzleBoxChangeRequestAlreadyDecided;
use SpeedPuzzling\Web\Exceptions\PuzzleBoxChangeRequestNotFound;
use SpeedPuzzling\Web\Exceptions\PuzzleBoxChangeSaysNothingNew;
use SpeedPuzzling\Web\Exceptions\PuzzleBoxChangeWaitsAlready;
use SpeedPuzzling\Web\Exceptions\PuzzleIsStillSecret;
use SpeedPuzzling\Web\Exceptions\PuzzleNotFound;
use SpeedPuzzling\Web\Exceptions\TooManyWaitingPuzzleBoxChanges;
use SpeedPuzzling\Web\Message\ApprovePuzzleBoxChangeRequest;
use SpeedPuzzling\Web\Message\ApprovePuzzleMergeRequest;
use SpeedPuzzling\Web\Message\CloseOutdatedPuzzleBoxChangeRequests;
use SpeedPuzzling\Web\Message\DeclinePuzzleBoxChangeRequest;
use SpeedPuzzling\Web\Message\DeletePuzzleBox;
use SpeedPuzzling\Web\Message\EditPuzzleBox;
use SpeedPuzzling\Web\Message\SplitPuzzleBox;
use SpeedPuzzling\Web\Message\SubmitPuzzleBoxChangeRequest;
use SpeedPuzzling\Web\Message\SubmitPuzzleMergeRequest;
use SpeedPuzzling\Web\Message\SuggestPuzzleBox;
use SpeedPuzzling\Web\Message\WithdrawPuzzleBoxChangeRequest;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\PuzzleBoxChangeRequestRepository;
use SpeedPuzzling\Web\Repository\PuzzleBoxRepository;
use SpeedPuzzling\Web\Repository\PuzzleRepository;
use SpeedPuzzling\Web\Services\PuzzleBoxes\PuzzleBoxChangeRequests;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\PuzzleBoxSeeding;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\PuzzleBoxChangeOutdatedReason;
use SpeedPuzzling\Web\Value\PuzzleBoxNames;
use SpeedPuzzling\Web\Value\PuzzleBoxPlace;
use SpeedPuzzling\Web\Value\PuzzleBoxProposal;
use SpeedPuzzling\Web\Value\PuzzleName;
use SpeedPuzzling\Web\Value\PuzzleNames;
use SpeedPuzzling\Web\Value\PuzzleReportStatus;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * "Suggest a change" of a box: sending, the answers, and what closes one by itself (docs/features/multi-box/README.md
 * "part 8"). The box is A and B unless a test says otherwise.
 */
final class PuzzleBoxChangeRequestHandlersTest extends KernelTestCase
{
    private const string A = PuzzleFixture::PUZZLE_500_01;
    private const string B = PuzzleFixture::PUZZLE_500_02;
    private const string C = PuzzleFixture::PUZZLE_500_03;
    private const string D = PuzzleFixture::PUZZLE_500_04;
    private const string E = PuzzleFixture::PUZZLE_500_05;

    private const string PLAYER = PlayerFixture::PLAYER_REGULAR;
    private const string ANOTHER_PLAYER = PlayerFixture::PLAYER_WITH_FAVORITES;

    private MessageBusInterface $messageBus;
    private EntityManagerInterface $entityManager;
    private Connection $database;
    private PuzzleBoxChangeRequestRepository $requests;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $this->messageBus = $container->get(MessageBusInterface::class);
        $this->entityManager = $container->get(EntityManagerInterface::class);
        $this->database = $container->get(Connection::class);
        $this->requests = $container->get(PuzzleBoxChangeRequestRepository::class);
    }

    public function testASuggestionKeepsWhatWasSuggestedAndWhatTheBoxWas(): void
    {
        $boxId = PuzzleBoxSeeding::box($this->messageBus, [self::A, self::B]);

        $id = $this->suggest($boxId, name: ' Happy  Days 6 ', others: [new PuzzleName('Glückliche Tage', 'de')], puzzlesCount: 3, toAdd: [new PuzzleBoxPlace(self::C, ' Day 3 ')], toRemove: [self::A]);

        $request = $this->request($id);
        self::assertSame(PuzzleReportStatus::Pending, $request->status);
        self::assertSame('Happy Days', $request->boxName);
        self::assertSame('Happy Days 6', $request->proposedName);
        self::assertSame([['name' => 'Glückliche Tage', 'language' => 'de']], PuzzleNames::fromArray($request->proposedAlternativeNames ?? [])->toArray());
        self::assertSame(3, $request->proposedPuzzlesCount);
        self::assertEquals([new PuzzleBoxPlace(self::C, 'Day 3')], $request->proposal()->toAdd);
        self::assertSame([self::A], $request->puzzlesToRemove);
        self::assertSame('Happy Days', $request->originalNames()->name);
        self::assertSame(2, $request->original['puzzlesCount']);
    }

    public function testNothingNewIsNotFiled(): void
    {
        $boxId = PuzzleBoxSeeding::box($this->messageBus, [self::A, self::B]);

        // Sent as it was, a puzzle that is in, one that is not there to be taken out
        foreach ([[], ['name' => 'Happy Days', 'puzzlesCount' => 2], ['toAdd' => [new PuzzleBoxPlace(self::A)]], ['toRemove' => [self::C]]] as $suggested) {
            $this->assertRefused(PuzzleBoxChangeSaysNothingNew::class, fn () => $this->suggest($boxId, ...$suggested));
        }

        self::assertSame([], $this->requests->pending());
    }

    /**
     * Somebody renamed the box while the window was open: the player never asked for the old name
     */
    public function testWhatThePlayerLeftAloneIsNotSuggested(): void
    {
        $boxId = PuzzleBoxSeeding::box($this->messageBus, [self::A, self::B], 'Happy Days 6');

        $id = $this->suggest($boxId, name: 'Happy Days', shown: new PuzzleBoxNames('Happy Days'), puzzlesCount: 4);

        self::assertNull($this->request($id)->proposedName);
        self::assertSame(4, $this->request($id)->proposedPuzzlesCount);
    }

    public function testWhatWaitsAlreadyIsNotFiledAgain(): void
    {
        $boxId = PuzzleBoxSeeding::box($this->messageBus, [self::A, self::B]);
        $this->suggest($boxId, name: 'Happy Days 6', toAdd: [new PuzzleBoxPlace(self::C)]);

        // Also from somebody else, and the first one keeps it
        $this->assertRefused(PuzzleBoxChangeWaitsAlready::class, fn () => $this->suggest($boxId, name: 'Happy Days 6', playerId: self::ANOTHER_PLAYER));

        $leftOut = $this->send($boxId, $id = Uuid::uuid7()->toString(), name: 'Happy Days 6', puzzlesCount: 4, toAdd: [new PuzzleBoxPlace(self::C), new PuzzleBoxPlace(self::D)], playerId: self::ANOTHER_PLAYER);
        self::assertSame('Happy Days 6', $leftOut->name);
        self::assertEquals([new PuzzleBoxPlace(self::C)], $leftOut->toAdd);
        self::assertNull($this->request($id)->proposedName);
        self::assertSame(4, $this->request($id)->proposedPuzzlesCount);
        self::assertEquals([new PuzzleBoxPlace(self::D)], $this->request($id)->proposal()->toAdd);

        // Another name waits next to the first one
        $this->suggest($boxId, name: 'Happy Days No6', playerId: self::ANOTHER_PLAYER);
        self::assertCount(3, $this->requests->pending());
    }

    public function testACardThatAsksTheSameIsEnough(): void
    {
        $boxId = PuzzleBoxSeeding::box($this->messageBus, [self::A, self::B]);
        $this->messageBus->dispatch(new SuggestPuzzleBox(self::ANOTHER_PLAYER, [self::B, self::C]));
        $this->messageBus->dispatch(new SuggestPuzzleBox(self::ANOTHER_PLAYER, [self::D, self::E]));

        $this->assertRefused(PuzzleBoxChangeWaitsAlready::class, fn () => $this->suggest($boxId, toAdd: [new PuzzleBoxPlace(self::C)]));
        // That card is about another box
        $this->suggest($boxId, toAdd: [new PuzzleBoxPlace(self::D)]);
        self::assertCount(1, $this->requests->pending());
    }

    public function testFivePerPersonAndBoxAndNoLimitForModerators(): void
    {
        $boxId = PuzzleBoxSeeding::box($this->messageBus, [self::A, self::B]);
        $otherBoxId = PuzzleBoxSeeding::box($this->messageBus, [self::C, self::D], 'Another');

        foreach (range(1, TooManyWaitingPuzzleBoxChanges::MAX) as $number) {
            self::assertTrue($this->hasRoom($boxId, self::PLAYER));
            $this->suggest($boxId, name: 'Name ' . $number);
        }

        self::assertFalse($this->hasRoom($boxId, self::PLAYER), 'the window knows it before anybody fills it in');
        self::assertTrue($this->hasRoom($otherBoxId, self::PLAYER));
        self::assertTrue($this->hasRoom($boxId, self::ANOTHER_PLAYER));
        $this->assertRefused(TooManyWaitingPuzzleBoxChanges::class, fn () => $this->suggest($boxId, name: 'Name 6'));
        // What waits already has nothing to wait for
        $this->assertRefused(PuzzleBoxChangeWaitsAlready::class, fn () => $this->suggest($boxId, name: 'Name 5'));

        foreach (range(11, 11 + TooManyWaitingPuzzleBoxChanges::MAX) as $number) {
            $this->suggest($boxId, name: 'Name ' . $number, playerId: PlayerFixture::PLAYER_ADMIN);
        }

        self::assertTrue($this->hasRoom($boxId, PlayerFixture::PLAYER_ADMIN));
    }

    public function testApprovedAsSuggested(): void
    {
        $boxId = PuzzleBoxSeeding::box($this->messageBus, [self::A, self::B]);
        $id = $this->suggest($boxId, name: 'Happy Days 6', toAdd: [new PuzzleBoxPlace(self::C, 'Day 3')]);

        $this->approve($id, 'Happy Days 6', [new PuzzleBoxPlace(self::A), new PuzzleBoxPlace(self::B), new PuzzleBoxPlace(self::C, 'Day 3')], 3);

        $request = $this->request($id);
        self::assertSame(PuzzleReportStatus::Approved, $request->status, 'not closed as done by its own change');
        self::assertSame(PlayerFixture::PLAYER_ADMIN, $request->decidedById?->toString());
        $wentIn = $request->wentIn();
        self::assertNotNull($wentIn);
        self::assertFalse($wentIn->withChanges);
        self::assertSame('Happy Days 6', $wentIn->name);
        self::assertEquals([new PuzzleBoxPlace(self::C, 'Day 3')], $wentIn->added);
        self::assertSame('Happy Days 6', $this->database->fetchOne('SELECT name FROM puzzle_box WHERE id = :id', ['id' => $boxId]));
        self::assertSame($id, $this->database->fetchOne("SELECT details->>'changeRequestId' FROM puzzle_moderation_decision WHERE action = 'box_edited'"));

        $this->assertRefused(PuzzleBoxChangeRequestAlreadyDecided::class, fn () => $this->decline($id));
    }

    public function testApprovedWithChangesKeepsWhatWentIn(): void
    {
        $boxId = PuzzleBoxSeeding::box($this->messageBus, [self::A, self::B]);
        $id = $this->suggest($boxId, name: 'happy days no 6', puzzlesCount: 5, toAdd: [new PuzzleBoxPlace(self::C)]);

        $this->approve($id, 'Happy Days No6', [new PuzzleBoxPlace(self::A), new PuzzleBoxPlace(self::B)], 2);

        $wentIn = $this->request($id)->wentIn();
        self::assertNotNull($wentIn);
        self::assertTrue($wentIn->withChanges);
        self::assertSame('Happy Days No6', $wentIn->name);
        self::assertNull($wentIn->puzzlesCount);
        self::assertSame([], $wentIn->added);
    }

    public function testApprovingWithNothingOfItInTheBoxChangesNothing(): void
    {
        $boxId = PuzzleBoxSeeding::box($this->messageBus, [self::A, self::B]);
        $id = $this->suggest($boxId, name: 'Happy Days 6');

        $this->assertRefused(InvalidPuzzleBox::class, fn () => $this->approve($id, 'Happy Days', [new PuzzleBoxPlace(self::A), new PuzzleBoxPlace(self::B)], 3));

        self::assertTrue($this->request($id)->isPending());
        self::assertSame(2, $this->database->fetchOne('SELECT puzzles_count FROM puzzle_box WHERE id = :id', ['id' => $boxId]));
    }

    public function testApprovingWhatTheBoxHasByNowIsNobodysApproval(): void
    {
        $boxId = PuzzleBoxSeeding::box($this->messageBus, [self::A, self::B]);
        $id = $this->suggest($boxId, name: 'Happy Days 6');
        $this->database->executeStatement("UPDATE puzzle_box SET name = 'Happy Days 6' WHERE id = :id", ['id' => $boxId]);
        $this->entityManager->clear();

        $this->approve($id, 'Happy Days 6', [new PuzzleBoxPlace(self::A), new PuzzleBoxPlace(self::B)], 2);

        $this->assertClosed($id, PuzzleBoxChangeOutdatedReason::AlreadyApplied);
    }

    public function testDecliningLeavesTheBoxAndSaysWhy(): void
    {
        $boxId = PuzzleBoxSeeding::box($this->messageBus, [self::A, self::B]);
        $id = $this->suggest($boxId, toRemove: [self::B]);

        $this->decline($id);

        $request = $this->request($id);
        self::assertSame(PuzzleReportStatus::Rejected, $request->status);
        self::assertSame('Both are on the lid', $request->rejectionReason);
        self::assertSame([self::A, self::B], $this->puzzlesIn($boxId));
        self::assertSame('Both are on the lid', $this->database->fetchOne("SELECT note FROM puzzle_moderation_decision WHERE action = 'box_change_declined' AND details->>'changeRequestId' = :id", ['id' => $id]));
    }

    public function testOnlyOnesOwnIsTakenBackAndOnlyWhileItWaits(): void
    {
        $boxId = PuzzleBoxSeeding::box($this->messageBus, [self::A, self::B]);
        $id = $this->suggest($boxId, name: 'Happy Days 6');

        $this->assertRefused(PuzzleBoxChangeRequestNotFound::class, fn () => $this->messageBus->dispatch(new WithdrawPuzzleBoxChangeRequest($id, self::ANOTHER_PLAYER)));
        $this->messageBus->dispatch(new WithdrawPuzzleBoxChangeRequest($id, self::PLAYER));
        $this->assertClosed($id, PuzzleBoxChangeOutdatedReason::Withdrawn);
        $this->assertRefused(PuzzleBoxChangeRequestAlreadyDecided::class, fn () => $this->messageBus->dispatch(new WithdrawPuzzleBoxChangeRequest($id, self::PLAYER)));

        // It can be suggested again
        self::assertTrue($this->request($this->suggest($boxId, name: 'Happy Days 6'))->isPending());
    }

    public function testAnEditClosesWhatItLeavesNothingToDoFor(): void
    {
        $boxId = PuzzleBoxSeeding::box($this->messageBus, [self::A, self::B]);
        $done = $this->suggest($boxId, toAdd: [new PuzzleBoxPlace(self::C)]);
        $half = $this->suggest($boxId, name: 'Happy Days 6', toAdd: [new PuzzleBoxPlace(self::C, 'Day 3')]);

        $this->messageBus->dispatch(new EditPuzzleBox($boxId, PlayerFixture::PLAYER_ADMIN, 'Happy Days', [new PuzzleBoxPlace(self::A), new PuzzleBoxPlace(self::B), new PuzzleBoxPlace(self::C)], 3, []));

        $this->assertClosed($done, PuzzleBoxChangeOutdatedReason::AlreadyApplied);
        self::assertTrue($this->request($half)->isPending(), 'the name is still news');
    }

    public function testApprovingOneClosesTheOthersItAnswers(): void
    {
        $boxId = PuzzleBoxSeeding::box($this->messageBus, [self::A, self::B]);
        $approved = $this->suggest($boxId, name: 'Happy Days 6');
        $sameInTheEnd = $this->suggest($boxId, name: 'Happy Days No6', playerId: self::ANOTHER_PLAYER);

        $this->approve($approved, 'Happy Days No6', [new PuzzleBoxPlace(self::A), new PuzzleBoxPlace(self::B)], 2);

        self::assertSame(PuzzleReportStatus::Approved, $this->request($approved)->status);
        $this->assertClosed($sameInTheEnd, PuzzleBoxChangeOutdatedReason::AlreadyApplied);
    }

    public function testASplitAnswersThatAPuzzleDoesNotBelong(): void
    {
        $boxId = PuzzleBoxSeeding::box($this->messageBus, [self::A, self::B, self::C, self::D]);
        $moved = $this->suggest($boxId, toRemove: [self::C]);
        $stays = $this->suggest($boxId, name: 'Happy Days 6');

        $this->messageBus->dispatch(new SplitPuzzleBox($boxId, Uuid::uuid7(), PlayerFixture::PLAYER_ADMIN, 'The other two', [self::C, self::D]));

        $this->assertClosed($moved, PuzzleBoxChangeOutdatedReason::AlreadyApplied);
        self::assertTrue($this->request($stays)->isPending());
        self::assertSame($boxId, $this->request($stays)->puzzleBoxId->toString());
    }

    public function testAnUndoneBoxTakesItsSuggestionsAlong(): void
    {
        $boxId = PuzzleBoxSeeding::box($this->messageBus, [self::A, self::B]);
        $id = $this->suggest($boxId, name: 'Happy Days 6');

        $this->messageBus->dispatch(new DeletePuzzleBox($boxId, PlayerFixture::PLAYER_ADMIN));

        $this->assertClosed($id, PuzzleBoxChangeOutdatedReason::BoxGone);
        self::assertSame('Happy Days', $this->request($id)->boxName);
    }

    public function testAMergeAnswersOrMovesASuggestion(): void
    {
        $boxId = PuzzleBoxSeeding::box($this->messageBus, [self::A, self::D]);
        $done = $this->suggest($boxId, toAdd: [new PuzzleBoxPlace(self::E)]);
        $otherBoxId = PuzzleBoxSeeding::box($this->messageBus, [self::B, self::C], 'Another');
        $moved = $this->suggest($otherBoxId, toAdd: [new PuzzleBoxPlace(self::E)]);

        $this->merge(self::E, into: self::D);

        $this->assertClosed($done, PuzzleBoxChangeOutdatedReason::AlreadyApplied);
        self::assertTrue($this->request($moved)->isPending());
        $proposal = self::getContainer()->get(PuzzleBoxChangeRequests::class)->proposalsOf([$this->request($moved)])[0];
        self::assertEquals([new PuzzleBoxPlace(self::D)], $proposal->toAdd);

        $this->approve($moved, 'Another', [new PuzzleBoxPlace(self::B), new PuzzleBoxPlace(self::C), new PuzzleBoxPlace(self::D)], 3);
        self::assertSame(PuzzleReportStatus::Approved, $this->request($moved)->status);
    }

    /**
     * The merged puzzle and the one that stays were both in the box: the place is given up, the number goes down
     */
    public function testAMergeInsideTheBoxMakesTheNumberTrue(): void
    {
        $boxId = PuzzleBoxSeeding::box($this->messageBus, [self::A, new PuzzleBoxPlace(self::D, 'Day 1'), new PuzzleBoxPlace(self::E, 'Day 2')]);
        $id = $this->suggest($boxId, puzzlesCount: 2);

        $this->merge(self::E, into: self::D);

        $this->assertClosed($id, PuzzleBoxChangeOutdatedReason::AlreadyApplied);
    }

    public function testASecretPuzzleIsNeitherAddedNorGivenAway(): void
    {
        $boxId = PuzzleBoxSeeding::box($this->messageBus, [self::A, self::B, self::C], puzzlesCount: 3);
        $this->hide(self::C);
        $this->hide(self::D);

        $this->assertRefused(PuzzleNotFound::class, fn () => $this->suggest($boxId, toAdd: [new PuzzleBoxPlace(self::D)]));
        // The same answer for the secret one inside and for one that is not in the box
        $this->assertRefused(PuzzleBoxChangeSaysNothingNew::class, fn () => $this->suggest($boxId, toRemove: [self::C]));
        $this->assertRefused(PuzzleBoxChangeSaysNothingNew::class, fn () => $this->suggest($boxId, toRemove: [self::E]));

        // The page shows two: "it has 3 already" would tell there is another one
        self::assertSame(3, $this->request($this->suggest($boxId, puzzlesCount: 3))->proposedPuzzlesCount);
    }

    /**
     * "This waits already" would tell that somebody put their puzzle together with one the page does not show
     */
    public function testACardAboutASecretPuzzleOfTheBoxIsNotGivenAway(): void
    {
        $boxId = PuzzleBoxSeeding::box($this->messageBus, [self::A, self::B, self::C], puzzlesCount: 3);
        $this->messageBus->dispatch(new SuggestPuzzleBox(self::ANOTHER_PLAYER, [self::C, self::D]));
        $this->hide(self::C);

        $id = Uuid::uuid7()->toString();
        self::assertTrue($this->send($boxId, $id, toAdd: [new PuzzleBoxPlace(self::D)])->isEmpty(), 'Nothing of it is said to wait already');
        self::assertSame([self::D], array_column($this->request($id)->puzzlesToAdd, 'puzzleId'));
    }

    public function testNobodyDecidesWhileAPuzzleIsSecretAndNothingClosesIt(): void
    {
        $boxId = PuzzleBoxSeeding::box($this->messageBus, [self::A, self::B]);
        $id = $this->suggest($boxId, name: 'Happy Days 6', toAdd: [new PuzzleBoxPlace(self::C)]);
        $this->hide(self::C);

        $this->assertRefused(PuzzleIsStillSecret::class, fn () => $this->decline($id));
        $this->assertRefused(PuzzleIsStillSecret::class, fn () => $this->approve($id, 'Happy Days 6', [new PuzzleBoxPlace(self::A), new PuzzleBoxPlace(self::B)], 2));

        // Done by a way around the handlers: the daily check waits for the reveal too
        $this->database->executeStatement("UPDATE puzzle_box SET name = 'Happy Days 6' WHERE id = :id", ['id' => $boxId]);
        $this->database->executeStatement('UPDATE puzzle_box_item SET puzzle_id = :new WHERE puzzle_id = :old', ['new' => self::C, 'old' => self::B]);
        $this->entityManager->clear();
        self::assertSame(0, $this->closeOutdated());

        $this->database->executeStatement('UPDATE puzzle SET approved = true, hide_until = NULL WHERE id = :id', ['id' => self::C]);
        $this->entityManager->clear();
        self::assertSame(1, $this->closeOutdated());
        $this->assertClosed($id, PuzzleBoxChangeOutdatedReason::AlreadyApplied);
        self::assertSame(0, $this->closeOutdated());
    }

    public function testTheSuggestionOutlivesTheAccount(): void
    {
        $boxId = PuzzleBoxSeeding::box($this->messageBus, [self::A, self::B]);
        $id = $this->suggest($boxId, name: 'Happy Days 6');
        $this->database->executeStatement('UPDATE puzzle_box_change_request SET reporter_id = NULL WHERE id = :id', ['id' => $id]);
        $this->entityManager->clear();

        $this->approve($id, 'Happy Days 6', [new PuzzleBoxPlace(self::A), new PuzzleBoxPlace(self::B)], 2);

        self::assertSame(PuzzleReportStatus::Approved, $this->request($id)->status);
    }

    /**
     * @param list<PuzzleName> $others
     * @param list<PuzzleBoxPlace> $toAdd
     * @param list<string> $toRemove
     */
    private function suggest(string $boxId, null|string $name = null, array $others = [], null|PuzzleBoxNames $shown = null, null|int $puzzlesCount = null, array $toAdd = [], array $toRemove = [], string $playerId = self::PLAYER): string
    {
        $id = Uuid::uuid7()->toString();
        $this->send($boxId, $id, $name, $others, $shown, $puzzlesCount, $toAdd, $toRemove, $playerId);

        return $id;
    }

    /**
     * @param list<PuzzleName> $others
     * @param list<PuzzleBoxPlace> $toAdd
     * @param list<string> $toRemove
     */
    private function send(string $boxId, string $id, null|string $name = null, array $others = [], null|PuzzleBoxNames $shown = null, null|int $puzzlesCount = null, array $toAdd = [], array $toRemove = [], string $playerId = self::PLAYER): PuzzleBoxProposal
    {
        $leftOut = $this->messageBus->dispatch(new SubmitPuzzleBoxChangeRequest(
            changeRequestId: Uuid::fromString($id),
            boxId: $boxId,
            playerId: $playerId,
            names: $name !== null ? new PuzzleBoxNames($name, null, new PuzzleNames($others)) : null,
            shownNames: $shown,
            puzzlesCount: $puzzlesCount,
            puzzlesToAdd: $toAdd,
            puzzlesToRemove: $toRemove,
        ))->last(HandledStamp::class)?->getResult();
        self::assertInstanceOf(PuzzleBoxProposal::class, $leftOut);

        return $leftOut;
    }

    /**
     * @param list<PuzzleBoxPlace> $places
     */
    private function approve(string $id, string $name, array $places, int $puzzlesCount): void
    {
        $this->messageBus->dispatch(new ApprovePuzzleBoxChangeRequest(
            changeRequestId: $id,
            moderatorId: PlayerFixture::PLAYER_ADMIN,
            name: $name,
            places: $places,
            puzzlesCount: $puzzlesCount,
            eans: [],
            shownPuzzleIds: [self::A, self::B, self::C, self::D, self::E],
        ));
    }

    private function decline(string $id): void
    {
        $this->messageBus->dispatch(new DeclinePuzzleBoxChangeRequest($id, PlayerFixture::PLAYER_ADMIN, 'Both are on the lid'));
    }

    private function merge(string $puzzleId, string $into): void
    {
        $id = Uuid::uuid7()->toString();
        $this->messageBus->dispatch(new SubmitPuzzleMergeRequest($id, $into, self::PLAYER, [$puzzleId]));
        $this->messageBus->dispatch(new ApprovePuzzleMergeRequest(
            mergeRequestId: $id,
            reviewerId: PlayerFixture::PLAYER_ADMIN,
            survivorPuzzleId: $into,
            mergedName: 'Merged Puzzle Name',
            mergedEans: null,
            mergedBrandCodes: null,
            mergedPiecesCount: self::getContainer()->get(PuzzleRepository::class)->get($into)->piecesCount,
            mergedManufacturerId: null,
            selectedImagePuzzleId: null,
        ));
    }

    private function hide(string $puzzleId): void
    {
        $this->database->executeStatement('UPDATE puzzle SET approved = false, hide_until = ' . TestClock::SQL_NOW . " + INTERVAL '2 days' WHERE id = :id", ['id' => $puzzleId]);
        $this->entityManager->clear();
    }

    private function hasRoom(string $boxId, string $playerId): bool
    {
        $container = self::getContainer();

        return $container->get(PuzzleBoxChangeRequests::class)->hasRoomFor(
            $container->get(PlayerRepository::class)->get($playerId),
            $container->get(PuzzleBoxRepository::class)->get($boxId),
        );
    }

    private function closeOutdated(): int
    {
        $closed = $this->messageBus->dispatch(new CloseOutdatedPuzzleBoxChangeRequests())->last(HandledStamp::class)?->getResult();
        self::assertIsInt($closed);

        return $closed;
    }

    private function request(string $id): PuzzleBoxChangeRequest
    {
        $this->entityManager->clear();

        return $this->requests->get($id);
    }

    /**
     * @return list<mixed>
     */
    private function puzzlesIn(string $boxId): array
    {
        return $this->database->fetchFirstColumn('SELECT puzzle_id FROM puzzle_box_item WHERE puzzle_box_id = :id ORDER BY position', ['id' => $boxId]);
    }

    private function assertClosed(string $id, PuzzleBoxChangeOutdatedReason $reason): void
    {
        $request = $this->request($id);
        self::assertSame(PuzzleReportStatus::Outdated, $request->status);
        self::assertSame($reason, $request->outdatedReason);
        self::assertNull($request->decidedById);
    }

    /**
     * @param class-string<\Throwable> $exception
     * @param callable(): mixed $send
     */
    private function assertRefused(string $exception, callable $send): void
    {
        $thrown = null;

        try {
            $send();
        } catch (\Throwable $thrown) {
        }

        self::assertInstanceOf($exception, $thrown);
    }
}
