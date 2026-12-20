<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\Puzzle;
use SpeedPuzzling\Web\Exceptions\InvalidPuzzleValues;
use SpeedPuzzling\Web\Exceptions\ManufacturerNotFound;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Exceptions\PuzzleIdTaken;
use SpeedPuzzling\Web\Message\AddApprovedPuzzle;
use SpeedPuzzling\Web\Message\RecalculateBadgesForPlayer;
use SpeedPuzzling\Web\Message\RecalculateKarma;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\PuzzleRepository;
use SpeedPuzzling\Web\Services\ArtistResolver;
use SpeedPuzzling\Web\Services\Doctrine\IdLock;
use SpeedPuzzling\Web\Services\ManufacturerResolver;
use SpeedPuzzling\Web\Services\PuzzleImageStorage;
use SpeedPuzzling\Web\Services\PuzzleModerationDecisionRecorder;
use SpeedPuzzling\Web\Value\MergeDecisionSource;
use SpeedPuzzling\Web\Value\PuzzleApprovalBrandChoice;
use SpeedPuzzling\Web\Value\PuzzleHideMode;
use SpeedPuzzling\Web\Value\PuzzleModerationAction;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

#[AsMessageHandler]
readonly final class AddApprovedPuzzleHandler
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private PlayerRepository $playerRepository,
        private ManufacturerResolver $manufacturerResolver,
        private PuzzleModerationDecisionRecorder $puzzleModerationDecisionRecorder,
        private ClockInterface $clock,
        private ArtistResolver $artistResolver,
        private PuzzleRepository $puzzleRepository,
        private PuzzleImageStorage $puzzleImageStorage,
        private IdLock $idLock,
        private MessageBusInterface $messageBus,
    ) {
    }

    /**
     * @throws PlayerNotFound
     * @throws ManufacturerNotFound
     * @throws InvalidPuzzleValues
     * @throws PuzzleIdTaken
     */
    public function __invoke(AddApprovedPuzzle $message): void
    {
        // First: the same form sent twice waits here until the first one commits, then finds its puzzle below
        $this->idLock->lockUntilCommit($message->puzzleId);

        $reviewer = $this->playerRepository->get($message->reviewerId);
        $now = $this->clock->now();

        $existingPuzzle = $this->puzzleRepository->findById($message->puzzleId);

        if ($existingPuzzle !== null) {
            if ($existingPuzzle->addedByUser?->id->equals($reviewer->id) !== true) {
                throw new PuzzleIdTaken();
            }

            // The same form again - the puzzle is there, changing it is "Edit puzzle"
            return;
        }

        // Checked before anything is created
        if ($message->puzzlePhoto === null && $message->source === MergeDecisionSource::AdminUi) {
            throw new InvalidPuzzleValues('A new puzzle needs a photo of its box.');
        }

        if ($message->eanAbsent && $message->eans->isEmpty() === false) {
            throw new InvalidPuzzleValues('Leave the EAN empty for a box without a barcode.');
        }

        $message->alternativeNames->assertFormLimits();
        $this->artistResolver->assertResolvable($message->artists);

        // The same brand rule as the add form: an id, or a typed name found among every brand, else a new brand
        $manufacturer = $this->manufacturerResolver->resolve($message->brand, $reviewer, $now);

        $puzzle = new Puzzle(
            $message->puzzleId,
            $message->piecesCount,
            $message->name,
            approved: false,
            manufacturer: $manufacturer,
            alternativeNames: $message->alternativeNames,
            addedByUser: $reviewer,
            addedAt: $now,
            brandCodes: $message->brandCodes,
            eans: $message->eans,
            nameLanguage: $message->nameLanguage,
        );
        $puzzle->approve($reviewer, $now);
        $puzzle->changeArtists($this->artistResolver->resolve($message->artists, $reviewer, $now));

        if ($message->eanAbsent) {
            $puzzle->confirmEanAbsent(true, $now);
        }

        // Before the photo: a hidden puzzle's picture gets a file name that says nothing (PuzzleImageStorage)
        if ($message->hideUntil !== null) {
            $puzzle->keepSecretUntil(
                $message->hideMode === PuzzleHideMode::Entirely ? $message->hideUntil : null,
                $message->hideUntil,
            );
        }

        if ($message->puzzlePhoto !== null) {
            $this->puzzleImageStorage->storeUploaded($message->puzzlePhoto, $puzzle, $message->puzzlePhotoBrowserMetadata);
        }

        $this->entityManager->persist($puzzle);

        $brandApproved = $message->approveBrand && $manufacturer->approved === false;

        if ($brandApproved) {
            $manufacturer->approved = true;

            $this->puzzleModerationDecisionRecorder->record(
                action: PuzzleModerationAction::BrandApproved,
                decidedBy: $reviewer,
                source: $message->source,
                puzzleId: $puzzle->id,
                puzzleName: $puzzle->name,
                manufacturerId: $manufacturer->id,
                details: ['manufacturerName' => $manufacturer->name],
            );
        }

        $note = trim($message->note ?? '');

        if ($note === '' && $message->source === MergeDecisionSource::InternalApi) {
            $note = 'Added approved, without a photo, through the internal API.';
        }

        // A catalogue decision like any approval - it shows in the puzzle's history
        $this->puzzleModerationDecisionRecorder->record(
            action: PuzzleModerationAction::PuzzleApproved,
            decidedBy: $reviewer,
            source: $message->source,
            puzzleId: $puzzle->id,
            puzzleName: $puzzle->name,
            manufacturerId: $manufacturer->id,
            note: $note !== '' ? $note : null,
            details: [
                'brandChoice' => ($brandApproved ? PuzzleApprovalBrandChoice::Approve : PuzzleApprovalBrandChoice::Keep)->value,
                'addedApproved' => true,
            ],
        );

        // A person's work (the internal API's is nobody's) - counted now, not after the nightly run, like an approval
        if ($message->source === MergeDecisionSource::AdminUi) {
            $this->messageBus->dispatch(RecalculateKarma::forPlayers($reviewer));
            $this->messageBus->dispatch(new RecalculateBadgesForPlayer($reviewer->id->toString()));
        }
    }
}
