<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Doctrine\ORM\EntityManagerInterface;
use League\Flysystem\Filesystem;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Entity\Puzzle;
use SpeedPuzzling\Web\Entity\PuzzleChangeRequest;
use SpeedPuzzling\Web\Exceptions\InvalidPuzzleValues;
use SpeedPuzzling\Web\Exceptions\PuzzleIsStillSecret;
use SpeedPuzzling\Web\Exceptions\SuggestionWaitsAlready;
use SpeedPuzzling\Web\Exceptions\TooManyWaitingSuggestions;
use SpeedPuzzling\Web\Message\SubmitPuzzleChangeRequest;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\PuzzleChangeRequestRepository;
use SpeedPuzzling\Web\Repository\PuzzleRepository;
use SpeedPuzzling\Web\Results\FiledPuzzleSuggestions;
use SpeedPuzzling\Web\Services\ArtistProposals;
use SpeedPuzzling\Web\Services\ImageOptimizer;
use SpeedPuzzling\Web\Services\ImagePipelineProposalRules;
use SpeedPuzzling\Web\Services\ManufacturerResolver;
use SpeedPuzzling\Web\Services\PuzzlePictures\PuzzleBoxPicture;
use SpeedPuzzling\Web\Value\ChangeRequestArtists;
use SpeedPuzzling\Web\Value\LanguageTag;
use SpeedPuzzling\Web\Value\ProposedFieldValue;
use SpeedPuzzling\Web\Value\ProposedPicturePlace;
use SpeedPuzzling\Web\Value\PuzzleChangeRequestSource;
use SpeedPuzzling\Web\Value\PuzzleProposalChanges;
use SpeedPuzzling\Web\Value\PuzzleProposalField;
use SpeedPuzzling\Web\Value\UploadedImageMetadata;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class SubmitPuzzleChangeRequestHandler
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private PuzzleRepository $puzzleRepository,
        private PlayerRepository $playerRepository,
        private ManufacturerResolver $manufacturerResolver,
        private Filesystem $filesystem,
        private ClockInterface $clock,
        private ImageOptimizer $imageOptimizer,
        private ImagePipelineProposalRules $imagePipelineProposalRules,
        private ArtistProposals $artistProposals,
        private PuzzleChangeRequestRepository $puzzleChangeRequestRepository,
        private PuzzleBoxPicture $puzzleBoxPicture,
    ) {
    }

    /**
     * @return FiledPuzzleSuggestions with what a player suggested that waits for a moderator already, so it was left out -
     *                                the rest is filed
     *
     * @throws SuggestionWaitsAlready nothing but that was suggested
     * @throws TooManyWaitingSuggestions not enough room for all of it - then nothing is filed
     * @throws PuzzleIsStillSecret a picture of the box of a hidden puzzle
     */
    public function __invoke(SubmitPuzzleChangeRequest $message): FiledPuzzleSuggestions
    {
        $puzzle = $this->puzzleRepository->get($message->puzzleId);

        // A box without a barcode has no EAN to propose - the forms refuse both at once already
        if ($message->proposedEanAbsent && $message->proposedEans->isEmpty() === false) {
            throw new InvalidPuzzleValues('An EAN and "the box has no barcode" cannot be proposed together.');
        }

        // The artists as proposed - a typed name an artist has is that artist, a new name stays a name: the approval
        // creates it, so a rejected proposal leaves no artist behind. Refused before anything is stored
        $originalArtists = ChangeRequestArtists::fromArtists($puzzle->artists());
        $proposedArtists = $message->proposedArtists !== null ? $this->artistProposals->normalize($message->proposedArtists) : null;

        if ($proposedArtists?->equals($originalArtists) === true) {
            $proposedArtists = null;
        }

        if ($message->proposedBoxPhoto !== null) {
            $this->puzzleBoxPicture->assertPuzzleShown($puzzle);
        }

        $reporter = $this->playerRepository->get($message->reporterId);
        $now = $this->clock->now();

        // Before anything is created or stored: a hidden picture, another picture now, a picture proposed already
        $this->imagePipelineProposalRules->check(
            $puzzle,
            $message->source,
            $message->sourceImageFingerprint,
            $message->tags,
            proposesImage: $message->proposedPhoto !== null || $message->turnCurrentPicture !== null,
        );

        $proposedBrand = trim($message->proposedBrand ?? '');
        $proposedManufacturer = $proposedBrand !== '' ? $this->manufacturerResolver->findExisting($proposedBrand) : null;
        $createsBrand = $proposedBrand !== '' && $proposedManufacturer === null;
        $proposedName = $message->proposedName;
        $proposedPiecesCount = $message->proposedPiecesCount;
        $proposedEan = self::proposedCodes($message->proposedEans->toStored(), $puzzle->eans()->toStored());
        $proposedBrandCodes = self::proposedCodes($message->proposedBrandCodes->toStored(), $puzzle->brandCodes()->toStored());
        // Stored as the puzzle would keep them next to the proposed main title (PuzzleNames::cleanedFor())
        $proposedAlternativeNames = $message->proposedAlternativeNames?->cleanedFor($message->proposedName);
        $proposedNameLanguage = $message->proposedAlternativeNames !== null ? LanguageTag::ofMainTitle($message->proposedNameLanguage) : null;
        // Stored only when it is news - a puzzle confirmed so already has nothing to approve
        $proposedEanAbsent = $message->proposedEanAbsent && $puzzle->isEanAbsent() === false ? true : null;
        $waitsAlready = [];
        // Everything but the picture of the box, which is a request of its own
        $filesTheRest = true;

        // Under the lock, so two players sending the same at once are told apart. The internal API and the image pipeline
        // have their own rule (PendingProposalLocks::heldForAutomationAmong(), ImagePipelineProposalRules)
        if ($message->source === PuzzleChangeRequestSource::Player) {
            $pending = $this->puzzleChangeRequestRepository->findPendingForPuzzles([$puzzle]);
            $changes = new PuzzleProposalChanges(
                proposedName: $proposedName,
                originalName: $puzzle->name,
                proposedManufacturerId: $proposedManufacturer?->id->toString(),
                originalManufacturerId: $puzzle->manufacturer?->id->toString(),
                proposedPiecesCount: $proposedPiecesCount,
                originalPiecesCount: $puzzle->piecesCount,
                proposedEan: $proposedEan,
                originalEan: $puzzle->ean,
                proposedIdentificationNumber: $proposedBrandCodes,
                originalIdentificationNumber: $puzzle->identificationNumber,
                // The file itself is stored below
                proposedImage: $message->proposedPhoto !== null || $message->turnCurrentPicture !== null ? '' : null,
                proposedImagePlace: ProposedPicturePlace::Main,
                proposedAlternativeNames: $proposedAlternativeNames,
                originalAlternativeNames: $message->originalAlternativeNames,
                proposedNameLanguage: $proposedNameLanguage,
                originalNameLanguage: $message->originalNameLanguage,
                proposedEanAbsent: $proposedEanAbsent,
                originalEanAbsent: $puzzle->isEanAbsent(),
                proposedArtists: $proposedArtists,
                originalArtists: $originalArtists,
            );
            $waitsAlready = $changes->alreadyWaiting(array_map(static fn (PuzzleChangeRequest $request): PuzzleProposalChanges => $request->proposedChanges(), $pending));

            $nothingNew = count($waitsAlready) === count($changes->changedFields()) && $createsBrand === false;
            $filesTheRest = $message->proposedBoxPhoto === null || $nothingNew === false;

            // Before the limit: who sends what waits already has nothing to wait for
            if ($waitsAlready !== [] && $nothingNew && $message->proposedBoxPhoto === null) {
                throw new SuggestionWaitsAlready(array_map(
                    static fn (PuzzleProposalField $field): ProposedFieldValue => ProposedFieldValue::of($field, $changes, $proposedManufacturer?->name),
                    $waitsAlready,
                ));
            }

            // For both at once - one of two sent and the other refused is what nobody would notice
            TooManyWaitingSuggestions::assertRoomFor($reporter, $pending, ($filesTheRest ? 1 : 0) + ($message->proposedBoxPhoto !== null ? 1 : 0));

            // Left out: the puzzle's own value, which a request stores where it changes nothing (PuzzleProposalChanges)
            foreach ($waitsAlready as $field) {
                match ($field) {
                    PuzzleProposalField::Name => $proposedName = $puzzle->name,
                    PuzzleProposalField::NameLanguage, PuzzleProposalField::AlternativeNames => [$proposedAlternativeNames, $proposedNameLanguage] = [null, null],
                    PuzzleProposalField::Manufacturer => $proposedManufacturer = $puzzle->manufacturer,
                    PuzzleProposalField::PiecesCount => $proposedPiecesCount = $puzzle->piecesCount,
                    PuzzleProposalField::Ean => $proposedEan = null,
                    PuzzleProposalField::EanAbsent => $proposedEanAbsent = null,
                    PuzzleProposalField::IdentificationNumber => $proposedBrandCodes = null,
                    PuzzleProposalField::Artists => $proposedArtists = null,
                    // Never the same as another one
                    PuzzleProposalField::Image, PuzzleProposalField::BoxImage => null,
                };
            }
        }

        if ($message->proposedBoxPhoto !== null && $filesTheRest === false) {
            $this->entityManager->persist($this->boxPictureRequest($message->proposedBoxPhoto, $message, $puzzle, $reporter, $originalArtists));

            return new FiledPuzzleSuggestions(1, $waitsAlready);
        }

        // A typed name no brand matches is a new, unapproved brand right away, like on the add form - it is how a
        // misspelled brand gets its right name. The review approves it, or deletes it when it stays unused
        // (ChangeRequestCreatedBrandSettler)
        $createdManufacturerName = null;

        if ($createsBrand) {
            $proposedManufacturer = $this->manufacturerResolver->create($proposedBrand, $reporter, $now);
            $createdManufacturerName = $proposedManufacturer->name;
        }

        // Store proposed image with temporary name - proper SEO name is assigned on approval
        $proposedImagePath = null;
        $proposedImageRatio = null;
        $proposedImageUploadMetadata = null;
        if ($message->proposedPhoto !== null) {
            [$proposedImagePath, $proposedImageRatio, $proposedImageUploadMetadata] = $this->storePhoto($message->proposedPhoto, $message->changeRequestId);
        } elseif ($message->turnCurrentPicture !== null && $puzzle->image !== null) {
            // A sideways picture: the same one, turned - the player has no better photo to send and needs none
            $turned = $this->imageOptimizer->turned($this->filesystem->read($puzzle->image), $message->turnCurrentPicture);
            $extension = pathinfo($puzzle->image, PATHINFO_EXTENSION);
            $proposedImagePath = "proposal-{$message->changeRequestId}." . ($extension !== '' ? $extension : 'jpg');
            $proposedImageRatio = $this->imageOptimizer->getImageRatioFromBlob($turned);
            $this->filesystem->write($proposedImagePath, $turned);
        }

        $changeRequest = new PuzzleChangeRequest(
            id: Uuid::fromString($message->changeRequestId),
            puzzle: $puzzle,
            reporter: $reporter,
            submittedAt: $now,
            proposedName: $proposedName,
            proposedManufacturer: $proposedManufacturer,
            proposedPiecesCount: $proposedPiecesCount,
            proposedEan: $proposedEan,
            proposedIdentificationNumber: $proposedBrandCodes,
            proposedImage: $proposedImagePath,
            proposedImageRatio: $proposedImageRatio,
            proposedAlternativeNames: $proposedAlternativeNames?->toArray(),
            proposedNameLanguage: $proposedNameLanguage,
            originalName: $puzzle->name,
            originalManufacturerId: $puzzle->manufacturer?->id,
            originalPiecesCount: $puzzle->piecesCount,
            originalEan: $puzzle->ean,
            originalIdentificationNumber: $puzzle->identificationNumber,
            originalImage: $puzzle->image,
            originalAlternativeNames: $message->originalAlternativeNames->toArray(),
            originalNameLanguage: $message->originalNameLanguage,
            createdManufacturerName: $createdManufacturerName,
            source: $message->source,
            tags: $message->tags !== [] ? $message->tags : null,
            confidence: $message->confidence,
            modelVersion: $message->modelVersion,
            sourceImageFingerprint: $message->sourceImageFingerprint,
            proposedImageUploadMetadata: $proposedImageUploadMetadata,
            proposedEanAbsent: $proposedEanAbsent,
            originalEanAbsent: $puzzle->isEanAbsent(),
            proposedArtists: $proposedArtists,
            originalArtists: $originalArtists,
        );

        // Its photo is read and stored before anything is persisted - one that cannot be read leaves neither behind
        $boxPictureRequest = $message->proposedBoxPhoto !== null
            ? $this->boxPictureRequest($message->proposedBoxPhoto, $message, $puzzle, $reporter, $originalArtists)
            : null;

        $this->entityManager->persist($changeRequest);

        if ($boxPictureRequest === null) {
            return new FiledPuzzleSuggestions(1, $waitsAlready);
        }

        $this->entityManager->persist($boxPictureRequest);

        return new FiledPuzzleSuggestions(2, $waitsAlready);
    }

    /**
     * The picture of the box as a change request of its own: it proposes nothing else, so the picture review decides it
     * with one tap, and it is taken back alone.
     */
    private function boxPictureRequest(UploadedFile $photo, SubmitPuzzleChangeRequest $message, Puzzle $puzzle, Player $reporter, ChangeRequestArtists $originalArtists): PuzzleChangeRequest
    {
        $id = $message->boxChangeRequestId ?? throw new InvalidPuzzleValues('A picture of the box needs a change request of its own.');
        [$path, $ratio, $uploadMetadata] = $this->storePhoto($photo, $id);

        return new PuzzleChangeRequest(
            id: Uuid::fromString($id),
            puzzle: $puzzle,
            reporter: $reporter,
            submittedAt: $this->clock->now(),
            proposedImage: $path,
            proposedImageRatio: $ratio,
            originalName: $puzzle->name,
            originalManufacturerId: $puzzle->manufacturer?->id,
            originalPiecesCount: $puzzle->piecesCount,
            originalEan: $puzzle->ean,
            originalIdentificationNumber: $puzzle->identificationNumber,
            originalImage: $puzzle->image,
            originalAlternativeNames: $message->originalAlternativeNames->toArray(),
            originalNameLanguage: $message->originalNameLanguage,
            source: $message->source,
            proposedImageUploadMetadata: $uploadMetadata,
            originalEanAbsent: $puzzle->isEanAbsent(),
            originalArtists: $originalArtists,
            proposedImagePlace: ProposedPicturePlace::Box,
        );
    }

    /**
     * @return array{string, float, null|UploadedImageMetadata} the stored path, the ratio, what the file carried
     */
    private function storePhoto(UploadedFile $photo, string $changeRequestId): array
    {
        $extension = $photo->guessExtension() ?? 'jpg';
        $path = "proposal-{$changeRequestId}.{$extension}";
        $uploadMetadata = $this->imageOptimizer->optimize($photo->getPathname());
        $ratio = $this->imageOptimizer->getImageRatio($photo->getPathname());
        $stream = fopen($photo->getPathname(), 'rb');
        $this->filesystem->writeStream($path, $stream);

        if (is_resource($stream)) {
            fclose($stream);
        }

        return [$path, $ratio, $uploadMetadata];
    }

    /**
     * A code list as the change request stores it (PuzzleChangeRequest::$proposedEan): null when the puzzle has these
     * codes already, '' when every code goes, otherwise the canonical list.
     */
    private static function proposedCodes(null|string $proposed, null|string $current): null|string
    {
        return $proposed === $current ? null : ($proposed ?? '');
    }
}
