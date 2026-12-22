<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Doctrine\ORM\EntityManagerInterface;
use League\Flysystem\Filesystem;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\PuzzleChangeRequest;
use SpeedPuzzling\Web\Exceptions\InvalidPuzzleValues;
use SpeedPuzzling\Web\Message\SubmitPuzzleChangeRequest;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\PuzzleRepository;
use SpeedPuzzling\Web\Services\ArtistProposals;
use SpeedPuzzling\Web\Services\ImageOptimizer;
use SpeedPuzzling\Web\Services\ImagePipelineProposalRules;
use SpeedPuzzling\Web\Services\ManufacturerResolver;
use SpeedPuzzling\Web\Value\ChangeRequestArtists;
use SpeedPuzzling\Web\Value\LanguageTag;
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
    ) {
    }

    public function __invoke(SubmitPuzzleChangeRequest $message): void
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

        // A typed name no brand matches is a new, unapproved brand right away, like on the add form - it is how a
        // misspelled brand gets its right name. The review approves it, or deletes it when it stays unused
        // (ChangeRequestCreatedBrandSettler)
        $proposedManufacturer = null;
        $createdManufacturerName = null;
        $proposedBrand = trim($message->proposedBrand ?? '');

        if ($proposedBrand !== '') {
            $proposedManufacturer = $this->manufacturerResolver->findExisting($proposedBrand);

            if ($proposedManufacturer === null) {
                $proposedManufacturer = $this->manufacturerResolver->create($proposedBrand, $reporter, $now);
                $createdManufacturerName = $proposedManufacturer->name;
            }
        }

        // Store proposed image with temporary name - proper SEO name is assigned on approval
        $proposedImagePath = null;
        $proposedImageRatio = null;
        $proposedImageUploadMetadata = null;
        if ($message->proposedPhoto !== null) {
            $extension = $message->proposedPhoto->guessExtension() ?? 'jpg';
            $proposedImagePath = "proposal-{$message->changeRequestId}.{$extension}";

            $proposedImageUploadMetadata = $this->imageOptimizer->optimize($message->proposedPhoto->getPathname());
            $proposedImageRatio = $this->imageOptimizer->getImageRatio($message->proposedPhoto->getPathname());

            $stream = fopen($message->proposedPhoto->getPathname(), 'rb');
            $this->filesystem->writeStream($proposedImagePath, $stream);

            if (is_resource($stream)) {
                fclose($stream);
            }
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
            proposedName: $message->proposedName,
            proposedManufacturer: $proposedManufacturer,
            proposedPiecesCount: $message->proposedPiecesCount,
            proposedEan: self::proposedCodes($message->proposedEans->toStored(), $puzzle->eans()->toStored()),
            proposedIdentificationNumber: self::proposedCodes($message->proposedBrandCodes->toStored(), $puzzle->brandCodes()->toStored()),
            proposedImage: $proposedImagePath,
            proposedImageRatio: $proposedImageRatio,
            // Stored as the puzzle would keep them next to the proposed main title (PuzzleNames::cleanedFor())
            proposedAlternativeNames: $message->proposedAlternativeNames?->cleanedFor($message->proposedName)->toArray(),
            proposedNameLanguage: $message->proposedAlternativeNames !== null
                ? LanguageTag::ofMainTitle($message->proposedNameLanguage)
                : null,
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
            // Stored only when it is news - a puzzle confirmed so already has nothing to approve
            proposedEanAbsent: $message->proposedEanAbsent && $puzzle->isEanAbsent() === false ? true : null,
            originalEanAbsent: $puzzle->isEanAbsent(),
            proposedArtists: $proposedArtists,
            originalArtists: $originalArtists,
        );

        $this->entityManager->persist($changeRequest);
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
