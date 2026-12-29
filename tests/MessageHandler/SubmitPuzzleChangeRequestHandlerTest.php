<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use League\Flysystem\Filesystem;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\PuzzleChangeRequest;
use SpeedPuzzling\Web\Exceptions\SuggestionWaitsAlready;
use SpeedPuzzling\Web\Exceptions\TooManyWaitingSuggestions;
use SpeedPuzzling\Web\Message\SubmitPuzzleChangeRequest;
use SpeedPuzzling\Web\Repository\PuzzleChangeRequestRepository;
use SpeedPuzzling\Web\Repository\PuzzleRepository;
use SpeedPuzzling\Web\Tests\DataFixtures\ManufacturerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Value\BrandCodeList;
use SpeedPuzzling\Web\Value\EanList;
use SpeedPuzzling\Web\Value\PictureTurn;
use SpeedPuzzling\Web\Value\PuzzleChangeRequestSource;
use SpeedPuzzling\Web\Value\PuzzleName;
use SpeedPuzzling\Web\Value\PuzzleNames;
use SpeedPuzzling\Web\Value\PuzzleProposalField;
use SpeedPuzzling\Web\Value\PuzzleReportStatus;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Messenger\MessageBusInterface;

final class SubmitPuzzleChangeRequestHandlerTest extends KernelTestCase
{
    private MessageBusInterface $messageBus;
    private PuzzleChangeRequestRepository $changeRequestRepository;
    private PuzzleRepository $puzzleRepository;
    private Filesystem $filesystem;
    /** @var list<string> */
    private array $filesToCleanup = [];

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $this->messageBus = $container->get(MessageBusInterface::class);
        $this->changeRequestRepository = $container->get(PuzzleChangeRequestRepository::class);
        $this->puzzleRepository = $container->get(PuzzleRepository::class);
        $this->filesystem = $container->get(Filesystem::class);
    }

    protected function tearDown(): void
    {
        foreach ($this->filesToCleanup as $path) {
            if ($this->filesystem->fileExists($path)) {
                $this->filesystem->delete($path);
            }
        }

        parent::tearDown();
    }

    public function testSubmittingChangeRequestCreatesEntity(): void
    {
        $changeRequestId = Uuid::uuid7()->toString();

        $this->messageBus->dispatch(
            new SubmitPuzzleChangeRequest(
                changeRequestId: $changeRequestId,
                puzzleId: PuzzleFixture::PUZZLE_500_01,
                reporterId: PlayerFixture::PLAYER_REGULAR,
                proposedName: 'New Puzzle Name',
                proposedBrand: ManufacturerFixture::MANUFACTURER_TREFL,
                proposedPiecesCount: 600,
                proposedEans: EanList::fromInputs([' 4005556123452 ']),
                proposedBrandCodes: BrandCodeList::fromInputs(['new-001']),
                proposedPhoto: null,
                originalAlternativeNames: new PuzzleNames(),
                originalNameLanguage: null,
            ),
        );

        $changeRequest = $this->changeRequestRepository->get($changeRequestId);

        // Verify the change request was created with correct values
        self::assertSame(PuzzleReportStatus::Pending, $changeRequest->status);
        self::assertSame('New Puzzle Name', $changeRequest->proposedName);
        self::assertSame(600, $changeRequest->proposedPiecesCount);
        self::assertSame('4005556123452', $changeRequest->proposedEan);
        self::assertSame('NEW-001', $changeRequest->proposedIdentificationNumber);
        self::assertNotNull($changeRequest->proposedManufacturer);
        self::assertSame(ManufacturerFixture::MANUFACTURER_TREFL, $changeRequest->proposedManufacturer->id->toString());

        // Verify original values were captured
        self::assertSame('Puzzle 1', $changeRequest->originalName);
        self::assertSame(500, $changeRequest->originalPiecesCount);
        self::assertNull($changeRequest->reviewedAt);
        self::assertNull($changeRequest->reviewedBy);

        // A player's proposal (the web form, multiscan) - no image pipeline metadata
        self::assertSame(PuzzleChangeRequestSource::Player, $changeRequest->source);
        self::assertNull($changeRequest->tags);
        self::assertNull($changeRequest->confidence);
        self::assertNull($changeRequest->originalArchivePath);
    }

    public function testSubmittingChangeRequestWithImageUsesProposalPrefix(): void
    {
        $changeRequestId = Uuid::uuid7()->toString();

        // Create a valid JPEG image file using GD
        $imagePath = tempnam(sys_get_temp_dir(), 'puzzle_test_') . '.jpg';
        $image = imagecreatetruecolor(10, 10);
        assert($image !== false);
        imagejpeg($image, $imagePath);

        $uploadedFile = new UploadedFile($imagePath, 'my-puzzle-photo.jpg', 'image/jpeg', null, true);

        $this->messageBus->dispatch(
            new SubmitPuzzleChangeRequest(
                changeRequestId: $changeRequestId,
                puzzleId: PuzzleFixture::PUZZLE_500_01,
                reporterId: PlayerFixture::PLAYER_REGULAR,
                proposedName: 'Puzzle With Image',
                proposedBrand: ManufacturerFixture::MANUFACTURER_RAVENSBURGER,
                proposedPiecesCount: 500,
                proposedEans: $this->puzzleRepository->get(PuzzleFixture::PUZZLE_500_01)->eans(),
                proposedBrandCodes: $this->puzzleRepository->get(PuzzleFixture::PUZZLE_500_01)->brandCodes(),
                proposedPhoto: $uploadedFile,
                originalAlternativeNames: new PuzzleNames(),
                originalNameLanguage: null,
            ),
        );

        $changeRequest = $this->changeRequestRepository->get($changeRequestId);

        $expectedPath = "proposal-{$changeRequestId}.jpg";
        $this->filesToCleanup[] = $expectedPath;

        self::assertSame($expectedPath, $changeRequest->proposedImage);
        self::assertTrue($this->filesystem->fileExists($expectedPath));
    }

    /**
     * The red left half of a landscape picture ends up at the top after a turn to the right, at the bottom after one to
     * the left - and the puzzle's own picture stays as it is until the proposal is approved.
     */
    #[DataProvider('provideTurns')]
    public function testTheCurrentPictureTurnedIsTheProposedOne(PictureTurn $turn, bool $landscape, bool $redFirst): void
    {
        $puzzle = $this->puzzleRepository->get(PuzzleFixture::PUZZLE_500_01);
        $picture = 'turn-test-' . Uuid::uuid7()->toString() . '.png';
        $puzzle->image = $picture;
        $this->filesystem->write($picture, $this->redAndBluePicture());
        $changeRequestId = Uuid::uuid7()->toString();
        $this->filesToCleanup = [$picture, "proposal-{$changeRequestId}.png"];

        $this->messageBus->dispatch(new SubmitPuzzleChangeRequest(
            changeRequestId: $changeRequestId,
            puzzleId: PuzzleFixture::PUZZLE_500_01,
            reporterId: PlayerFixture::PLAYER_REGULAR,
            proposedName: $puzzle->name,
            proposedBrand: ManufacturerFixture::MANUFACTURER_RAVENSBURGER,
            proposedPiecesCount: 500,
            proposedEans: $puzzle->eans(),
            proposedBrandCodes: $puzzle->brandCodes(),
            proposedPhoto: null,
            originalAlternativeNames: new PuzzleNames(),
            originalNameLanguage: null,
            turnCurrentPicture: $turn,
        ));

        $changeRequest = $this->changeRequestRepository->get($changeRequestId);
        self::assertSame("proposal-{$changeRequestId}.png", $changeRequest->proposedImage);
        self::assertSame($picture, $changeRequest->originalImage);
        self::assertSame($landscape ? 2.0 : 0.5, $changeRequest->proposedImageRatio);

        $turned = imagecreatefromstring($this->filesystem->read("proposal-{$changeRequestId}.png"));
        self::assertNotFalse($turned);
        $first = imagecolorsforindex($turned, (int) imagecolorat($turned, 2, 2));
        self::assertSame($redFirst, $first['red'] > $first['blue']);

        self::assertSame($this->redAndBluePicture(), $this->filesystem->read($picture));
    }

    /**
     * @return iterable<string, array{PictureTurn, bool, bool}>
     */
    public static function provideTurns(): iterable
    {
        yield 'right' => [PictureTurn::Right, false, true];
        yield 'upside down' => [PictureTurn::UpsideDown, true, false];
        yield 'left' => [PictureTurn::Left, false, false];
    }

    private function redAndBluePicture(): string
    {
        $image = imagecreatetruecolor(40, 20);
        assert($image !== false);
        imagefilledrectangle($image, 0, 0, 19, 19, (int) imagecolorallocate($image, 255, 0, 0));
        imagefilledrectangle($image, 20, 0, 39, 19, (int) imagecolorallocate($image, 0, 0, 255));
        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }

    public function testSubmittingChangeRequestWithoutManufacturerChange(): void
    {
        $changeRequestId = Uuid::uuid7()->toString();

        $this->messageBus->dispatch(
            new SubmitPuzzleChangeRequest(
                changeRequestId: $changeRequestId,
                puzzleId: PuzzleFixture::PUZZLE_500_02,
                reporterId: PlayerFixture::PLAYER_REGULAR,
                proposedName: 'Updated Name Only',
                proposedBrand: null,
                proposedPiecesCount: 500,
                proposedEans: $this->puzzleRepository->get(PuzzleFixture::PUZZLE_500_02)->eans(),
                proposedBrandCodes: $this->puzzleRepository->get(PuzzleFixture::PUZZLE_500_02)->brandCodes(),
                proposedPhoto: null,
                originalAlternativeNames: new PuzzleNames(),
                originalNameLanguage: null,
            ),
        );

        $changeRequest = $this->changeRequestRepository->get($changeRequestId);

        self::assertSame(PuzzleReportStatus::Pending, $changeRequest->status);
        self::assertSame('Updated Name Only', $changeRequest->proposedName);
        self::assertNull($changeRequest->proposedManufacturer);
        self::assertNull($changeRequest->proposedEan);
        self::assertNull($changeRequest->proposedIdentificationNumber);
    }

    public function testProposedNamesAreKeptAsThePuzzleWouldStoreThemWithTheNamesWhenProposed(): void
    {
        $changeRequestId = Uuid::uuid7()->toString();

        $this->messageBus->dispatch(new SubmitPuzzleChangeRequest(
            changeRequestId: $changeRequestId,
            puzzleId: PuzzleFixture::PUZZLE_1000_02,
            reporterId: PlayerFixture::PLAYER_REGULAR,
            proposedName: 'Magic Garden',
            proposedBrand: null,
            proposedPiecesCount: 1000,
            proposedEans: $this->puzzleRepository->get(PuzzleFixture::PUZZLE_1000_02)->eans(),
            proposedBrandCodes: $this->puzzleRepository->get(PuzzleFixture::PUZZLE_1000_02)->brandCodes(),
            proposedPhoto: null,
            originalAlternativeNames: new PuzzleNames([
                new PuzzleName(PuzzleFixture::NAME_CS_MAGIC_GARDEN, 'cs'),
                new PuzzleName(PuzzleFixture::NAME_DE_MAGIC_GARDEN, 'de'),
            ]),
            originalNameLanguage: null,
            proposedAlternativeNames: new PuzzleNames([
                new PuzzleName('  Puzzle   7 ', null),
                new PuzzleName(PuzzleFixture::NAME_CS_MAGIC_GARDEN, 'CS'),
                // The proposed main title again - dropped like the puzzle drops it
                new PuzzleName('magic garden', 'en'),
            ]),
            proposedNameLanguage: null,
        ));

        $changeRequest = $this->changeRequestRepository->get($changeRequestId);

        self::assertSame([
            ['name' => 'Puzzle 7', 'language' => null],
            ['name' => PuzzleFixture::NAME_CS_MAGIC_GARDEN, 'language' => 'cs'],
        ], $changeRequest->proposedAlternativeNames);
        self::assertNull($changeRequest->proposedNameLanguage);
        self::assertSame([
            ['name' => PuzzleFixture::NAME_CS_MAGIC_GARDEN, 'language' => 'cs'],
            ['name' => PuzzleFixture::NAME_DE_MAGIC_GARDEN, 'language' => 'de'],
        ], $changeRequest->originalAlternativeNames);
        self::assertNull($changeRequest->originalNameLanguage);
    }

    public function testWithoutProposedNamesTheNamesAreNoPartOfTheProposal(): void
    {
        $changeRequestId = Uuid::uuid7()->toString();

        $this->messageBus->dispatch(new SubmitPuzzleChangeRequest(
            changeRequestId: $changeRequestId,
            puzzleId: PuzzleFixture::PUZZLE_1000_02,
            reporterId: PlayerFixture::PLAYER_REGULAR,
            proposedName: 'Puzzle 7',
            proposedBrand: null,
            proposedPiecesCount: 1500,
            proposedEans: $this->puzzleRepository->get(PuzzleFixture::PUZZLE_1000_02)->eans(),
            proposedBrandCodes: $this->puzzleRepository->get(PuzzleFixture::PUZZLE_1000_02)->brandCodes(),
            proposedPhoto: null,
            originalAlternativeNames: new PuzzleNames([
                new PuzzleName(PuzzleFixture::NAME_CS_MAGIC_GARDEN, 'cs'),
                new PuzzleName(PuzzleFixture::NAME_DE_MAGIC_GARDEN, 'de'),
            ]),
            originalNameLanguage: null,
            proposedNameLanguage: 'cs',
        ));

        $changeRequest = $this->changeRequestRepository->get($changeRequestId);

        self::assertNull($changeRequest->proposedAlternativeNames);
        self::assertNull($changeRequest->proposedNameLanguage);
        self::assertCount(2, $changeRequest->originalAlternativeNames ?? []);
        self::assertTrue($changeRequest->proposedNamesDiff()->isEmpty());
    }

    public function testTheOriginalNamesAreTheOnesTheProposalWasMadeAgainst(): void
    {
        $changeRequestId = Uuid::uuid7()->toString();

        // The player saw the Czech name only - the German one came later; the proposal adds a Spanish one
        $this->messageBus->dispatch(new SubmitPuzzleChangeRequest(
            changeRequestId: $changeRequestId,
            puzzleId: PuzzleFixture::PUZZLE_1000_02,
            reporterId: PlayerFixture::PLAYER_REGULAR,
            proposedName: 'Puzzle 7',
            proposedBrand: null,
            proposedPiecesCount: 1000,
            proposedEans: $this->puzzleRepository->get(PuzzleFixture::PUZZLE_1000_02)->eans(),
            proposedBrandCodes: $this->puzzleRepository->get(PuzzleFixture::PUZZLE_1000_02)->brandCodes(),
            proposedPhoto: null,
            originalAlternativeNames: new PuzzleNames([new PuzzleName(PuzzleFixture::NAME_CS_MAGIC_GARDEN, 'cs')]),
            originalNameLanguage: 'it',
            proposedAlternativeNames: new PuzzleNames([
                new PuzzleName(PuzzleFixture::NAME_CS_MAGIC_GARDEN, 'cs'),
                new PuzzleName('Jardín mágico', 'es'),
            ]),
            proposedNameLanguage: 'it',
        ));

        $changeRequest = $this->changeRequestRepository->get($changeRequestId);

        self::assertSame([['name' => PuzzleFixture::NAME_CS_MAGIC_GARDEN, 'language' => 'cs']], $changeRequest->originalAlternativeNames);
        self::assertSame('it', $changeRequest->originalNameLanguage);

        // Applied to the puzzle as it is, the German name stays: nothing proposed removing it
        $diff = $changeRequest->proposedNamesDiff();
        self::assertSame([], $diff->removed);
        self::assertSame([], $diff->changed);
        self::assertEquals([new PuzzleName('Jardín mágico', 'es')], $diff->added);
    }

    public function testAPlayersSuggestionThatWaitsAlreadyIsNotFiled(): void
    {
        $this->suggestPieces(PlayerFixture::PLAYER_REGULAR, 1500);

        try {
            $this->suggestPieces(PlayerFixture::PLAYER_WITH_STRIPE, 1500);
            self::fail('Expected SuggestionWaitsAlready');
        } catch (SuggestionWaitsAlready $exception) {
            self::assertCount(1, $exception->values);
            self::assertSame(PuzzleProposalField::PiecesCount, $exception->values[0]->field);
            self::assertSame(['1500'], $exception->values[0]->added);
        }

        // Another value is
        $this->suggestPieces(PlayerFixture::PLAYER_WITH_STRIPE, 2000);
        self::assertCount(2, $this->pending());
    }

    /**
     * @return iterable<string, array{string, PuzzleChangeRequestSource}>
     */
    public static function withoutALimit(): iterable
    {
        yield 'an admin' => [PlayerFixture::PLAYER_ADMIN, PuzzleChangeRequestSource::Player];
        yield 'the internal API' => [PlayerFixture::PLAYER_REGULAR, PuzzleChangeRequestSource::InternalApi];
    }

    #[DataProvider('withoutALimit')]
    public function testWhoDecidesAndTheInternalApiHaveNoLimit(string $playerId, PuzzleChangeRequestSource $source): void
    {
        foreach (range(1, TooManyWaitingSuggestions::MAX + 1) as $number) {
            $this->suggestPieces($playerId, 1500 + $number, $source);
        }

        self::assertCount(TooManyWaitingSuggestions::MAX + 1, $this->pending());
    }

    public function testAPlayerHasFiveWaitingForAPuzzleAnotherPlayerStillSuggests(): void
    {
        foreach (range(1, TooManyWaitingSuggestions::MAX) as $number) {
            $this->suggestPieces(PlayerFixture::PLAYER_REGULAR, 1500 + $number);
        }

        $this->suggestPieces(PlayerFixture::PLAYER_WITH_STRIPE, 2000);

        $this->expectException(TooManyWaitingSuggestions::class);
        $this->suggestPieces(PlayerFixture::PLAYER_REGULAR, 2001);
    }

    private function suggestPieces(string $playerId, int $piecesCount, PuzzleChangeRequestSource $source = PuzzleChangeRequestSource::Player): void
    {
        $puzzle = $this->puzzleRepository->get(PuzzleFixture::PUZZLE_1000_05);

        $this->messageBus->dispatch(new SubmitPuzzleChangeRequest(
            changeRequestId: Uuid::uuid7()->toString(),
            puzzleId: PuzzleFixture::PUZZLE_1000_05,
            reporterId: $playerId,
            proposedName: $puzzle->name,
            proposedBrand: $puzzle->manufacturer?->id->toString(),
            proposedPiecesCount: $piecesCount,
            proposedEans: $puzzle->eans(),
            proposedBrandCodes: $puzzle->brandCodes(),
            proposedPhoto: null,
            originalAlternativeNames: $puzzle->alternativeNames(),
            originalNameLanguage: $puzzle->nameLanguage,
            source: $source,
        ));
    }

    /**
     * @return array<PuzzleChangeRequest>
     */
    private function pending(): array
    {
        return $this->changeRequestRepository->findPendingForPuzzles([$this->puzzleRepository->get(PuzzleFixture::PUZZLE_1000_05)]);
    }
}
