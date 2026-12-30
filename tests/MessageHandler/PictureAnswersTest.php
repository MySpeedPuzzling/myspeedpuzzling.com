<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use League\Flysystem\Filesystem;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\PuzzleChangeRequest;
use SpeedPuzzling\Web\Exceptions\InvalidPuzzleValues;
use SpeedPuzzling\Web\Exceptions\PuzzleImageChangedMeanwhile;
use SpeedPuzzling\Web\Exceptions\PuzzleImageNotRestorable;
use SpeedPuzzling\Web\Exceptions\PuzzleIsStillSecret;
use SpeedPuzzling\Web\Message\ApprovePuzzleChangeRequest;
use SpeedPuzzling\Web\Message\PutBothPicturesBack;
use SpeedPuzzling\Web\Message\UseEarlierPictureAsBoxPicture;
use SpeedPuzzling\Web\Query\GetPuzzleChangeRequests;
use SpeedPuzzling\Web\Query\GetPuzzleHistory;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\PuzzleChangeRequestRepository;
use SpeedPuzzling\Web\Repository\PuzzleRepository;
use SpeedPuzzling\Web\Results\ProposedChangeOutcome;
use SpeedPuzzling\Web\Results\PuzzleChangeRequestOutcome;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\PuzzlePictureSeeding;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\MergeDecisionSource;
use SpeedPuzzling\Web\Value\PictureAnswer;
use SpeedPuzzling\Web\Value\ProposedChangeResult;
use SpeedPuzzling\Web\Value\ProposedPicturePlace;
use SpeedPuzzling\Web\Value\PuzzleChangeRequestSource;
use SpeedPuzzling\Web\Value\PuzzleImageFingerprint;
use SpeedPuzzling\Web\Value\PuzzleReportStatus;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * What a moderator's answer to a suggested picture does (docs/features/puzzle-pictures.md, "The four answers"), and that
 * "Put both pictures back" undoes it.
 */
final class PictureAnswersTest extends KernelTestCase
{
    private const string PUZZLE = PuzzleFixture::PUZZLE_500_01;

    private const string MAIN = 'main-of-today.jpg';

    private const string PROPOSED = 'proposal-of-a-player.jpg';

    private const string BOX = 'box-of-today.jpg';

    private MessageBusInterface $messageBus;
    private Connection $database;
    private EntityManagerInterface $entityManager;
    private Filesystem $filesystem;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $this->messageBus = $container->get(MessageBusInterface::class);
        $this->database = $container->get(Connection::class);
        $this->entityManager = $container->get(EntityManagerInterface::class);
        $this->filesystem = $container->get(Filesystem::class);

        foreach ([self::MAIN, self::PROPOSED, self::BOX] as $file) {
            $this->filesystem->write($file, $file);
        }

        $this->puzzle(['image' => self::MAIN, 'hide_until' => null, 'hide_image_until' => null]);
    }

    /**
     * @return iterable<string, array{PictureAnswer, bool, string, null|string, string, string}>
     */
    public static function answers(): iterable
    {
        // answer, a box picture before, main picture after, box picture after, the log's word, what the player reads
        yield 'new main picture' => [PictureAnswer::NewMain, true, self::PROPOSED, self::BOX, 'proposed', 'PuzzleChangeRequestApproved'];
        yield 'the old one becomes the box' => [PictureAnswer::NewMainOldIsBox, false, self::PROPOSED, self::MAIN, 'proposed', 'PuzzleChangeRequestApproved'];
        yield 'the old one takes the place of a box picture' => [PictureAnswer::NewMainOldIsBox, true, self::PROPOSED, self::MAIN, 'proposed', 'PuzzleChangeRequestApproved'];
        yield 'box picture' => [PictureAnswer::NewIsBox, false, self::MAIN, self::PROPOSED, 'keep', 'PuzzleChangeRequestPictureIsBox'];
        yield 'another box picture' => [PictureAnswer::NewIsBox, true, self::MAIN, self::PROPOSED, 'keep', 'PuzzleChangeRequestPictureIsBox'];
    }

    #[DataProvider('answers')]
    public function testAnAnswerPutsThePicturesWhereItSays(PictureAnswer $answer, bool $hasBox, string $main, null|string $box, string $logged, string $notification): void
    {
        if ($hasBox) {
            PuzzlePictureSeeding::picture($this->database, self::PUZZLE, self::BOX);
        }

        $id = $this->proposal();
        $this->approve($id, $answer, $hasBox ? self::BOX : '');

        self::assertSame([$main, $box], $this->pictures());
        self::assertSame(PuzzleReportStatus::Approved, self::getContainer()->get(PuzzleChangeRequestRepository::class)->get($id)->status);
        self::assertSame($logged, $this->database->fetchOne("SELECT details->>'image' FROM puzzle_moderation_decision WHERE change_request_id = ?", [$id]));
        self::assertSame($notification, $this->database->fetchOne('SELECT type FROM notification WHERE target_change_request_id = ?', [$id]));

        // Nothing that was replaced is lost
        foreach ([self::MAIN, self::BOX] as $file) {
            self::assertTrue($this->filesystem->fileExists($file), $file);
        }

        if ($answer === PictureAnswer::NewIsBox) {
            self::assertSame(PlayerFixture::PLAYER_REGULAR, $this->database->fetchOne('SELECT added_by_id FROM puzzle_picture WHERE puzzle_id = ?', [self::PUZZLE]), 'the photo of the player');
        }
    }

    public function testAPhotoOfTheBoxGoesWhereItWasSuggestedForAndNeverBecomesTheMainPictureByItself(): void
    {
        // The internal API names a field, no answer: "image" is what a caller from before the box pictures says
        foreach (['image', 'boxImage'] as $field) {
            $this->filesystem->write(self::PROPOSED, self::PROPOSED);
            $id = $this->proposal(place: ProposedPicturePlace::Box);
            $this->approveField($id, $field);

            self::assertSame([self::MAIN, self::PROPOSED], $this->pictures(), $field);
            // Plainly approved: who sent a photo of the box knows where it went
            self::assertSame('PuzzleChangeRequestApproved', $this->database->fetchOne('SELECT type FROM notification WHERE target_change_request_id = ?', [$id]));
        }

        $outcome = self::getContainer()->get(GetPuzzleChangeRequests::class);
        $request = $outcome->byId($id) ?? self::fail('Gone');
        $fields = PuzzleChangeRequestOutcome::of($request, $outcome->approvalDecision($request)['details'] ?? null);
        self::assertSame([['Box picture', ProposedChangeResult::Applied]], array_map(static fn (ProposedChangeOutcome $change): array => [$change->label, $change->result], $fields->fields));
        self::assertSame([], $fields->reviewerChanges);

        // A main picture is not turned into one of the box
        try {
            $this->approveField($this->proposal(), 'boxImage');
            self::fail('Approved as something else than suggested.');
        } catch (InvalidPuzzleValues) {
            self::assertSame([self::MAIN, self::PROPOSED], $this->pictures());
        }
    }

    public function testAPhotoOfTheBoxOfAPuzzleWithoutAPictureIsItsMainOne(): void
    {
        $this->puzzle(['image' => null]);
        $this->approveField($this->proposal(place: ProposedPicturePlace::Box), 'boxImage');

        self::assertSame([self::PROPOSED, null], $this->pictures());
    }

    /**
     * @return iterable<string, array{array<string, null|string>}>
     */
    public static function puzzlesHiddenSince(): iterable
    {
        yield 'its picture is hidden' => [['hide_image_until' => '2099-01-01 00:00:00']];
        yield 'without any picture' => [['hide_image_until' => '2099-01-01 00:00:00', 'image' => null]];
        yield 'kept secret by a competition' => [['hide_until' => '2099-01-01 00:00:00']];
    }

    /**
     * @param array<string, null|string> $columns
     */
    #[DataProvider('puzzlesHiddenSince')]
    public function testAPhotoOfTheBoxOfAPuzzleHiddenSinceWaits(array $columns): void
    {
        $id = $this->proposal(place: ProposedPicturePlace::Box);
        $this->puzzle($columns);
        $before = $this->pictures();

        foreach (['image', 'boxImage'] as $field) {
            try {
                $this->approveField($id, $field);
                self::fail($field . ' was taken.');
            } catch (PuzzleIsStillSecret) {
                $this->entityManager->clear();
                self::assertSame($before, $this->pictures());
                self::assertSame(PuzzleReportStatus::Pending, self::getContainer()->get(PuzzleChangeRequestRepository::class)->get($id)->status);
            }
        }
    }

    public function testBothPicturesComeBackAsTheyWereAndTheUndoCanBeUndone(): void
    {
        foreach ([null, self::BOX] as $boxBefore) {
            if ($boxBefore !== null) {
                PuzzlePictureSeeding::picture($this->database, self::PUZZLE, $boxBefore);
            }

            $this->filesystem->write(self::PROPOSED, self::PROPOSED);
            $this->approve($this->proposal(), PictureAnswer::NewMainOldIsBox, $boxBefore ?? '');
            self::assertSame([self::PROPOSED, self::MAIN], $this->pictures());

            $this->putBack($this->lastLine());
            self::assertSame([self::MAIN, $boxBefore], $this->pictures());

            $this->putBack($this->lastLine());
            self::assertSame([self::PROPOSED, self::MAIN], $this->pictures());

            $this->putBack($this->lastLine());
            self::assertSame([self::MAIN, $boxBefore], $this->pictures());
        }
    }

    public function testABoxPictureThatComesBackIsStillItsUploaders(): void
    {
        PuzzlePictureSeeding::picture($this->database, self::PUZZLE, self::BOX);
        $this->database->executeStatement('UPDATE puzzle_picture SET added_by_id = ? WHERE puzzle_id = ?', [PlayerFixture::PLAYER_WITH_STRIPE, self::PUZZLE]);
        $addedBy = fn (): mixed => $this->database->fetchOne('SELECT added_by_id FROM puzzle_picture WHERE puzzle_id = ?', [self::PUZZLE]);

        $this->approve($this->proposal(), PictureAnswer::NewMainOldIsBox, self::BOX);
        self::assertSame(PlayerFixture::PLAYER_ADMIN, $addedBy(), 'The old main picture is nobody\'s known photo');
        $line = $this->lastLine();

        $this->putBack($line);
        self::assertSame(PlayerFixture::PLAYER_WITH_STRIPE, $addedBy());

        // One by one, by "Use as the box picture", too
        $this->putBack($this->lastLine());
        self::assertSame(PlayerFixture::PLAYER_ADMIN, $addedBy());
        $this->messageBus->dispatch(new UseEarlierPictureAsBoxPicture(self::PUZZLE, $line, PlayerFixture::PLAYER_ADMIN, wasBoxPicture: true));
        self::assertSame(PlayerFixture::PLAYER_WITH_STRIPE, $addedBy());
    }

    public function testNothingIsPutBackOnceSomebodyChangedAPictureSince(): void
    {
        $this->approve($this->proposal(), PictureAnswer::NewMainOldIsBox, '');
        $line = $this->lastLine();
        $this->database->executeStatement("UPDATE puzzle_picture SET path = 'somebody-elses.jpg' WHERE puzzle_id = ?", [self::PUZZLE]);
        $this->filesystem->write('somebody-elses.jpg', 'somebody-elses.jpg');
        $this->entityManager->clear();

        try {
            $this->putBack($line);
            self::fail('It would throw away what somebody did since');
        } catch (PuzzleImageNotRestorable $exception) {
            self::assertSame('restore_changed_since', $exception->reason);
        }

        $this->entityManager->clear();
        self::assertSame([self::PROPOSED, 'somebody-elses.jpg'], $this->pictures());
    }

    public function testAPuzzleWithoutAPictureGetsItAsItsMainOneAndThePlayerReadsTheUsualWords(): void
    {
        foreach ([PictureAnswer::NewMainOldIsBox, PictureAnswer::NewIsBox] as $answer) {
            $this->puzzle(['image' => null]);
            $this->filesystem->write(self::PROPOSED, self::PROPOSED);
            $id = $this->proposal();

            $this->approve($id, $answer, '');

            self::assertSame([self::PROPOSED, null], $this->pictures());
            self::assertSame('proposed', $this->database->fetchOne("SELECT details->>'image' FROM puzzle_moderation_decision WHERE change_request_id = ?", [$id]));
            self::assertSame('PuzzleChangeRequestApproved', $this->database->fetchOne('SELECT type FROM notification WHERE target_change_request_id = ?', [$id]));
        }
    }

    /**
     * @return iterable<string, array{array<string, string>}>
     */
    public static function hiddenPuzzles(): iterable
    {
        yield 'only its picture is hidden' => [['hide_image_until' => '2099-01-01 00:00:00']];
        yield 'the puzzle is hidden' => [['hide_until' => '2099-01-01 00:00:00']];
        yield 'kept secret by a competition' => [['hide_until' => '2099-01-01 00:00:00', 'approved' => 'false']];
    }

    /**
     * @param array<string, string> $hidden
     */
    #[DataProvider('hiddenPuzzles')]
    public function testAHiddenPuzzleGetsNoBoxPictureFromAnAdminEither(array $hidden): void
    {
        $this->puzzle($hidden);
        $id = $this->proposal();

        foreach ([PictureAnswer::NewMainOldIsBox, PictureAnswer::NewIsBox] as $answer) {
            try {
                $this->approve($id, $answer, '');
                self::fail('A box says what the puzzle is');
            } catch (PuzzleIsStillSecret) {
                $this->entityManager->clear();
            }
        }

        self::assertSame([self::MAIN, null], $this->pictures());
        self::assertSame(PuzzleReportStatus::Pending, self::getContainer()->get(PuzzleChangeRequestRepository::class)->get($id)->status);
        self::assertSame(0, $this->database->fetchOne('SELECT count(*) FROM puzzle_moderation_decision WHERE change_request_id = ?', [$id]));
    }

    public function testThePipelinesCropAsTheBoxPictureReplacesNothingToArchive(): void
    {
        $id = $this->proposal(PuzzleImageFingerprint::of(self::MAIN));
        $this->approve($id, PictureAnswer::NewIsBox, '');

        self::assertSame([self::MAIN, self::PROPOSED], $this->pictures());
        self::assertNull(self::getContainer()->get(PuzzleChangeRequestRepository::class)->get($id)->originalArchivePath);

        // A crop of a picture the puzzle no longer has is no picture of its box either
        $this->expectException(PuzzleImageChangedMeanwhile::class);
        $this->approve($this->proposal(PuzzleImageFingerprint::of('an-older-one.jpg')), PictureAnswer::NewIsBox, null);
    }

    /**
     * What the main and the box picture show - each file holds the name it was first stored under.
     *
     * @return array{null|string, null|string}
     */
    private function pictures(): array
    {
        $main = $this->database->fetchOne('SELECT image FROM puzzle WHERE id = ?', [self::PUZZLE]);
        $rows = PuzzlePictureSeeding::rows($this->database, self::PUZZLE);
        self::assertLessThanOrEqual(1, count($rows));

        return [
            is_string($main) ? $this->filesystem->read($main) : null,
            $rows !== [] ? $this->filesystem->read($rows[0]['path']) : null,
        ];
    }

    private function approve(string $id, PictureAnswer $answer, null|string $boxPictureShown): void
    {
        $this->messageBus->dispatch(new ApprovePuzzleChangeRequest(
            changeRequestId: $id,
            puzzleId: self::PUZZLE,
            reviewerId: PlayerFixture::PLAYER_ADMIN,
            selectedFields: ['image'],
            picture: $answer,
            boxPictureShown: $boxPictureShown,
        ));
        $this->entityManager->clear();
    }

    private function approveField(string $id, string $field): void
    {
        $this->messageBus->dispatch(new ApprovePuzzleChangeRequest(
            changeRequestId: $id,
            puzzleId: self::PUZZLE,
            reviewerId: PlayerFixture::PLAYER_ADMIN,
            selectedFields: [$field],
            decisionSource: MergeDecisionSource::InternalApi,
        ));
        $this->entityManager->clear();
    }

    private function putBack(string $decisionId): void
    {
        $this->messageBus->dispatch(new PutBothPicturesBack(self::PUZZLE, $decisionId, PlayerFixture::PLAYER_ADMIN));
        $this->entityManager->clear();
    }

    private function lastLine(): string
    {
        return self::getContainer()->get(GetPuzzleHistory::class)->forPuzzle(self::PUZZLE)[0]->decisionId ?? self::fail('No line');
    }

    /**
     * @param array<string, null|string> $columns
     */
    private function puzzle(array $columns): void
    {
        $this->database->update('puzzle', $columns, ['id' => self::PUZZLE]);
        $this->entityManager->clear();
    }

    private function proposal(null|string $pipelineFingerprint = null, null|ProposedPicturePlace $place = null): string
    {
        $puzzle = self::getContainer()->get(PuzzleRepository::class)->get(self::PUZZLE);
        $id = Uuid::uuid7();
        $this->entityManager->persist(new PuzzleChangeRequest(
            id: $id,
            puzzle: $puzzle,
            reporter: self::getContainer()->get(PlayerRepository::class)->get(PlayerFixture::PLAYER_REGULAR),
            submittedAt: TestClock::now(),
            proposedName: $puzzle->name,
            proposedManufacturer: $puzzle->manufacturer,
            proposedPiecesCount: $puzzle->piecesCount,
            proposedEan: $puzzle->ean,
            proposedIdentificationNumber: $puzzle->identificationNumber,
            proposedImage: self::PROPOSED,
            proposedImageRatio: 1.25,
            originalName: $puzzle->name,
            originalManufacturerId: $puzzle->manufacturer?->id,
            originalPiecesCount: $puzzle->piecesCount,
            originalEan: $puzzle->ean,
            originalIdentificationNumber: $puzzle->identificationNumber,
            originalImage: $puzzle->image,
            source: $pipelineFingerprint !== null ? PuzzleChangeRequestSource::ImagePipeline : PuzzleChangeRequestSource::Player,
            sourceImageFingerprint: $pipelineFingerprint,
            proposedImagePlace: $place,
        ));
        $this->entityManager->flush();
        $this->entityManager->clear();

        return $id->toString();
    }
}
