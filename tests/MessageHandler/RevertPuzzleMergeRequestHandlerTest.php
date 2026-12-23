<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use SpeedPuzzling\Web\Tests\DataFixtures\MarketplaceEventFixture;
use SpeedPuzzling\Web\Tests\EventCollectionSeeding;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\PuzzleMergeAudit;
use SpeedPuzzling\Web\Entity\PuzzleModerationDecision;
use SpeedPuzzling\Web\Entity\PuzzleSolvingTime;
use SpeedPuzzling\Web\Entity\SellSwapListItem;
use SpeedPuzzling\Web\Entity\SoldSwappedItem;
use SpeedPuzzling\Web\Entity\WishListItem;
use SpeedPuzzling\Web\Exceptions\InvalidPuzzleValues;
use SpeedPuzzling\Web\Message\ApprovePuzzleMergeRequest;
use SpeedPuzzling\Web\Message\ConfirmSeparatePuzzleBoxes;
use SpeedPuzzling\Web\Message\DeletePuzzleBox;
use SpeedPuzzling\Web\Message\EditPuzzleBox;
use SpeedPuzzling\Web\Message\RevertPuzzleMergeRequest;
use SpeedPuzzling\Web\Message\SubmitPuzzleMergeRequest;
use SpeedPuzzling\Web\Repository\PuzzleMergeRequestRepository;
use SpeedPuzzling\Web\Repository\PuzzleRedirectRepository;
use SpeedPuzzling\Web\Repository\PuzzleRepository;
use SpeedPuzzling\Web\Repository\PuzzleStatisticsRepository;
use SpeedPuzzling\Web\Tests\DataFixtures\ManufacturerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\PuzzleBoxSeeding;
use SpeedPuzzling\Web\Value\PuzzleBoxPlace;
use SpeedPuzzling\Web\Value\PuzzleModerationAction;
use SpeedPuzzling\Web\Value\PuzzleNames;
use SpeedPuzzling\Web\Value\PuzzleReportStatus;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

final class RevertPuzzleMergeRequestHandlerTest extends KernelTestCase
{
    private MessageBusInterface $messageBus;
    private PuzzleMergeRequestRepository $mergeRequestRepository;
    private PuzzleRepository $puzzleRepository;
    private PuzzleRedirectRepository $puzzleRedirectRepository;
    private PuzzleStatisticsRepository $statisticsRepository;
    private EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $this->messageBus = $container->get(MessageBusInterface::class);
        $this->mergeRequestRepository = $container->get(PuzzleMergeRequestRepository::class);
        $this->puzzleRepository = $container->get(PuzzleRepository::class);
        $this->puzzleRedirectRepository = $container->get(PuzzleRedirectRepository::class);
        $this->statisticsRepository = $container->get(PuzzleStatisticsRepository::class);
        $this->entityManager = $container->get(EntityManagerInterface::class);
    }

    public function testRevertRestoresTheMergedPuzzleAndMovesItsRecordsBack(): void
    {
        $survivorBefore = $this->puzzleRepository->get(PuzzleFixture::PUZZLE_500_04);
        $survivorName = $survivorBefore->name;
        $survivorEan = $survivorBefore->ean;
        $duplicate = $this->puzzleRepository->get(PuzzleFixture::PUZZLE_500_05);
        $duplicateName = $duplicate->name;
        $duplicateEan = $duplicate->ean;
        $duplicateManufacturerId = $duplicate->manufacturer?->id->toString();
        $timeIds = $this->idsOn(PuzzleSolvingTime::class, $duplicate);
        $soldIds = $this->idsOn(SoldSwappedItem::class, $duplicate);
        self::assertCount(2, $timeIds);

        $mergeRequestId = $this->merge('Merged Name');
        $this->entityManager->clear();

        // Moved by the merge (not dropped as a duplicate of the survivor's own row) - what the revert moves back
        $audit = $this->entityManager->getRepository(PuzzleMergeAudit::class)->findOneBy(['mergeRequestId' => Uuid::fromString($mergeRequestId)]);
        self::assertNotNull($audit);
        /** @var array{sellSwapListItems: array{moved: list<string>}, wishListItems: array{moved: list<string>}} $migrated */
        $migrated = $audit->snapshotBefore['migrated'];

        $this->messageBus->dispatch(new RevertPuzzleMergeRequest(
            mergeRequestId: $mergeRequestId,
            adminId: PlayerFixture::PLAYER_ADMIN,
            survivorPuzzleId: PuzzleFixture::PUZZLE_500_04,
            note: 'Two different boxes',
        ));
        $this->entityManager->clear();

        // The merged puzzle is back under its own id, as it was
        $restored = $this->puzzleRepository->get(PuzzleFixture::PUZZLE_500_05);
        self::assertSame($duplicateName, $restored->name);
        self::assertSame($duplicateEan, $restored->ean);
        self::assertSame($duplicateManufacturerId, $restored->manufacturer?->id->toString());
        self::assertNull($this->puzzleRedirectRepository->findByOldPuzzleId(PuzzleFixture::PUZZLE_500_05));

        // Its records are on it again
        self::assertEqualsCanonicalizing($timeIds, $this->idsOn(PuzzleSolvingTime::class, $restored));
        // The fixtures' wishlist and sell/swap items were dropped as duplicates of the same player's rows on the
        // survivor - gone for good
        self::assertEqualsCanonicalizing($migrated['wishListItems']['moved'], $this->idsOn(WishListItem::class, $restored));
        self::assertEqualsCanonicalizing($migrated['sellSwapListItems']['moved'], $this->idsOn(SellSwapListItem::class, $restored));
        self::assertEqualsCanonicalizing($soldIds, $this->idsOn(SoldSwappedItem::class, $restored));

        // The survivor is what it was before the merge, its statistics without the moved results
        $survivor = $this->puzzleRepository->get(PuzzleFixture::PUZZLE_500_04);
        self::assertSame($survivorName, $survivor->name);
        self::assertSame($survivorEan, $survivor->ean);
        self::assertSame(
            count($this->idsOn(PuzzleSolvingTime::class, $survivor)),
            $this->statisticsRepository->findByPuzzleId($survivor->id)->solvedTimesCount ?? 0,
        );
        self::assertSame(2, $this->statisticsRepository->findByPuzzleId($restored->id)?->solvedTimesCount);

        $mergeRequest = $this->mergeRequestRepository->get($mergeRequestId);
        self::assertSame(PuzzleReportStatus::Reverted, $mergeRequest->status);
        self::assertNotNull($mergeRequest->revertedAt);
        self::assertSame(PlayerFixture::PLAYER_ADMIN, $mergeRequest->revertedBy?->id->toString());

        $decision = $this->entityManager->getRepository(PuzzleModerationDecision::class)->findOneBy([
            'mergeRequestId' => $mergeRequest->id,
            'action' => PuzzleModerationAction::MergeRequestReverted,
        ]);
        self::assertNotNull($decision);
        self::assertSame('Two different boxes', $decision->note);
    }

    public function testRevertKeepsWhatWasChangedOnTheSurvivorAfterTheMerge(): void
    {
        $mergeRequestId = $this->merge('Merged Name');
        $this->entityManager->clear();

        // A moderator renames the survivor after the merge - the revert must not undo that
        $survivor = $this->puzzleRepository->get(PuzzleFixture::PUZZLE_500_04);
        $survivor->changeNames('Renamed Later', null, new PuzzleNames(), TestClock::now());
        $this->entityManager->flush();
        $this->entityManager->clear();

        $this->messageBus->dispatch(new RevertPuzzleMergeRequest(
            mergeRequestId: $mergeRequestId,
            adminId: PlayerFixture::PLAYER_ADMIN,
            survivorPuzzleId: PuzzleFixture::PUZZLE_500_04,
        ));
        $this->entityManager->clear();

        self::assertSame('Renamed Later', $this->puzzleRepository->get(PuzzleFixture::PUZZLE_500_04)->name);
        $this->puzzleRepository->get(PuzzleFixture::PUZZLE_500_05);

        $decision = $this->entityManager->getRepository(PuzzleModerationDecision::class)->findOneBy([
            'mergeRequestId' => Uuid::fromString($mergeRequestId),
            'action' => PuzzleModerationAction::MergeRequestReverted,
        ]);
        self::assertNotNull($decision);
        self::assertSame(['names'], $decision->details['keptOnSurvivor'] ?? null);
    }

    /**
     * Puzzle Q&A (docs/features/home-feed/phase-5-puzzle-qa.md "Puzzle merges and reverts"): the merge moves every entry
     * of the merged puzzle onto the survivor and lists its questions and tips in the audit; the revert moves them back,
     * with every answer - also one written on the survivor after the merge - and leaves newer questions on the survivor
     */
    public function testMergeAndRevertMovePuzzleQuestionsTipsAndAnswers(): void
    {
        $connection = $this->entityManager->getConnection();
        $insert = static fn (string $kind, string $puzzle, null|string $question = null): string => self::asText($connection->fetchOne(
            "INSERT INTO puzzle_qa_entry (id, kind, puzzle_id, player_id, question_id, language, content, created_at) VALUES (gen_uuid_v7(), :kind, :puzzle, :p, :q, 'en', 'Text', " . TestClock::SQL_NOW . ') RETURNING id::text',
            ['kind' => $kind, 'puzzle' => $puzzle, 'p' => PlayerFixture::PLAYER_REGULAR, 'q' => $question],
        ));
        $question = $insert('question', PuzzleFixture::PUZZLE_500_05);
        $tip = $insert('tip', PuzzleFixture::PUZZLE_500_05);
        $earlyAnswer = $insert('answer', PuzzleFixture::PUZZLE_500_05, $question);

        $mergeRequestId = $this->merge('Merged Name');
        $puzzleOf = static fn (string $id): string => self::asText($connection->fetchOne('SELECT puzzle_id::text FROM puzzle_qa_entry WHERE id = :id', ['id' => $id]));

        foreach ([$question, $tip, $earlyAnswer] as $id) {
            self::assertSame(PuzzleFixture::PUZZLE_500_04, $puzzleOf($id), 'moved onto the survivor, never cascaded away');
        }

        $lateAnswer = $insert('answer', PuzzleFixture::PUZZLE_500_04, $question);
        $lateQuestion = $insert('question', PuzzleFixture::PUZZLE_500_04);
        $this->entityManager->clear();

        $this->messageBus->dispatch(new RevertPuzzleMergeRequest(
            mergeRequestId: $mergeRequestId,
            adminId: PlayerFixture::PLAYER_ADMIN,
            survivorPuzzleId: PuzzleFixture::PUZZLE_500_04,
        ));
        $this->entityManager->clear();

        foreach ([$question, $tip, $earlyAnswer, $lateAnswer] as $id) {
            self::assertSame(PuzzleFixture::PUZZLE_500_05, $puzzleOf($id), 'back with the restored puzzle - an answer always with its question');
        }

        self::assertSame(PuzzleFixture::PUZZLE_500_04, $puzzleOf($lateQuestion), 'a question asked on the survivor after the merge stays');
    }

    /**
     * One live tip per player and puzzle: a player with a tip on both puzzles keeps the newer one on the survivor, the
     * older one is dropped and comes back with the revert; another player's single tip is untouched
     */
    public function testMergeKeepsOneLiveTipPerPlayerAndTheRevertBringsTheOtherBack(): void
    {
        $connection = $this->entityManager->getConnection();
        $tip = static fn (string $puzzle, string $player, string $ago): string => self::asText($connection->fetchOne(
            "INSERT INTO puzzle_qa_entry (id, kind, puzzle_id, player_id, language, content, created_at) VALUES (gen_uuid_v7(), 'tip', :puzzle, :p, 'en', 'Edges first', " . TestClock::SQL_NOW . ' - CAST(:ago AS INTERVAL)) RETURNING id::text',
            ['puzzle' => $puzzle, 'p' => $player, 'ago' => $ago],
        ));
        $olderOnSurvivor = $tip(PuzzleFixture::PUZZLE_500_04, PlayerFixture::PLAYER_REGULAR, '3 days');
        $newerOnMerged = $tip(PuzzleFixture::PUZZLE_500_05, PlayerFixture::PLAYER_REGULAR, '1 day');
        $otherPlayers = $tip(PuzzleFixture::PUZZLE_500_05, PlayerFixture::PLAYER_PRIVATE, '2 days');
        $live = static fn (string $id): bool => $connection->fetchOne('SELECT deleted_at FROM puzzle_qa_entry WHERE id = :id', ['id' => $id]) === null;

        $mergeRequestId = $this->merge('Merged Name');

        self::assertFalse($live($olderOnSurvivor), 'the older of the two tips is dropped');
        self::assertTrue($live($newerOnMerged));
        self::assertTrue($live($otherPlayers));
        self::assertSame(1, (int) self::asText($connection->fetchOne(
            "SELECT COUNT(*)::text FROM puzzle_qa_entry WHERE puzzle_id = :puzzle AND player_id = :p AND kind = 'tip' AND deleted_at IS NULL",
            ['puzzle' => PuzzleFixture::PUZZLE_500_04, 'p' => PlayerFixture::PLAYER_REGULAR],
        )));

        $this->entityManager->clear();
        $this->messageBus->dispatch(new RevertPuzzleMergeRequest(
            mergeRequestId: $mergeRequestId,
            adminId: PlayerFixture::PLAYER_ADMIN,
            survivorPuzzleId: PuzzleFixture::PUZZLE_500_04,
        ));
        $this->entityManager->clear();

        self::assertTrue($live($olderOnSurvivor), 'the revert brings the dropped tip back');
        self::assertSame(PuzzleFixture::PUZZLE_500_04, self::asText($connection->fetchOne('SELECT puzzle_id::text FROM puzzle_qa_entry WHERE id = :id', ['id' => $olderOnSurvivor])));
        self::assertSame(PuzzleFixture::PUZZLE_500_05, self::asText($connection->fetchOne('SELECT puzzle_id::text FROM puzzle_qa_entry WHERE id = :id', ['id' => $newerOnMerged])));
    }

    /**
     * Puzzles people bring to an event (docs/features/collections/event-collections.md): the merge moves the entries of the
     * merged puzzle onto the survivor - one person's second entry there is dropped -, the revert moves them back
     */
    public function testMergeAndRevertMoveThePuzzlesPeopleBringToAnEvent(): void
    {
        $connection = $this->entityManager->getConnection();
        $collectionId = EventCollectionSeeding::ofEvent($connection, MarketplaceEventFixture::COMPETITION_SWAP_FAIR);
        $both = EventCollectionSeeding::entry($connection, $collectionId, PlayerFixture::PLAYER_REGULAR, PuzzleFixture::PUZZLE_500_04);
        EventCollectionSeeding::entry($connection, $collectionId, PlayerFixture::PLAYER_REGULAR, PuzzleFixture::PUZZLE_500_05);
        $moved = EventCollectionSeeding::entry($connection, $collectionId, PlayerFixture::PLAYER_WITH_STRIPE, PuzzleFixture::PUZZLE_500_05);
        $entries = static fn (): array => $connection->fetchAllKeyValue('SELECT player_id::text || puzzle_id::text, id FROM event_collection_entry ORDER BY 1');

        $mergeRequestId = $this->merge('Merged Name');

        self::assertEqualsCanonicalizing([
            PlayerFixture::PLAYER_REGULAR . PuzzleFixture::PUZZLE_500_04 => $both,
            PlayerFixture::PLAYER_WITH_STRIPE . PuzzleFixture::PUZZLE_500_04 => $moved,
        ], $entries());

        $this->entityManager->clear();
        $this->messageBus->dispatch(new RevertPuzzleMergeRequest(
            mergeRequestId: $mergeRequestId,
            adminId: PlayerFixture::PLAYER_ADMIN,
            survivorPuzzleId: PuzzleFixture::PUZZLE_500_04,
        ));

        $restored = $entries();
        self::assertSame($both, $restored[PlayerFixture::PLAYER_REGULAR . PuzzleFixture::PUZZLE_500_04] ?? null);
        self::assertSame($moved, $restored[PlayerFixture::PLAYER_WITH_STRIPE . PuzzleFixture::PUZZLE_500_05] ?? null);
        self::assertArrayNotHasKey(PlayerFixture::PLAYER_WITH_STRIPE . PuzzleFixture::PUZZLE_500_04, $restored);
    }

    /**
     * Two puzzles of one box merged by mistake (docs/features/multi-box/README.md "Merges"): the merged one gives up its
     * place and the revert brings it back with its label and position. In a box the survivor is not in, the place moves
     */
    public function testMergeAndRevertKeepThePlacesInBoxes(): void
    {
        $both = PuzzleBoxSeeding::box($this->messageBus, [
            new PuzzleBoxPlace(PuzzleFixture::PUZZLE_500_04, 'Box image'),
            new PuzzleBoxPlace(PuzzleFixture::PUZZLE_500_05, 'What they see'),
            PuzzleFixture::PUZZLE_500_01,
        ]);
        $onlyMerged = PuzzleBoxSeeding::box($this->messageBus, [PuzzleFixture::PUZZLE_500_02, new PuzzleBoxPlace(PuzzleFixture::PUZZLE_500_05, 'Second')]);

        foreach ([[PuzzleFixture::PUZZLE_1000_01, PuzzleFixture::PUZZLE_500_05], [PuzzleFixture::PUZZLE_1000_02, PuzzleFixture::PUZZLE_1000_03]] as $puzzleIds) {
            $this->messageBus->dispatch(new ConfirmSeparatePuzzleBoxes(Uuid::uuid7(), PlayerFixture::PLAYER_ADMIN, $puzzleIds));
        }

        $connection = $this->entityManager->getConnection();
        $places = static fn (string $boxId): array => $connection->fetchAllAssociative('SELECT puzzle_id, position, label FROM puzzle_box_item WHERE puzzle_box_id = :box ORDER BY position', ['box' => $boxId]);
        $separated = static fn (): array => $connection->fetchFirstColumn('SELECT puzzle_id FROM puzzle_box_separation_item ORDER BY puzzle_id');
        $before = [$places($both), $places($onlyMerged), $separated()];
        $this->entityManager->clear();

        $inside = static fn (): mixed => $connection->fetchOne('SELECT puzzles_count FROM puzzle_box WHERE id = :box', ['box' => $both]);
        $mergeRequestId = $this->merge('Merged Name');

        self::assertSame(2, $inside(), 'a complete box is complete without the one it had twice');
        self::assertSame([PuzzleFixture::PUZZLE_500_04, PuzzleFixture::PUZZLE_500_01], array_column($places($both), 'puzzle_id'));
        self::assertSame(['puzzle_id' => PuzzleFixture::PUZZLE_500_04, 'position' => 2, 'label' => 'Second'], $places($onlyMerged)[1] ?? null);
        self::assertContains(PuzzleFixture::PUZZLE_500_04, $separated());

        $this->entityManager->clear();
        $this->messageBus->dispatch(new RevertPuzzleMergeRequest(
            mergeRequestId: $mergeRequestId,
            adminId: PlayerFixture::PLAYER_ADMIN,
            survivorPuzzleId: PuzzleFixture::PUZZLE_500_04,
        ));

        self::assertSame($before, [$places($both), $places($onlyMerged), $separated()]);
        self::assertSame(3, $inside());
    }

    /**
     * 05 merged into 04 takes its place along, then 04 into another puzzle of the same box gives that place up. Both
     * reverted, newest first: the place is with 05 again. The number a moderator lowered meanwhile makes room for it
     */
    public function testTwoMergesInARowGiveThePlaceBackToItsFirstPuzzle(): void
    {
        $boxId = PuzzleBoxSeeding::box($this->messageBus, [PuzzleFixture::PUZZLE_500_01, new PuzzleBoxPlace(PuzzleFixture::PUZZLE_500_05, 'Second'), PuzzleFixture::PUZZLE_500_02]);
        $first = $this->merge('First');
        $this->entityManager->clear();
        $second = $this->merge('Second', PuzzleFixture::PUZZLE_500_01, PuzzleFixture::PUZZLE_500_04);
        $this->entityManager->clear();
        $this->messageBus->dispatch(new EditPuzzleBox($boxId, PlayerFixture::PLAYER_ADMIN, 'Box', [new PuzzleBoxPlace(PuzzleFixture::PUZZLE_500_01), new PuzzleBoxPlace(PuzzleFixture::PUZZLE_500_02)], 2, []));

        foreach ([[$second, PuzzleFixture::PUZZLE_500_01], [$first, PuzzleFixture::PUZZLE_500_04]] as [$mergeRequestId, $survivorId]) {
            $this->entityManager->clear();
            $this->messageBus->dispatch(new RevertPuzzleMergeRequest(mergeRequestId: $mergeRequestId, adminId: PlayerFixture::PLAYER_ADMIN, survivorPuzzleId: $survivorId));
        }

        $connection = $this->entityManager->getConnection();
        self::assertSame([PuzzleFixture::PUZZLE_500_05 => 'Second'], $connection->fetchAllKeyValue('SELECT puzzle_id, label FROM puzzle_box_item WHERE puzzle_box_id = :box AND label IS NOT NULL', ['box' => $boxId]));
        self::assertSame(3, $connection->fetchOne('SELECT puzzles_count FROM puzzle_box WHERE id = :box', ['box' => $boxId]));
    }

    public function testAPlaceWhoseBoxIsGoneIsReportedAsNotRestored(): void
    {
        $boxId = PuzzleBoxSeeding::box($this->messageBus, [PuzzleFixture::PUZZLE_500_04, PuzzleFixture::PUZZLE_500_05, PuzzleFixture::PUZZLE_500_02]);
        $mergeRequestId = $this->merge('Merged');
        $this->entityManager->clear();
        $this->messageBus->dispatch(new DeletePuzzleBox($boxId, PlayerFixture::PLAYER_ADMIN));
        $this->entityManager->clear();
        $this->messageBus->dispatch(new RevertPuzzleMergeRequest(mergeRequestId: $mergeRequestId, adminId: PlayerFixture::PLAYER_ADMIN, survivorPuzzleId: PuzzleFixture::PUZZLE_500_04));

        self::assertSame('1', $this->entityManager->getConnection()->fetchOne("SELECT details::jsonb -> 'notRestored' ->> 'puzzleBoxItems' FROM puzzle_moderation_decision WHERE merge_request_id = :id AND action = 'merge_request_reverted'", ['id' => $mergeRequestId]));
    }

    public function testRevertingTwiceIsRefused(): void
    {
        $mergeRequestId = $this->merge('Merged Name');

        $this->messageBus->dispatch(new RevertPuzzleMergeRequest(
            mergeRequestId: $mergeRequestId,
            adminId: PlayerFixture::PLAYER_ADMIN,
            survivorPuzzleId: PuzzleFixture::PUZZLE_500_04,
        ));

        $this->expectException(InvalidPuzzleValues::class);

        $this->messageBus->dispatch(new RevertPuzzleMergeRequest(
            mergeRequestId: $mergeRequestId,
            adminId: PlayerFixture::PLAYER_ADMIN,
            survivorPuzzleId: PuzzleFixture::PUZZLE_500_04,
        ));
    }

    public function testPendingRequestCannotBeReverted(): void
    {
        $mergeRequestId = Uuid::uuid7()->toString();
        $this->messageBus->dispatch(new SubmitPuzzleMergeRequest(
            mergeRequestId: $mergeRequestId,
            sourcePuzzleId: PuzzleFixture::PUZZLE_500_04,
            reporterId: PlayerFixture::PLAYER_REGULAR,
            duplicatePuzzleIds: [PuzzleFixture::PUZZLE_500_05],
        ));

        $this->expectException(InvalidPuzzleValues::class);

        $this->messageBus->dispatch(new RevertPuzzleMergeRequest(
            mergeRequestId: $mergeRequestId,
            adminId: PlayerFixture::PLAYER_ADMIN,
            survivorPuzzleId: PuzzleFixture::PUZZLE_500_04,
        ));
    }

    private function merge(string $mergedName, string $survivorId = PuzzleFixture::PUZZLE_500_04, string $duplicateId = PuzzleFixture::PUZZLE_500_05): string
    {
        $mergeRequestId = Uuid::uuid7()->toString();

        $this->messageBus->dispatch(new SubmitPuzzleMergeRequest(
            mergeRequestId: $mergeRequestId,
            sourcePuzzleId: $survivorId,
            reporterId: PlayerFixture::PLAYER_REGULAR,
            duplicatePuzzleIds: [$duplicateId],
        ));

        $this->messageBus->dispatch(new ApprovePuzzleMergeRequest(
            mergeRequestId: $mergeRequestId,
            reviewerId: PlayerFixture::PLAYER_ADMIN,
            survivorPuzzleId: $survivorId,
            mergedName: $mergedName,
            mergedEans: null,
            mergedBrandCodes: null,
            mergedPiecesCount: 500,
            mergedManufacturerId: ManufacturerFixture::MANUFACTURER_RAVENSBURGER,
            selectedImagePuzzleId: null,
        ));

        return $mergeRequestId;
    }

    /**
     * @param class-string<PuzzleSolvingTime|WishListItem|SellSwapListItem|SoldSwappedItem> $class
     * @return list<string>
     */
    private function idsOn(string $class, object $puzzle): array
    {
        return array_map(
            static fn (object $row): string => $row->id->toString(),
            $this->entityManager->getRepository($class)->findBy(['puzzle' => $puzzle]),
        );
    }

    private static function asText(mixed $value): string
    {
        self::assertIsString($value);

        return $value;
    }
}
