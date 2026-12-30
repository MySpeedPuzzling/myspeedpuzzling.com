<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use League\Flysystem\Filesystem;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Entity\Puzzle;
use SpeedPuzzling\Web\Entity\PuzzleBox;
use SpeedPuzzling\Web\Entity\PuzzleChangeRequest;
use SpeedPuzzling\Web\Entity\PuzzleMergeAudit;
use SpeedPuzzling\Web\Message\DeleteOnlineReferenceImage;
use SpeedPuzzling\Web\Message\DeletePlayerStoredFiles;
use SpeedPuzzling\Web\MessageHandler\DeleteOnlineReferenceImageHandler;
use SpeedPuzzling\Web\MessageHandler\DeletePlayerStoredFilesHandler;
use SpeedPuzzling\Web\Query\GetStoredFileReferences;
use SpeedPuzzling\Web\Services\DeleteUnreferencedStoredFiles;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineReferenceImages;
use SpeedPuzzling\Web\Services\PuzzleBoxes\PuzzleBoxDecisionLog;
use SpeedPuzzling\Web\Services\PuzzleMergeSnapshotBuilder;
use SpeedPuzzling\Web\Services\PuzzleModerationDecisionRecorder;
use SpeedPuzzling\Web\Services\PuzzleOriginalImageArchive;
use SpeedPuzzling\Web\Services\PuzzleRecordUpdater;
use SpeedPuzzling\Web\Services\UnofficialResults\UnofficialResultPhotos;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\CopyPhotoLimits;
use SpeedPuzzling\Web\Value\MergeDecisionSource;
use SpeedPuzzling\Web\Value\PuzzleModerationAction;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * A replaced puzzle picture is shown by no puzzle, but "Restore this picture" and taking a merge back still need its
 * file (docs/features/puzzle-approvals.md): a general clean-up keeps what the puzzles' history names. Files deleted for
 * somebody's privacy are never kept because of a log.
 */
final class ReplacedPuzzlePicturesStayTest extends KernelTestCase
{
    private const string OLD = 'brand-old-picture-500-0a1b2c3d.jpg';

    private EntityManagerInterface $entityManager;
    private Filesystem $filesystem;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->filesystem = self::getContainer()->get(Filesystem::class);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function sources(): iterable
    {
        yield 'the picture before an edit, an approval or a restore' => ['before'];
        yield 'the picture after an edit that was replaced since' => ['after'];
        yield 'the picture a moderator confirmed' => ['confirmed'];
        yield 'the picture of a box' => ['box'];
        yield 'the picture of a box before a change' => ['boxBefore'];
        yield 'the picture of a box made by a split' => ['newBox'];
        yield 'the file a restored picture was copied from' => ['restoredFrom'];
        yield 'the archive copy, in the decision log' => ['archiveInLog'];
        yield 'the archive copy, on the change request' => ['archiveOnRequest'];
        yield 'the survivor before a merge' => ['survivorBefore'];
        yield 'the survivor after a merge' => ['survivorAfter'];
        yield 'a puzzle merged away' => ['merged'];
        yield 'the box picture before an edit' => ['boxImageBefore'];
        yield 'the box picture after an edit that was replaced since' => ['boxImageAfter'];
    }

    #[DataProvider('sources')]
    public function testAGeneralCleanUpKeepsAPictureTheHistoryNames(string $source): void
    {
        $path = str_starts_with($source, 'archive')
            ? PuzzleOriginalImageArchive::pathFor(PuzzleFixture::PUZZLE_500_01, self::OLD)
            : self::OLD;
        $nobodyNames = 'brand-forgotten-500-9f8e7d6c.jpg';
        $this->filesystem->write($path, 'jpeg');
        $this->filesystem->write($nobodyNames, 'jpeg');

        $this->nameIn($source, $path);

        self::assertSame([], self::getContainer()->get(GetStoredFileReferences::class)->referencedAmong([$path]), 'No row shows it any more');
        self::assertSame([$nobodyNames], self::getContainer()->get(DeleteUnreferencedStoredFiles::class)([$path, $nobodyNames]));
        self::assertTrue($this->filesystem->fileExists($path));
        self::assertFalse($this->filesystem->fileExists($nobodyNames));
    }

    public function testAPictureStaysWhenItsChangeRequestWentWithTheSendersAccount(): void
    {
        $this->filesystem->write(self::OLD, 'jpeg');
        $request = $this->changeRequest(self::OLD);
        $this->nameIn('before', self::OLD);

        $references = self::getContainer()->get(GetStoredFileReferences::class);
        self::assertSame([self::OLD => true], $references->referencedAmong([self::OLD]));

        self::getContainer()->get(Connection::class)->delete('puzzle_change_request', ['id' => $request->id->toString()]);

        self::assertSame([], $references->referencedAmong([self::OLD]));
        self::assertSame([], self::getContainer()->get(DeleteUnreferencedStoredFiles::class)([self::OLD]));
        self::assertTrue($this->filesystem->fileExists(self::OLD));
    }

    /**
     * No log names such a file today - and if one ever does, the deletion somebody has a right to still happens.
     */
    public function testAFileDeletedForPrivacyIsNeverKeptBecauseALogNamesIt(): void
    {
        $gonePlayer = Uuid::uuid7()->toString();
        $ofPlayer = "players/$gonePlayer/finished-1700000000.jpg";
        $avatar = "avatars/$gonePlayer-1700000000.jpg";
        $reference = OnlineReferenceImages::objectKey(Uuid::uuid7()->toString(), Uuid::uuid7()->toString(), Uuid::uuid7()->toString());
        $unofficial = UnofficialResultPhotos::DIRECTORY . Uuid::uuid7()->toString() . '.jpg';
        $copyPhoto = CopyPhotoLimits::directoryOf($gonePlayer) . 'photo.jpg';

        foreach ([$ofPlayer, $avatar, $reference, $unofficial, $copyPhoto] as $path) {
            $this->filesystem->write($path, 'jpeg');
            $this->nameIn('before', $path);
            $this->nameIn('merged', $path);
        }

        self::getContainer()->get(DeletePlayerStoredFilesHandler::class)(new DeletePlayerStoredFiles($gonePlayer, [$avatar]));
        self::getContainer()->get(DeleteOnlineReferenceImageHandler::class)(new DeleteOnlineReferenceImage($reference));
        self::getContainer()->get(DeleteUnreferencedStoredFiles::class)([$unofficial, $copyPhoto]);

        foreach ([$ofPlayer, $avatar, $reference, $unofficial, $copyPhoto] as $path) {
            self::assertFalse($this->filesystem->fileExists($path), "$path is deleted");
        }
    }

    /**
     * Written with the classes that write the logs, so a renamed key fails here.
     */
    private function nameIn(string $source, string $path): void
    {
        $puzzle = $this->entityManager->find(Puzzle::class, PuzzleFixture::PUZZLE_500_01);
        self::assertNotNull($puzzle);
        $now = $puzzle->image;
        // Only while the snapshot is taken - the puzzle itself never has the old picture in the database
        $puzzle->image = $path;
        $record = PuzzleRecordUpdater::snapshot($puzzle);
        $merge = self::getContainer()->get(PuzzleMergeSnapshotBuilder::class)->puzzleToArray($puzzle);
        $puzzle->image = $now;

        match ($source) {
            'before' => $this->decision(['image' => 'upload', 'before' => $record, 'after' => PuzzleRecordUpdater::snapshot($puzzle)]),
            'after' => $this->decision(['image' => 'upload', 'before' => PuzzleRecordUpdater::snapshot($puzzle), 'after' => $record]),
            'confirmed' => $this->decision(['image' => $path], PuzzleModerationAction::PictureConfirmed),
            'box' => $this->decision(self::boxSnapshot($path), PuzzleModerationAction::BoxEdited),
            'boxBefore' => $this->decision([...self::boxSnapshot(null), 'before' => self::boxSnapshot($path)], PuzzleModerationAction::BoxEdited),
            'newBox' => $this->decision([...self::boxSnapshot(null), 'newBox' => self::boxSnapshot($path)], PuzzleModerationAction::BoxSplit),
            'restoredFrom' => $this->decision(['image' => 'restored', 'restoredFrom' => $path]),
            'archiveInLog' => $this->decision(['image' => 'proposed', 'originalArchivePath' => $path]),
            'archiveOnRequest' => $this->changeRequest(null)->originalArchived($path),
            'survivorBefore' => $this->merge(['survivorPuzzle' => $merge, 'mergedPuzzles' => []], ['survivorPuzzle' => []]),
            'survivorAfter' => $this->merge(['survivorPuzzle' => []], ['survivorPuzzle' => $merge]),
            // Written by PuzzleRecordUpdater (EditPuzzleBoxPictureTest); those of a merge: MergePuzzlePicturesTest
            'boxImageBefore' => $this->decision(['image' => 'keep', 'before' => ['boxImage' => $path], 'after' => ['boxImage' => null]]),
            'boxImageAfter' => $this->decision(['image' => 'keep', 'before' => ['boxImage' => null], 'after' => ['boxImage' => $path]]),
            'merged' => $this->merge(['survivorPuzzle' => [], 'mergedPuzzles' => [['image' => null], $merge]], ['survivorPuzzle' => []]),
            default => self::fail("Unknown source $source"),
        };

        $this->entityManager->flush();
    }

    /**
     * @return array<string, mixed>
     */
    private static function boxSnapshot(null|string $picture): array
    {
        $box = new PuzzleBox(
            id: Uuid::uuid7(),
            name: 'Two in one box',
            ean: null,
            puzzlesCount: 2,
            confirmedAt: TestClock::now(),
            confirmedById: Uuid::fromString(PlayerFixture::PLAYER_ADMIN),
        );
        $box->changePicture($picture);

        return PuzzleBoxDecisionLog::snapshot($box, []);
    }

    /**
     * @param array<string, mixed> $details
     */
    private function decision(array $details, PuzzleModerationAction $action = PuzzleModerationAction::PuzzleEdited): void
    {
        self::getContainer()->get(PuzzleModerationDecisionRecorder::class)->record($action, $this->player(), details: $details);
    }

    /**
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     */
    private function merge(array $before, array $after): void
    {
        $this->entityManager->persist(new PuzzleMergeAudit(
            id: Uuid::uuid7(),
            mergeRequestId: Uuid::uuid7(),
            survivorPuzzleId: Uuid::fromString(PuzzleFixture::PUZZLE_500_01),
            performedAt: TestClock::now(),
            performedBy: null,
            decisionSource: MergeDecisionSource::AdminUi,
            snapshotBefore: $before,
            snapshotAfter: $after,
        ));
    }

    private function changeRequest(null|string $originalImage): PuzzleChangeRequest
    {
        $puzzle = $this->entityManager->find(Puzzle::class, PuzzleFixture::PUZZLE_500_01);
        self::assertNotNull($puzzle);

        $request = new PuzzleChangeRequest(
            id: Uuid::uuid7(),
            puzzle: $puzzle,
            reporter: $this->player(),
            submittedAt: TestClock::now(),
            originalImage: $originalImage,
        );
        $this->entityManager->persist($request);
        $this->entityManager->flush();

        return $request;
    }

    private function player(): Player
    {
        $player = $this->entityManager->find(Player::class, PlayerFixture::PLAYER_ADMIN);
        self::assertNotNull($player);

        return $player;
    }
}
