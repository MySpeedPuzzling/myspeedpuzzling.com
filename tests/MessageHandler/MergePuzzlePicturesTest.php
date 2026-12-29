<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\ApprovePuzzleMergeRequest;
use SpeedPuzzling\Web\Message\RevertPuzzleMergeRequest;
use SpeedPuzzling\Web\Message\SubmitPuzzleMergeRequest;
use SpeedPuzzling\Web\Query\GetStoredFileReferences;
use SpeedPuzzling\Web\Tests\DataFixtures\ManufacturerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\PuzzlePictureSeeding;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * No picture beside the main one is lost by a merge, and its revert gives them back (MergedPuzzlePictures) - against the
 * real table with its one-box index, which must hold at every moment of the flush.
 */
final class MergePuzzlePicturesTest extends KernelTestCase
{
    private const string SURVIVOR = PuzzleFixture::PUZZLE_500_04;
    private const string MERGED = PuzzleFixture::PUZZLE_500_05;
    private const string MERGED_TOO = PuzzleFixture::PUZZLE_500_03;

    private MessageBusInterface $messageBus;
    private Connection $database;
    private EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->messageBus = self::getContainer()->get(MessageBusInterface::class);
        $this->database = self::getContainer()->get(Connection::class);
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
    }

    public function testTheSurvivorKeepsItsBoxAndTheOtherBoxBecomesAFurtherPicture(): void
    {
        PuzzlePictureSeeding::picture($this->database, self::SURVIVOR, 'survivor-box.jpg');
        PuzzlePictureSeeding::picture($this->database, self::SURVIVOR, 'survivor-back.jpg', 'other', 1);
        $box = PuzzlePictureSeeding::picture($this->database, self::MERGED, 'merged-box.jpg');

        $request = $this->merge(self::MERGED);

        self::assertSame(['merged-box.jpg' => ['other', 2], 'survivor-back.jpg' => ['other', 1], 'survivor-box.jpg' => ['box', 0]], $this->pictures(self::SURVIVOR));

        $this->revert($request);

        self::assertSame(['survivor-back.jpg' => ['other', 1], 'survivor-box.jpg' => ['box', 0]], $this->pictures(self::SURVIVOR));
        self::assertSame(['merged-box.jpg' => ['box', 0]], $this->pictures(self::MERGED));
        self::assertSame($box, PuzzlePictureSeeding::rows($this->database, self::MERGED)[0]['id']);
    }

    public function testASurvivorWithoutABoxTakesTheFirstOneOfTwoMergedPuzzles(): void
    {
        PuzzlePictureSeeding::picture($this->database, self::MERGED, 'box-a.jpg');
        PuzzlePictureSeeding::picture($this->database, self::MERGED_TOO, 'box-b.jpg');

        $this->merge(self::MERGED, self::MERGED_TOO);

        $pictures = $this->pictures(self::SURVIVOR);
        self::assertSame(['box-a.jpg', 'box-b.jpg'], array_keys($pictures));
        self::assertEqualsCanonicalizing(['box', 'other'], array_column($pictures, 0));
    }

    public function testAPictureWithNoPlaceLeftStaysInTheAuditAndComesBackWithTheRevert(): void
    {
        PuzzlePictureSeeding::picture($this->database, self::SURVIVOR, 'survivor-box.jpg');

        foreach (range(0, 3) as $position) {
            PuzzlePictureSeeding::picture($this->database, self::SURVIVOR, "survivor-{$position}.jpg", 'other', $position);
        }

        $id = PuzzlePictureSeeding::picture($this->database, self::MERGED, 'merged-box.jpg');

        $request = $this->merge(self::MERGED);

        self::assertCount(5, $this->pictures(self::SURVIVOR));
        self::assertArrayNotHasKey('merged-box.jpg', $this->pictures(self::SURVIVOR));
        $references = self::getContainer()->get(GetStoredFileReferences::class);
        self::assertSame([], $references->referencedAmong(['merged-box.jpg']));
        self::assertSame(['merged-box.jpg' => true], $references->neededByHistoryAmong(['merged-box.jpg']), 'the revert needs the file');

        $this->revert($request);

        self::assertCount(5, $this->pictures(self::SURVIVOR));
        self::assertSame(['merged-box.jpg' => ['box', 0]], $this->pictures(self::MERGED));
        [$row] = PuzzlePictureSeeding::rows($this->database, self::MERGED);
        self::assertSame($id, $row['id']);
        self::assertSame(PlayerFixture::PLAYER_REGULAR, $this->database->fetchOne('SELECT added_by_id FROM puzzle_picture WHERE id = :id', ['id' => $id]));
    }

    public function testAPictureReplacedAfterTheMergeStaysOnTheSurvivor(): void
    {
        $id = PuzzlePictureSeeding::picture($this->database, self::MERGED, 'merged-box.jpg');
        $request = $this->merge(self::MERGED);
        self::assertSame(['merged-box.jpg' => ['box', 0]], $this->pictures(self::SURVIVOR));

        $this->database->update('puzzle_picture', ['path' => 'a-better-one.jpg'], ['id' => $id]);
        $this->entityManager->clear();

        $this->revert($request);

        self::assertSame(['a-better-one.jpg' => ['box', 0]], $this->pictures(self::SURVIVOR));
        self::assertSame([], $this->pictures(self::MERGED));
        $details = $this->database->fetchOne("SELECT details::text FROM puzzle_moderation_decision WHERE action = 'merge_request_reverted'");
        self::assertIsString($details);
        $details = json_decode($details, true);
        self::assertIsArray($details);
        self::assertIsArray($details['notRestored'] ?? null);
        self::assertSame(1, $details['notRestored']['puzzlePictures'] ?? null);
    }

    private function merge(string ...$merged): string
    {
        $request = Uuid::uuid7()->toString();
        $this->messageBus->dispatch(new SubmitPuzzleMergeRequest($request, self::SURVIVOR, PlayerFixture::PLAYER_REGULAR, array_values($merged)));
        $this->messageBus->dispatch(new ApprovePuzzleMergeRequest(
            mergeRequestId: $request,
            reviewerId: PlayerFixture::PLAYER_ADMIN,
            survivorPuzzleId: self::SURVIVOR,
            mergedName: 'Merged Name',
            mergedEans: null,
            mergedBrandCodes: null,
            mergedPiecesCount: 500,
            mergedManufacturerId: ManufacturerFixture::MANUFACTURER_RAVENSBURGER,
            selectedImagePuzzleId: null,
        ));
        $this->entityManager->clear();

        return $request;
    }

    private function revert(string $request): void
    {
        $this->messageBus->dispatch(new RevertPuzzleMergeRequest($request, PlayerFixture::PLAYER_ADMIN, self::SURVIVOR));
        $this->entityManager->clear();
    }

    /**
     * @return array<string, array{string, int}> path => kind, position
     */
    private function pictures(string $puzzleId): array
    {
        $pictures = [];

        foreach (PuzzlePictureSeeding::rows($this->database, $puzzleId) as $row) {
            $pictures[$row['path']] = [$row['kind'], $row['position']];
        }

        return $pictures;
    }
}
