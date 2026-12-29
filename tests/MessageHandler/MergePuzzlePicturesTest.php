<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use League\Flysystem\Filesystem;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\BoxPictureChangedMeanwhile;
use SpeedPuzzling\Web\Exceptions\InvalidPuzzleValues;
use SpeedPuzzling\Web\Exceptions\PuzzleIsStillSecret;
use SpeedPuzzling\Web\Message\ApprovePuzzleMergeRequest;
use SpeedPuzzling\Web\Message\PutBothPicturesBack;
use SpeedPuzzling\Web\Message\RevertPuzzleMergeRequest;
use SpeedPuzzling\Web\Message\SubmitPuzzleMergeRequest;
use SpeedPuzzling\Web\Query\GetPuzzleHistory;
use SpeedPuzzling\Web\Query\GetStoredFileReferences;
use SpeedPuzzling\Web\Tests\DataFixtures\ManufacturerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\PuzzlePictureSeeding;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;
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
        self::assertSame(1, $this->picturesNotRestored());
    }

    public function testTheOtherMainPictureStaysAsTheBoxPictureAndTheRevertTakesItAway(): void
    {
        $this->mainPictures(['survivor.jpg', 'merged.jpg']);

        $request = $this->merge(self::MERGED, keep: self::MERGED);

        [$box] = PuzzlePictureSeeding::rows($this->database, self::SURVIVOR);
        self::assertSame('box', $box['kind']);
        self::assertNotContains($box['path'], ['survivor.jpg', 'merged.jpg'], 'a file of its own, under a random name');
        self::assertSame('picture merged.jpg', $this->files()->read($box['path']));
        self::assertSame('survivor.jpg', $this->mainPicture(self::SURVIVOR));
        self::assertSame(PlayerFixture::PLAYER_ADMIN, $this->database->fetchOne('SELECT added_by_id FROM puzzle_picture WHERE id = :id', ['id' => $box['id']]));

        $this->revert($request);

        self::assertSame([], $this->pictures(self::SURVIVOR));
        self::assertSame([], $this->pictures(self::MERGED));
        self::assertSame('survivor.jpg', $this->mainPicture(self::SURVIVOR));
        self::assertSame('merged.jpg', $this->mainPicture(self::MERGED));
        self::assertNull($this->picturesNotRestored());
    }

    public function testTheSurvivorsOwnMainPictureStaysAsTheBoxPictureWhenAnotherOneIsPicked(): void
    {
        $this->mainPictures(['survivor.jpg', 'merged.jpg']);

        $this->merge(self::MERGED, keep: self::SURVIVOR, main: self::MERGED);

        [$box] = PuzzlePictureSeeding::rows($this->database, self::SURVIVOR);
        self::assertSame('picture survivor.jpg', $this->files()->read($box['path']));
        self::assertSame('merged.jpg', $this->mainPicture(self::SURVIVOR));

        // Its line in the history changed both pictures, so both can go back while the puzzles stay merged
        [$line] = self::getContainer()->get(GetPuzzleHistory::class)->forPuzzle(self::SURVIVOR);
        self::assertTrue($line->leftBothPictures('merged.jpg', $box['path']));
        self::assertNotNull($line->decisionId);
        $this->entityManager->clear();
        $this->messageBus->dispatch(new PutBothPicturesBack(self::SURVIVOR, $line->decisionId, PlayerFixture::PLAYER_ADMIN));

        $main = $this->mainPicture(self::SURVIVOR);
        self::assertIsString($main);
        self::assertSame('picture survivor.jpg', $this->files()->read($main));
        self::assertSame([], $this->pictures(self::SURVIVOR));
    }

    public function testTheBoxPictureOfTheSurvivorGoesToTheHistoryAndComesBackAsItWas(): void
    {
        $this->mainPictures(['survivor.jpg', 'merged.jpg']);
        $own = PuzzlePictureSeeding::picture($this->database, self::SURVIVOR, 'survivor-box.jpg');
        PuzzlePictureSeeding::picture($this->database, self::MERGED, 'merged-box.jpg');

        $request = $this->merge(self::MERGED, keep: self::MERGED);

        $pictures = $this->pictures(self::SURVIVOR);
        self::assertArrayNotHasKey('survivor-box.jpg', $pictures);
        self::assertSame(['other', 0], $pictures['merged-box.jpg']);
        self::assertCount(2, $pictures);

        // "Use as the box picture" on the merge's line, still its uploader's
        [$line] = self::getContainer()->get(GetPuzzleHistory::class)->forPuzzle(self::SURVIVOR);
        self::assertSame('survivor-box.jpg', $line->previousBoxImage);
        self::assertSame(PlayerFixture::PLAYER_REGULAR, $line->previousBoxAddedById);
        self::assertSame(['survivor-box.jpg' => true], self::getContainer()->get(GetStoredFileReferences::class)->neededByHistoryAmong(['survivor-box.jpg']));

        $this->revert($request);

        self::assertSame(['survivor-box.jpg' => ['box', 0]], $this->pictures(self::SURVIVOR));
        self::assertSame(['merged-box.jpg' => ['box', 0]], $this->pictures(self::MERGED));
        self::assertSame(
            [$own, PlayerFixture::PLAYER_REGULAR],
            $this->database->fetchNumeric('SELECT id, added_by_id FROM puzzle_picture WHERE puzzle_id = :id', ['id' => self::SURVIVOR]),
        );
    }

    public function testABoxPictureChangedAfterTheMergeStaysWhenItIsTakenBack(): void
    {
        $this->mainPictures(['survivor.jpg', 'merged.jpg']);
        PuzzlePictureSeeding::picture($this->database, self::SURVIVOR, 'survivor-box.jpg');
        $request = $this->merge(self::MERGED, keep: self::MERGED);
        $this->database->executeStatement("UPDATE puzzle_picture SET path = 'a-better-one.jpg' WHERE puzzle_id = :id", ['id' => self::SURVIVOR]);
        $this->entityManager->clear();

        $this->revert($request);

        self::assertSame(['a-better-one.jpg' => ['box', 0]], $this->pictures(self::SURVIVOR));
        self::assertSame(1, $this->picturesNotRestored());
    }

    public function testOneOfThreePicturesStaysAsTheBoxPicture(): void
    {
        $this->mainPictures(['survivor.jpg', 'merged.jpg', 'merged-too.jpg']);

        $this->merge(self::MERGED, self::MERGED_TOO, keep: self::MERGED_TOO);

        [$box] = PuzzlePictureSeeding::rows($this->database, self::SURVIVOR);
        self::assertSame('picture merged-too.jpg', $this->files()->read($box['path']));
    }

    public function testTheOldPictureStaysAsTheBoxPictureBesideANewPhoto(): void
    {
        $this->mainPictures(['survivor.jpg', null]);

        $this->merge(self::MERGED, keep: self::SURVIVOR, photo: PuzzlePictureSeeding::photo());

        [$box] = PuzzlePictureSeeding::rows($this->database, self::SURVIVOR);
        self::assertSame('picture survivor.jpg', $this->files()->read($box['path']));
        self::assertNotSame('survivor.jpg', $this->mainPicture(self::SURVIVOR));
    }

    /**
     * @param array<string, string> $boxPicturesShown
     * @param class-string<\Throwable> $expected
     */
    #[DataProvider('provideRefused')]
    public function testARefusedChoiceChangesNothing(string $keep, null|string $main, array $boxPicturesShown, bool $hidden, string $expected): void
    {
        $this->mainPictures(['survivor.jpg', 'merged.jpg']);
        PuzzlePictureSeeding::picture($this->database, self::MERGED, 'merged-box.jpg');

        if ($hidden) {
            $this->database->update('puzzle', ['hide_image_until' => '2099-01-01 00:00:00'], ['id' => self::MERGED]);
            $this->entityManager->clear();
        }

        $refused = null;

        try {
            $this->merge(self::MERGED, keep: $keep, main: $main, boxPicturesShown: $boxPicturesShown);
        } catch (\Throwable $exception) {
            $refused = $exception;
        }

        self::assertInstanceOf($expected, $refused);

        self::assertSame([], $this->pictures(self::SURVIVOR));
        self::assertSame(['merged-box.jpg' => ['box', 0]], $this->pictures(self::MERGED));
    }

    /**
     * @return iterable<string, array{string, null|string, array<string, string>, bool, class-string<\Throwable>}>
     */
    public static function provideRefused(): iterable
    {
        yield 'the main picture itself' => [self::SURVIVOR, null, [], false, InvalidPuzzleValues::class];
        yield 'the main picture itself, picked' => [self::MERGED, self::MERGED, [], false, InvalidPuzzleValues::class];
        yield 'of a puzzle outside the merge' => [self::MERGED_TOO, null, [], false, InvalidPuzzleValues::class];
        yield 'another box picture meanwhile' => [self::MERGED, null, [self::SURVIVOR => '', self::MERGED => 'an-older-box.jpg'], false, BoxPictureChangedMeanwhile::class];
        yield 'a hidden picture' => [self::MERGED, null, [], true, PuzzleIsStillSecret::class];
    }

    /**
     * @param array{null|string, null|string, 2?: string} $names Of the survivor, the merged one and the second merged one
     */
    private function mainPictures(array $names): void
    {
        foreach ($names as $index => $name) {
            $this->database->update('puzzle', ['image' => $name, 'image_ratio' => 1.4], ['id' => [self::SURVIVOR, self::MERGED, self::MERGED_TOO][$index]]);

            if ($name !== null) {
                $this->files()->write($name, 'picture ' . $name);
            }
        }

        $this->entityManager->clear();
    }

    private function mainPicture(string $puzzleId): mixed
    {
        return $this->database->fetchOne('SELECT image FROM puzzle WHERE id = :id', ['id' => $puzzleId]);
    }

    private function files(): Filesystem
    {
        return self::getContainer()->get(Filesystem::class);
    }

    private function picturesNotRestored(): mixed
    {
        $details = $this->database->fetchOne("SELECT details::text FROM puzzle_moderation_decision WHERE action = 'merge_request_reverted'");
        self::assertIsString($details);
        $details = json_decode($details, true);
        self::assertIsArray($details);
        self::assertIsArray($details['notRestored'] ?? null);

        return $details['notRestored']['puzzlePictures'] ?? null;
    }

    /**
     * @param array<string, string> $boxPicturesShown
     */
    private function merge(string $first, null|string $second = null, null|string $keep = null, null|string $main = null, array $boxPicturesShown = [], null|UploadedFile $photo = null): string
    {
        $merged = array_values(array_filter([$first, $second], is_string(...)));
        $request = Uuid::uuid7()->toString();
        $this->messageBus->dispatch(new SubmitPuzzleMergeRequest($request, self::SURVIVOR, PlayerFixture::PLAYER_REGULAR, $merged));
        $this->messageBus->dispatch(new ApprovePuzzleMergeRequest(
            mergeRequestId: $request,
            reviewerId: PlayerFixture::PLAYER_ADMIN,
            survivorPuzzleId: self::SURVIVOR,
            mergedName: 'Merged Name',
            mergedEans: null,
            mergedBrandCodes: null,
            mergedPiecesCount: 500,
            mergedManufacturerId: ManufacturerFixture::MANUFACTURER_RAVENSBURGER,
            selectedImagePuzzleId: $main,
            uploadedImage: $photo,
            keptAsBoxPuzzleId: $keep,
            boxPicturesShown: $boxPicturesShown,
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
