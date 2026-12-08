<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Artist;
use SpeedPuzzling\Web\Entity\Puzzle;
use SpeedPuzzling\Web\Entity\PuzzleModerationDecision;
use SpeedPuzzling\Web\Exceptions\InvalidPuzzleValues;
use SpeedPuzzling\Web\Message\AddApprovedPuzzle;
use SpeedPuzzling\Web\Message\ApprovePuzzle;
use SpeedPuzzling\Web\Message\ApprovePuzzleChangeRequest;
use SpeedPuzzling\Web\Message\ApprovePuzzleMergeRequest;
use SpeedPuzzling\Web\Message\EditPuzzle;
use SpeedPuzzling\Web\Message\RevertPuzzleMergeRequest;
use SpeedPuzzling\Web\Message\SubmitPuzzleMergeRequest;
use SpeedPuzzling\Web\Query\GetPuzzleHistory;
use SpeedPuzzling\Web\Repository\PuzzleRepository;
use SpeedPuzzling\Web\Results\PuzzleHistoryChange;
use SpeedPuzzling\Web\Tests\DataFixtures\ArtistFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\ManufacturerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleReportFixture;
use SpeedPuzzling\Web\Value\ArtistChoices;
use SpeedPuzzling\Web\Value\BrandCodeList;
use SpeedPuzzling\Web\Value\EanList;
use SpeedPuzzling\Web\Value\PuzzleModerationAction;
use SpeedPuzzling\Web\Value\PuzzleNames;
use SpeedPuzzling\Web\Value\PuzzleRecordValues;
use SpeedPuzzling\Web\Value\PuzzleRecordVersion;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * A puzzle's artists through every writer of the record (docs/features/artists/README.md): the moderator's edit, the
 * approval queue, the writers that must keep them (change request approval, internal API), merges and their revert.
 */
final class PuzzleArtistsTest extends KernelTestCase
{
    private MessageBusInterface $messageBus;
    private PuzzleRepository $puzzleRepository;
    private EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->messageBus = self::getContainer()->get(MessageBusInterface::class);
        $this->puzzleRepository = self::getContainer()->get(PuzzleRepository::class);
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
    }

    public function testAnEditSetsTheArtistsInOrderCreatesATypedNameAndRecordsThem(): void
    {
        $this->edit(PuzzleFixture::PUZZLE_500_01, ArtistChoices::fromSubmitted([ArtistFixture::ARTIST_MILO, 'new:Hana Watercolour']));

        $puzzle = $this->freshPuzzle(PuzzleFixture::PUZZLE_500_01);
        self::assertSame([ArtistFixture::ARTIST_MILO_NAME, 'Hana Watercolour'], $this->names($puzzle));

        $hana = $puzzle->artists()[1];
        self::assertSame('hana-watercolour', $hana->slug);
        self::assertSame(PlayerFixture::PLAYER_ADMIN, $hana->addedByPlayer?->id->toString());

        $decision = $this->lastDecision(PuzzleFixture::PUZZLE_500_01);
        $details = $decision->details;
        self::assertIsArray($details);
        self::assertIsArray($details['before']);
        self::assertIsArray($details['after']);
        self::assertSame([], $details['before']['artistIds']);
        self::assertSame([ArtistFixture::ARTIST_MILO, strtolower($hana->id->toString())], $details['after']['artistIds']);
        self::assertSame([ArtistFixture::ARTIST_MILO_NAME, 'Hana Watercolour'], $details['after']['artistNames']);

        $changes = PuzzleHistoryChange::between($details['before'], $details['after']);
        self::assertCount(1, $changes);
        self::assertSame('Artists', $changes[0]->label);
        self::assertNull($changes[0]->before);
        self::assertSame('Milo Inkwell, Hana Watercolour', $changes[0]->after);

        // The puzzle's history shows it
        $history = self::getContainer()->get(GetPuzzleHistory::class)->forPuzzle(PuzzleFixture::PUZZLE_500_01);
        self::assertNotEmpty($history);
    }

    public function testReorderingAndReplacingArtistsIsSavedInPlace(): void
    {
        // [Clara, Milo] → [Milo, Clara]: the same rows, moved
        $this->edit(PuzzleFixture::PUZZLE_4000, ArtistChoices::fromSubmitted([ArtistFixture::ARTIST_MILO, ArtistFixture::ARTIST_CLARA]));
        self::assertSame([ArtistFixture::ARTIST_MILO_NAME, ArtistFixture::ARTIST_CLARA_NAME], $this->names($this->freshPuzzle(PuzzleFixture::PUZZLE_4000)));

        // One removed, one added in the same save
        $this->edit(PuzzleFixture::PUZZLE_4000, ArtistChoices::fromSubmitted([ArtistFixture::ARTIST_ONDREJ, ArtistFixture::ARTIST_MILO]));
        self::assertSame([ArtistFixture::ARTIST_ONDREJ_NAME, ArtistFixture::ARTIST_MILO_NAME], $this->names($this->freshPuzzle(PuzzleFixture::PUZZLE_4000)));
        self::assertSame(
            [[ArtistFixture::ARTIST_ONDREJ, 0], [ArtistFixture::ARTIST_MILO, 1]],
            array_map(
                static fn (array $row): array => [$row['artist_id'], $row['position']],
                $this->entityManager->getConnection()->fetchAllAssociative(
                    'SELECT artist_id, position FROM puzzle_artist WHERE puzzle_id = :puzzleId ORDER BY position',
                    ['puzzleId' => PuzzleFixture::PUZZLE_4000],
                ),
            ),
        );

        // An empty list removes them all
        $this->edit(PuzzleFixture::PUZZLE_4000, new ArtistChoices());
        self::assertSame([], $this->freshPuzzle(PuzzleFixture::PUZZLE_4000)->artists());
    }

    public function testAnEditWithoutTheArtistsKeepsThem(): void
    {
        $this->edit(PuzzleFixture::PUZZLE_4000, null, piecesCount: 4001);

        $puzzle = $this->freshPuzzle(PuzzleFixture::PUZZLE_4000);
        self::assertSame(4001, $puzzle->piecesCount);
        self::assertSame([ArtistFixture::ARTIST_CLARA_NAME, ArtistFixture::ARTIST_MILO_NAME], $this->names($puzzle));

        $details = $this->lastDecision(PuzzleFixture::PUZZLE_4000)->details;
        self::assertIsArray($details);
        self::assertIsArray($details['before']);
        self::assertIsArray($details['after']);
        self::assertSame(['Pieces'], array_map(
            static fn (PuzzleHistoryChange $change): string => $change->label,
            PuzzleHistoryChange::between($details['before'], $details['after']),
        ));
    }

    public function testARefusedSaveCreatesNoArtist(): void
    {
        try {
            $this->edit(PuzzleFixture::PUZZLE_500_01, ArtistChoices::fromSubmitted(['new:Never Saved']), piecesCount: 0);
            self::fail('A save without pieces was accepted.');
        } catch (InvalidPuzzleValues) {
        }

        self::assertSame(0, $this->countRows("SELECT COUNT(*) FROM artist WHERE name = 'Never Saved'"));
    }

    public function testAChangeRequestApprovalKeepsTheArtists(): void
    {
        $this->giveArtists(PuzzleFixture::PUZZLE_500_01, [ArtistFixture::ARTIST_CLARA]);
        $puzzle = $this->freshPuzzle(PuzzleFixture::PUZZLE_500_01);

        // The admin review: the whole record from the form, the names as a diff
        $this->messageBus->dispatch(new ApprovePuzzleChangeRequest(
            changeRequestId: PuzzleReportFixture::CHANGE_REQUEST_PENDING,
            puzzleId: PuzzleFixture::PUZZLE_500_01,
            reviewerId: PlayerFixture::PLAYER_ADMIN,
            reviewed: new PuzzleRecordValues(
                name: 'Reviewed Name',
                nameLanguage: null,
                alternativeNames: new PuzzleNames(),
                manufacturerId: $puzzle->manufacturer?->id->toString(),
                piecesCount: $puzzle->piecesCount,
                eans: $puzzle->eans(),
                brandCodes: $puzzle->brandCodes(),
                recordVersion: PuzzleRecordVersion::ofPuzzle($puzzle),
            ),
            reviewedFrom: new PuzzleNames(),
        ));

        $puzzle = $this->freshPuzzle(PuzzleFixture::PUZZLE_500_01);
        self::assertSame('Reviewed Name', $puzzle->name);
        self::assertSame([ArtistFixture::ARTIST_CLARA_NAME], $this->names($puzzle));
    }

    public function testAChangeRequestApprovalByTheInternalApiKeepsTheArtists(): void
    {
        $this->giveArtists(PuzzleFixture::PUZZLE_500_01, [ArtistFixture::ARTIST_MILO]);

        $this->messageBus->dispatch(new ApprovePuzzleChangeRequest(
            changeRequestId: PuzzleReportFixture::CHANGE_REQUEST_PENDING,
            puzzleId: PuzzleFixture::PUZZLE_500_01,
            reviewerId: PlayerFixture::PLAYER_ADMIN,
            selectedFields: ['name', 'ean'],
        ));

        self::assertSame([ArtistFixture::ARTIST_MILO_NAME], $this->names($this->freshPuzzle(PuzzleFixture::PUZZLE_500_01)));
    }

    public function testTheApprovalQueueSetsTheArtists(): void
    {
        $puzzle = $this->freshPuzzle(PuzzleFixture::PUZZLE_UNAPPROVED);

        $this->messageBus->dispatch(new ApprovePuzzle(
            puzzleId: PuzzleFixture::PUZZLE_UNAPPROVED,
            reviewerId: PlayerFixture::PLAYER_ADMIN,
            name: $puzzle->name,
            nameLanguage: $puzzle->nameLanguage,
            alternativeNames: $puzzle->alternativeNames(),
            piecesCount: $puzzle->piecesCount,
            eans: $puzzle->eans(),
            brandCodes: $puzzle->brandCodes(),
            recordVersion: PuzzleRecordVersion::ofPuzzle($puzzle),
            artists: ArtistChoices::fromSubmitted(['new:clara  BRUSHWOOD']),
        ));

        $puzzle = $this->freshPuzzle(PuzzleFixture::PUZZLE_UNAPPROVED);
        self::assertTrue($puzzle->approved);
        self::assertSame([ArtistFixture::ARTIST_CLARA], $puzzle->artistIds());
    }

    public function testAPuzzleAddedByTheInternalApiGetsItsArtistsByName(): void
    {
        $puzzleId = Uuid::uuid7();

        $this->messageBus->dispatch(new AddApprovedPuzzle(
            puzzleId: $puzzleId,
            reviewerId: PlayerFixture::PLAYER_ADMIN,
            name: 'Harbour Lights',
            brand: ManufacturerFixture::MANUFACTURER_RAVENSBURGER,
            piecesCount: 1000,
            eans: EanList::fromStored(null),
            brandCodes: BrandCodeList::fromStored(null),
            artists: ArtistChoices::fromNames(['Milo Inkwell', 'Nora Gouache']),
        ));

        self::assertSame([ArtistFixture::ARTIST_MILO_NAME, 'Nora Gouache'], $this->names($this->freshPuzzle($puzzleId->toString())));
    }

    public function testAMergeKeepsEveryArtistTheSurvivorsFirstAndARevertGivesThemBack(): void
    {
        $this->giveArtists(PuzzleFixture::PUZZLE_500_04, [ArtistFixture::ARTIST_MILO]);
        $this->giveArtists(PuzzleFixture::PUZZLE_500_05, [ArtistFixture::ARTIST_CLARA, ArtistFixture::ARTIST_MILO]);

        $mergeRequestId = Uuid::uuid7()->toString();
        $this->messageBus->dispatch(new SubmitPuzzleMergeRequest(
            mergeRequestId: $mergeRequestId,
            sourcePuzzleId: PuzzleFixture::PUZZLE_500_04,
            reporterId: PlayerFixture::PLAYER_REGULAR,
            duplicatePuzzleIds: [PuzzleFixture::PUZZLE_500_05],
        ));
        $this->messageBus->dispatch(new ApprovePuzzleMergeRequest(
            mergeRequestId: $mergeRequestId,
            reviewerId: PlayerFixture::PLAYER_ADMIN,
            survivorPuzzleId: PuzzleFixture::PUZZLE_500_04,
            mergedName: 'Merged Name',
            mergedEans: null,
            mergedBrandCodes: null,
            mergedPiecesCount: 500,
            mergedManufacturerId: ManufacturerFixture::MANUFACTURER_RAVENSBURGER,
            selectedImagePuzzleId: null,
        ));

        self::assertSame(
            [ArtistFixture::ARTIST_MILO_NAME, ArtistFixture::ARTIST_CLARA_NAME],
            $this->names($this->freshPuzzle(PuzzleFixture::PUZZLE_500_04)),
        );
        self::assertSame(0, $this->countRows('SELECT COUNT(*) FROM puzzle_artist WHERE puzzle_id = :puzzleId', ['puzzleId' => PuzzleFixture::PUZZLE_500_05]));

        $this->messageBus->dispatch(new RevertPuzzleMergeRequest(
            mergeRequestId: $mergeRequestId,
            survivorPuzzleId: PuzzleFixture::PUZZLE_500_04,
            adminId: PlayerFixture::PLAYER_ADMIN,
        ));

        self::assertSame([ArtistFixture::ARTIST_MILO_NAME], $this->names($this->freshPuzzle(PuzzleFixture::PUZZLE_500_04)));
        self::assertSame(
            [ArtistFixture::ARTIST_CLARA_NAME, ArtistFixture::ARTIST_MILO_NAME],
            $this->names($this->freshPuzzle(PuzzleFixture::PUZZLE_500_05)),
        );
    }

    public function testAMergeKeepsAtMostFiveArtists(): void
    {
        $artists = [];

        foreach (['A One', 'B Two', 'C Three', 'D Four', 'E Five', 'F Six'] as $name) {
            $artists[] = $name;
        }

        $this->edit(PuzzleFixture::PUZZLE_500_04, ArtistChoices::fromNames(array_slice($artists, 0, 4)));
        $this->edit(PuzzleFixture::PUZZLE_500_05, ArtistChoices::fromNames(array_slice($artists, 2, 4)));

        $mergeRequestId = Uuid::uuid7()->toString();
        $this->messageBus->dispatch(new SubmitPuzzleMergeRequest(
            mergeRequestId: $mergeRequestId,
            sourcePuzzleId: PuzzleFixture::PUZZLE_500_04,
            reporterId: PlayerFixture::PLAYER_REGULAR,
            duplicatePuzzleIds: [PuzzleFixture::PUZZLE_500_05],
        ));
        $this->messageBus->dispatch(new ApprovePuzzleMergeRequest(
            mergeRequestId: $mergeRequestId,
            reviewerId: PlayerFixture::PLAYER_ADMIN,
            survivorPuzzleId: PuzzleFixture::PUZZLE_500_04,
            mergedName: 'Merged Name',
            mergedEans: null,
            mergedBrandCodes: null,
            mergedPiecesCount: 500,
            mergedManufacturerId: ManufacturerFixture::MANUFACTURER_RAVENSBURGER,
            selectedImagePuzzleId: null,
        ));

        self::assertSame(['A One', 'B Two', 'C Three', 'D Four', 'E Five'], $this->names($this->freshPuzzle(PuzzleFixture::PUZZLE_500_04)));
    }

    public function testAMergeTakesTheReviewersArtistsInsteadOfTheUnion(): void
    {
        $this->giveArtists(PuzzleFixture::PUZZLE_500_04, [ArtistFixture::ARTIST_MILO]);
        $this->giveArtists(PuzzleFixture::PUZZLE_500_05, [ArtistFixture::ARTIST_CLARA]);

        $mergeRequestId = Uuid::uuid7()->toString();
        $this->messageBus->dispatch(new SubmitPuzzleMergeRequest(
            mergeRequestId: $mergeRequestId,
            sourcePuzzleId: PuzzleFixture::PUZZLE_500_04,
            reporterId: PlayerFixture::PLAYER_REGULAR,
            duplicatePuzzleIds: [PuzzleFixture::PUZZLE_500_05],
        ));
        $this->messageBus->dispatch(new ApprovePuzzleMergeRequest(
            mergeRequestId: $mergeRequestId,
            reviewerId: PlayerFixture::PLAYER_ADMIN,
            survivorPuzzleId: PuzzleFixture::PUZZLE_500_04,
            mergedName: 'Merged Name',
            mergedEans: null,
            mergedBrandCodes: null,
            mergedPiecesCount: 500,
            mergedManufacturerId: ManufacturerFixture::MANUFACTURER_RAVENSBURGER,
            selectedImagePuzzleId: null,
            mergedArtists: ArtistChoices::fromSubmitted([ArtistFixture::ARTIST_CLARA, 'new:Merge Painter']),
        ));

        self::assertSame(
            [ArtistFixture::ARTIST_CLARA_NAME, 'Merge Painter'],
            $this->names($this->freshPuzzle(PuzzleFixture::PUZZLE_500_04)),
        );
        self::assertSame(0, $this->countRows('SELECT COUNT(*) FROM puzzle_artist WHERE puzzle_id = :puzzleId', ['puzzleId' => PuzzleFixture::PUZZLE_500_05]));
    }

    public function testAMergeWithAnArtistThatNoLongerExistsChangesNothing(): void
    {
        $mergeRequestId = Uuid::uuid7()->toString();
        $this->messageBus->dispatch(new SubmitPuzzleMergeRequest(
            mergeRequestId: $mergeRequestId,
            sourcePuzzleId: PuzzleFixture::PUZZLE_500_04,
            reporterId: PlayerFixture::PLAYER_REGULAR,
            duplicatePuzzleIds: [PuzzleFixture::PUZZLE_500_05],
        ));

        try {
            $this->messageBus->dispatch(new ApprovePuzzleMergeRequest(
                mergeRequestId: $mergeRequestId,
                reviewerId: PlayerFixture::PLAYER_ADMIN,
                survivorPuzzleId: PuzzleFixture::PUZZLE_500_04,
                mergedName: 'Merged Name',
                mergedEans: null,
                mergedBrandCodes: null,
                mergedPiecesCount: 500,
                mergedManufacturerId: ManufacturerFixture::MANUFACTURER_RAVENSBURGER,
                selectedImagePuzzleId: null,
                mergedArtists: ArtistChoices::fromSubmitted([Uuid::uuid7()->toString()]),
            ));
            self::fail('The merge should be refused');
        } catch (InvalidPuzzleValues) {
            // Refused before anything changed
        }

        self::assertSame(1, $this->countRows('SELECT COUNT(*) FROM puzzle WHERE id = :puzzleId', ['puzzleId' => PuzzleFixture::PUZZLE_500_05]));
    }

    private function edit(string $puzzleId, null|ArtistChoices $artists, null|int $piecesCount = null): void
    {
        $puzzle = $this->freshPuzzle($puzzleId);

        $this->messageBus->dispatch(new EditPuzzle(
            puzzleId: $puzzleId,
            editorId: PlayerFixture::PLAYER_ADMIN,
            values: new PuzzleRecordValues(
                name: $puzzle->name,
                nameLanguage: $puzzle->nameLanguage,
                alternativeNames: $puzzle->alternativeNames(),
                manufacturerId: $puzzle->manufacturer?->id->toString(),
                piecesCount: $piecesCount ?? $puzzle->piecesCount,
                eans: $puzzle->eans(),
                brandCodes: $puzzle->brandCodes(),
                recordVersion: PuzzleRecordVersion::ofPuzzle($puzzle),
                artists: $artists,
            ),
        ));
    }

    /**
     * @param list<string> $artistIds
     */
    private function giveArtists(string $puzzleId, array $artistIds): void
    {
        $this->edit($puzzleId, ArtistChoices::fromSubmitted($artistIds));
    }

    private function freshPuzzle(string $puzzleId): Puzzle
    {
        $this->entityManager->clear();

        return $this->puzzleRepository->get($puzzleId);
    }

    /**
     * @return list<string>
     */
    private function names(Puzzle $puzzle): array
    {
        return array_map(static fn (Artist $artist): string => $artist->name, $puzzle->artists());
    }

    /**
     * @param array<string, string> $parameters
     */
    private function countRows(string $sql, array $parameters = []): int
    {
        $count = $this->entityManager->getConnection()->fetchOne($sql, $parameters);
        self::assertIsNumeric($count);

        return (int) $count;
    }

    private function lastDecision(string $puzzleId): PuzzleModerationDecision
    {
        $decisions = $this->entityManager->getRepository(PuzzleModerationDecision::class)->findBy(
            ['puzzleId' => $puzzleId, 'action' => PuzzleModerationAction::PuzzleEdited],
            ['decidedAt' => 'DESC', 'id' => 'DESC'],
        );

        self::assertNotEmpty($decisions);

        return $decisions[0];
    }
}
