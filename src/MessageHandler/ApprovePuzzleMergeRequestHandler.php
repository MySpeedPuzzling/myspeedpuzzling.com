<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Value\EanList;
use SpeedPuzzling\Web\Value\PuzzleBoxPlace;
use SpeedPuzzling\Web\Entity\PuzzleBoxItem;
use SpeedPuzzling\Web\Value\EscalationSubject;
use SpeedPuzzling\Web\Entity\PuzzleQaEntry;
use SpeedPuzzling\Web\Services\ModerationEscalationGuard;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Query\GetCurrentPuzzleIds;
use SpeedPuzzling\Web\Query\IsPuzzleKeptSecret;
use SpeedPuzzling\Web\Query\JustAddedPuzzle;
use SpeedPuzzling\Web\Services\OutdatedPuzzleRequests;
use SpeedPuzzling\Web\Services\PuzzleBoxes\MergedPuzzlesInOffers;
use SpeedPuzzling\Web\Services\PuzzleBoxes\PuzzleBoxChangeRequests;
use SpeedPuzzling\Web\Services\SecretPuzzleHides;
use SpeedPuzzling\Web\Services\ArtistResolver;
use Ramsey\Uuid\Uuid;
use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Entity\BorrowRequestItem;
use SpeedPuzzling\Web\Entity\CollectionItem;
use SpeedPuzzling\Web\Entity\CompetitionRoundPuzzle;
use SpeedPuzzling\Web\Entity\Conversation;
use SpeedPuzzling\Web\Entity\EventCollectionEntry;
use SpeedPuzzling\Web\Entity\LeaguePlannedPuzzle;
use SpeedPuzzling\Web\Entity\LeaguePuzzleSetItem;
use SpeedPuzzling\Web\Entity\LentPuzzle;
use SpeedPuzzling\Web\Entity\Notification;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Entity\HiddenResult;
use SpeedPuzzling\Web\Entity\PreviouslyOwnedPuzzle;
use SpeedPuzzling\Web\Entity\Puzzle;
use SpeedPuzzling\Web\Entity\PuzzleMergeAudit;
use SpeedPuzzling\Web\Entity\PuzzleMergeRequest;
use SpeedPuzzling\Web\Entity\PuzzleSolvingTime;
use SpeedPuzzling\Web\Entity\ListingRequestItem;
use SpeedPuzzling\Web\Entity\ListingRequestOffer;
use SpeedPuzzling\Web\Entity\Stopwatch;
use SpeedPuzzling\Web\Entity\Tag;
use SpeedPuzzling\Web\Entity\WishListItem;
use SpeedPuzzling\Web\Exceptions\BoxPictureChangedMeanwhile;
use SpeedPuzzling\Web\Exceptions\InvalidPuzzleValues;
use SpeedPuzzling\Web\Exceptions\ManufacturerNotFound;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Exceptions\PuzzleChangedMeanwhile;
use SpeedPuzzling\Web\Exceptions\PuzzleIsStillSecret;
use SpeedPuzzling\Web\Exceptions\PuzzleNeedsModerator;
use SpeedPuzzling\Web\Exceptions\PuzzleMergeRequestAlreadyReviewed;
use SpeedPuzzling\Web\Exceptions\PuzzleMergeRequestNotFound;
use SpeedPuzzling\Web\Exceptions\PuzzleNotFound;
use SpeedPuzzling\Web\Message\ApprovePuzzleMergeRequest;
use SpeedPuzzling\Web\Message\RecalculateBadgesForPlayer;
use SpeedPuzzling\Web\Message\RecalculateKarma;
use SpeedPuzzling\Web\Message\RecalculateXpChainForSolve;
use SpeedPuzzling\Web\Repository\DataImportPuzzleRepository;
use SpeedPuzzling\Web\Repository\ImportPuzzleDecisionRepository;
use SpeedPuzzling\Web\Repository\ManufacturerRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\PuzzleBoxRepository;
use SpeedPuzzling\Web\Repository\PuzzleBoxSeparationRepository;
use SpeedPuzzling\Web\Repository\PuzzleChangeRequestRepository;
use SpeedPuzzling\Web\Repository\PuzzleChessGameRepository;
use SpeedPuzzling\Web\Value\BorrowRequestItemStatus;
use SpeedPuzzling\Web\Repository\PuzzleMergeRequestRepository;
use SpeedPuzzling\Web\Repository\PuzzleRepository;
use SpeedPuzzling\Web\Services\PuzzleImageStorage;
use SpeedPuzzling\Web\Services\PuzzleModerationDecisionRecorder;
use SpeedPuzzling\Web\Services\PuzzlePictures\MergedPuzzlePictures;
use SpeedPuzzling\Web\Services\PuzzlePictures\PuzzlePictureStorage;
use SpeedPuzzling\Web\Services\PuzzleMergeSnapshotBuilder;
use SpeedPuzzling\Web\Value\PuzzleModerationAction;
use SpeedPuzzling\Web\Value\PuzzleQaKind;
use SpeedPuzzling\Web\Value\NotificationType;
use SpeedPuzzling\Web\Value\MergeDecisionSource;
use SpeedPuzzling\Web\Value\MergeRequestPuzzles;
use SpeedPuzzling\Web\Value\NamedPuzzle;
use SpeedPuzzling\Web\Value\PuzzleMergeNames;
use SpeedPuzzling\Web\Value\PuzzleRecordVersion;
use SpeedPuzzling\Web\Value\PuzzleReportStatus;
use SpeedPuzzling\Web\Value\StoredPicture;
use SpeedPuzzling\Web\Services\CollectionItemRows;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

#[AsMessageHandler]
readonly final class ApprovePuzzleMergeRequestHandler
{
    public function __construct(
        private ModerationEscalationGuard $moderationEscalationGuard,
        private PuzzleMergeRequestRepository $puzzleMergeRequestRepository,
        private PuzzleRepository $puzzleRepository,
        private PlayerRepository $playerRepository,
        private ManufacturerRepository $manufacturerRepository,
        private EntityManagerInterface $entityManager,
        private ClockInterface $clock,
        private LoggerInterface $logger,
        private PuzzleMergeSnapshotBuilder $snapshotBuilder,
        private PuzzleModerationDecisionRecorder $puzzleModerationDecisionRecorder,
        private SecretPuzzleHides $secretPuzzleHides,
        private IsPuzzleKeptSecret $isPuzzleKeptSecret,
        private PuzzleImageStorage $puzzleImageStorage,
        private GetCurrentPuzzleIds $getCurrentPuzzleIds,
        private PuzzleChangeRequestRepository $puzzleChangeRequestRepository,
        private OutdatedPuzzleRequests $outdatedPuzzleRequests,
        private PuzzleBoxChangeRequests $puzzleBoxChangeRequests,
        private MessageBusInterface $messageBus,
        private DataImportPuzzleRepository $dataImportPuzzleRepository,
        private ImportPuzzleDecisionRepository $importPuzzleDecisionRepository,
        private CollectionItemRows $collectionItemRows,
        private ArtistResolver $artistResolver,
        private PuzzleBoxRepository $puzzleBoxRepository,
        private PuzzleBoxSeparationRepository $puzzleBoxSeparationRepository,
        private PuzzleChessGameRepository $puzzleChessGameRepository,
        private MergedPuzzlesInOffers $mergedPuzzlesInOffers,
        private MergedPuzzlePictures $mergedPuzzlePictures,
        private PuzzlePictureStorage $puzzlePictureStorage,
        private JustAddedPuzzle $justAddedPuzzle,
    ) {
    }

    /**
     * @throws PuzzleMergeRequestNotFound
     * @throws PuzzleMergeRequestAlreadyReviewed
     * @throws PuzzleNotFound
     * @throws PlayerNotFound
     * @throws ManufacturerNotFound
     * @throws PuzzleChangedMeanwhile
     * @throws InvalidPuzzleValues
     * @throws PuzzleIsStillSecret
     * @throws BoxPictureChangedMeanwhile
     * @throws PuzzleNeedsModerator
     */
    public function __invoke(ApprovePuzzleMergeRequest $message): void
    {
        $mergeRequest = $this->puzzleMergeRequestRepository->get($message->mergeRequestId);
        $reviewer = $this->playerRepository->get($message->reviewerId);
        $survivorPuzzleId = strtolower($message->survivorPuzzleId);

        if ($mergeRequest->status !== PuzzleReportStatus::Pending) {
            throw new PuzzleMergeRequestAlreadyReviewed();
        }

        // Passed to the team by a moderator ("Not sure") - only an admin decides it now
        $this->moderationEscalationGuard->assertDecidable(EscalationSubject::MergeRequest, $message->mergeRequestId, $reviewer, $message->decisionSource);

        // The reported puzzles as they are now - one merged into another puzzle meanwhile is that puzzle
        // (MergeRequestPuzzles), one deleted without a merge is left out
        $currentPuzzleIds = MergeRequestPuzzles::resolve(
            $mergeRequest->reportedDuplicatePuzzleIds,
            $this->getCurrentPuzzleIds->of($mergeRequest->reportedDuplicatePuzzleIds),
        )->currentIds();

        if (count($currentPuzzleIds) < 2) {
            throw new InvalidPuzzleValues('Nothing left to merge - other merges already joined these puzzles, or they no longer exist.');
        }

        // Every puzzle of the request but the survivor is deleted - a survivor outside the request would be deleted itself
        if (in_array($survivorPuzzleId, $currentPuzzleIds, true) === false) {
            throw new InvalidPuzzleValues('The puzzle that stays must be one of the reported puzzles.');
        }

        // Sellers first, then puzzles: the order everybody who writes offers keeps (SellerOffersLock)
        $lockedSellerIds = $this->mergedPuzzlesInOffers->lockSellers($currentPuzzleIds);

        // Every puzzle of the merge is locked (SELECT … FOR UPDATE) before the record versions are compared - the
        // message's lock covers the survivor only: an edit or an EAN link of a merged puzzle either committed before
        // (the check below refuses the merge) or waits until the merge commits
        $lockedPuzzles = [];

        foreach ($this->puzzleRepository->findByIdsForUpdate($currentPuzzleIds) as $puzzle) {
            $lockedPuzzles[$puzzle->id->toString()] = $puzzle;
        }

        $this->mergedPuzzlesInOffers->assertNoOtherSeller($currentPuzzleIds, $lockedSellerIds);

        $survivorPuzzle = $lockedPuzzles[$survivorPuzzleId] ?? throw new PuzzleNotFound();

        // A new puzzle of the merge a moderator passed to the team in the approval queue is the team's to decide -
        // merging it would approve or delete it
        foreach ($lockedPuzzles as $lockedPuzzleId => $lockedPuzzle) {
            if ($lockedPuzzle->approved === false) {
                $this->moderationEscalationGuard->assertDecidable(EscalationSubject::PuzzleApproval, (string) $lockedPuzzleId, $reviewer, $message->decisionSource);
            }
        }

        // Every puzzle of the request but the survivor
        $puzzlesToMerge = [];

        foreach ($currentPuzzleIds as $puzzleId) {
            $puzzle = $lockedPuzzles[$puzzleId] ?? null;

            if ($puzzle === $survivorPuzzle) {
                continue;
            }

            if ($puzzle === null) {
                $this->logger->debug('Puzzle {puzzleId} not found during merge, already deleted', [
                    'puzzleId' => $puzzleId,
                    'mergeRequestId' => $message->mergeRequestId,
                ]);

                continue;
            }

            $puzzlesToMerge[] = $puzzle;
        }

        // The review shows every puzzle as it was loaded - a save in between refuses the merge before anything changes
        $recordVersions = array_change_key_case($message->recordVersions, CASE_LOWER);

        foreach ([$survivorPuzzle, ...$puzzlesToMerge] as $puzzle) {
            PuzzleRecordVersion::assertUnchanged($puzzle, $recordVersions[$puzzle->id->toString()] ?? null);

            // A secret competition puzzle is merged neither way until it is revealed: its names, codes and picture
            // would land on a public puzzle, and its page would redirect to it
            if ($this->isPuzzleKeptSecret->byId($puzzle->id->toString())) {
                throw new PuzzleIsStillSecret($puzzle->id->toString());
            }
        }

        // The player's own "Yes, the same": everything is locked, so what is read now stays true until the commit
        if ($message->decisionSource === MergeDecisionSource::JustAdded) {
            $this->assertPlayerMayJoin($mergeRequest, $survivorPuzzle, $puzzlesToMerge, $reviewer);
        }

        // Refused before anything changes; its file is copied below, beside the main picture
        $keptAsBox = $this->pictureKeptAsBox($message, $lockedPuzzles, $survivorPuzzle);

        if ($keptAsBox !== null) {
            $this->mergedPuzzlePictures->assertBoxesAsShown([$survivorPuzzle, ...$puzzlesToMerge], array_change_key_case($message->boxPicturesShown, CASE_LOWER));
        }

        // Snapshot everything the merge is about to rewrite or destroy, before it happens
        $snapshotBefore = [
            'survivorPuzzle' => $this->snapshotBuilder->puzzleToArray($survivorPuzzle),
            'mergedPuzzles' => array_map(
                fn(Puzzle $puzzle): array => $this->snapshotBuilder->puzzleToArray($puzzle),
                $puzzlesToMerge,
            ),
            'reportedNameLanguages' => $mergeRequest->reportedNameLanguages,
        ];

        // The older puzzle of a player's own "Yes, the same" stays exactly as it is
        if ($message->decisionSource !== MergeDecisionSource::JustAdded) {
            $keptAsBox = $this->mergeRecords($message, $mergeRequest, $survivorPuzzle, $puzzlesToMerge, $keptAsBox, $reviewer);
        }

        // The survivor stands for every merged record now. If any of them was already
        // approved, the merged puzzle is too - otherwise merging an approved puzzle into
        // a newer unapproved duplicate (it survives when it has more times) would pull
        // an approved puzzle back out of the catalogue.
        if ($survivorPuzzle->approved === false) {
            foreach ($puzzlesToMerge as $puzzleToMerge) {
                if ($puzzleToMerge->approved) {
                    $survivorPuzzle->approve($reviewer, $this->clock->now());
                    break;
                }
            }
        }

        // Migrate all puzzle-related records from merged puzzles to survivor
        $migrationInventory = $this->migrateRecordsToSurvivor($puzzlesToMerge, $survivorPuzzle, $keptAsBox, $reviewer);
        /** @var array{keptAsBox: null|array{path: string, replaced: null|array<string, mixed>}} $movedPictures */
        $movedPictures = $migrationInventory['puzzlePictures'];
        $boxPicture = $movedPictures['keptAsBox'];
        // Round puzzles moved onto the survivor keep what they promised - the survivor's hide follows them
        $this->secretPuzzleHides->resync($survivorPuzzle);

        // Two puzzles became one, so a player who solved both now has one occurrence chain instead of two (the
        // second "first solve" is a repeat now) - XP rebuilds the survivor's chain of everybody in a moved result
        // (docs/features/xp-levels/README.md)
        /** @var list<string> $migratedSolvingTimeIds */
        $migratedSolvingTimeIds = $migrationInventory['solvingTimes'];
        foreach ($migratedSolvingTimeIds as $migratedSolvingTimeId) {
            $this->messageBus->dispatch(new RecalculateXpChainForSolve($migratedSolvingTimeId));
        }

        // Mark merge request as approved (this records PuzzleMergeApproved event for puzzle deletion)
        $mergeRequest->approve(
            reviewedBy: $reviewer,
            reviewedAt: $this->clock->now(),
            survivorPuzzleId: $survivorPuzzle->id,
            mergedPuzzleIds: array_map(
                static fn($puzzle) => $puzzle->id->toString(),
                $puzzlesToMerge,
            ),
        );

        // Other requests this merge leaves nothing to do for - before the merged puzzles are deleted
        $this->outdatedPuzzleRequests->afterMerge($mergeRequest, $survivorPuzzle, $puzzlesToMerge);
        $this->puzzleBoxChangeRequests->afterMerge($survivorPuzzle, $puzzlesToMerge);

        // Clear source puzzle reference if it will be deleted
        // This prevents stale entity references during event processing
        if ($mergeRequest->sourcePuzzle !== null) {
            foreach ($puzzlesToMerge as $puzzleToMerge) {
                if ($puzzleToMerge->id->equals($mergeRequest->sourcePuzzle->id)) {
                    $mergeRequest->clearSourcePuzzleReference();
                    break;
                }
            }
        }

        // Create notification for reporter (if reporter still exists) - not when the
        // reviewer merged their own request, e.g. straight from the approval queue
        if ($mergeRequest->reporter !== null && $mergeRequest->reporter->id->equals($reviewer->id) === false) {
            $notification = new Notification(
                id: Uuid::uuid7(),
                player: $mergeRequest->reporter,
                type: NotificationType::PuzzleMergeRequestApproved,
                notifiedAt: $this->clock->now(),
                targetMergeRequest: $mergeRequest,
            );
            $this->entityManager->persist($notification);
        }

        // Forensic record: what the puzzles looked like before, what moved where, and
        // what the survivor became. The merged puzzle rows are deleted right after this,
        // so this snapshot is the only remaining trace of them.
        $this->entityManager->persist(new PuzzleMergeAudit(
            id: Uuid::uuid7(),
            mergeRequestId: $mergeRequest->id,
            survivorPuzzleId: $survivorPuzzle->id,
            performedAt: $this->clock->now(),
            performedBy: $reviewer,
            decisionSource: $message->decisionSource,
            snapshotBefore: $snapshotBefore + ['migrated' => $migrationInventory],
            snapshotAfter: ['survivorPuzzle' => $this->snapshotBuilder->puzzleToArray($survivorPuzzle)],
            decisionNote: $message->decisionNote,
            decisionConfidence: $message->decisionConfidence,
        ));

        $this->puzzleModerationDecisionRecorder->record(
            action: PuzzleModerationAction::MergeRequestApproved,
            decidedBy: $reviewer,
            source: $message->decisionSource,
            puzzleId: $survivorPuzzle->id,
            puzzleName: $survivorPuzzle->name,
            mergeRequestId: $mergeRequest->id,
            note: $message->decisionNote,
            details: [
                'survivorPuzzleId' => $survivorPuzzle->id->toString(),
                'mergedPuzzleIds' => array_map(
                    static fn(Puzzle $puzzle): string => $puzzle->id->toString(),
                    $puzzlesToMerge,
                ),
                'mergedPuzzleNames' => array_map(
                    static fn(Puzzle $puzzle): string => $puzzle->name,
                    $puzzlesToMerge,
                ),
                // Only when the reviewer kept another main picture as the box picture - the history shows both
                ...($boxPicture !== null ? [
                    'before' => [
                        'boxImage' => $boxPicture['replaced']['path'] ?? null,
                        'boxImageAddedById' => $boxPicture['replaced']['addedById'] ?? null,
                    ],
                    'after' => ['boxImage' => $boxPicture['path']],
                ] : []),
            ],
        );

        // Karma (docs/features/karma.md): the reporter, the moderator, and every adder of the merged puzzles - of the
        // copies only the earliest added one keeps its credit
        $this->messageBus->dispatch(RecalculateKarma::forPlayers(
            $mergeRequest->reporter,
            $reviewer,
            $survivorPuzzle->addedByUser,
            ...array_map(static fn (Puzzle $puzzle): null|Player => $puzzle->addedByUser, $puzzlesToMerge),
        ));

        // Librarian counts accepted reports - the reporter sees the tier now, not after the nightly evaluation
        if ($mergeRequest->reporter !== null) {
            $this->messageBus->dispatch(new RecalculateBadgesForPlayer($mergeRequest->reporter->id->toString()));
        }

        // Puzzle deletions are handled by PuzzleMergeApproved event (recorded in approve() method)
        // This ensures migrations are flushed first, then deletions happen in a separate transaction

        $this->logger->info('Puzzle merge approved: {mergedCount} puzzles will be merged into survivor', [
            'mergeRequestId' => $message->mergeRequestId,
            'survivorPuzzleId' => $message->survivorPuzzleId,
            'mergedCount' => count($puzzlesToMerge),
            'mergedPuzzleIds' => array_map(
                static fn($puzzle) => $puzzle->id->toString(),
                $puzzlesToMerge,
            ),
        ]);
    }

    /**
     * The kept puzzle's record as the reviewer decided it: names, codes, brand, pieces, picture and artists.
     *
     * @param list<Puzzle> $puzzlesToMerge
     *
     * @return null|StoredPicture The picture kept as the box picture, in a file of its own
     *
     * @throws InvalidPuzzleValues
     * @throws ManufacturerNotFound
     */
    private function mergeRecords(
        ApprovePuzzleMergeRequest $message,
        PuzzleMergeRequest $mergeRequest,
        Puzzle $survivorPuzzle,
        array $puzzlesToMerge,
        null|StoredPicture $keptAsBox,
        Player $reviewer,
    ): null|StoredPicture {
        $mergeNames = new PuzzleMergeNames(
            NamedPuzzle::ofPuzzle($survivorPuzzle),
            array_map(NamedPuzzle::ofPuzzle(...), $puzzlesToMerge),
            $mergeRequest->reportedNameLanguages,
        );

        // The reviewer's artists: ids that exist, names not too long, at most Puzzle::MAX_ARTISTS - refused before
        // anything changes, nothing is created yet
        if ($message->mergedArtists !== null) {
            $this->artistResolver->assertResolvable($message->mergedArtists);
        }

        // Update survivor puzzle with merged data - first: an invalid name is refused before anything changes
        $nameLanguage = $message->mergedNameLanguage === false
            ? $mergeNames->nameLanguageOf($message->mergedName)
            : $message->mergedNameLanguage;

        if ($message->mergedAlternativeNames !== null) {
            // The reviewer's list - a merge may hold more names than a form may add, only a longer list is capped
            if ($message->mergedAlternativeNames->count() > $mergeNames->alternativeNames()->count()) {
                $message->mergedAlternativeNames->assertFormLimits();
            }

            $survivorPuzzle->changeNames($message->mergedName, $nameLanguage, $message->mergedAlternativeNames, $this->clock->now());
        } else {
            $survivorPuzzle->changeNames($message->mergedName, $nameLanguage, $mergeNames->alternativeNames(), $this->clock->now());
        }

        $survivorPuzzle->piecesCount = $message->mergedPiecesCount;

        $survivorPuzzle->updateProductIdentifiers(
            ($message->mergedEans !== null && $message->mergedEans->isEmpty() === false) ? $message->mergedEans : $survivorPuzzle->eans(),
            ($message->mergedBrandCodes !== null && $message->mergedBrandCodes->isEmpty() === false) ? $message->mergedBrandCodes : $survivorPuzzle->brandCodes(),
        );

        if ($message->mergedManufacturerId !== null) {
            $manufacturer = $this->manufacturerRepository->get($message->mergedManufacturerId);
            $survivorPuzzle->manufacturer = $manufacturer;
        }

        // The main picture the reviewer keeps as the box picture gets a file of its own, like every box picture
        $keptAsBox = $keptAsBox !== null ? $this->puzzlePictureStorage->copyOf($keptAsBox) : null;

        // The reviewer's photo wins over every reported image - stored after the fields above, its file name is built
        // from the final brand, name and pieces. Otherwise copy the image of the selected puzzle if not the survivor's
        if ($message->uploadedImage !== null) {
            $this->puzzleImageStorage->storeUploaded($message->uploadedImage, $survivorPuzzle);
        } elseif ($message->selectedImagePuzzleId !== null && strtolower($message->selectedImagePuzzleId) !== strtolower($survivorPuzzle->id->toString())) {
            try {
                $imagePuzzle = $this->puzzleRepository->get($message->selectedImagePuzzleId);
                if ($imagePuzzle->image !== null) {
                    $survivorPuzzle->takeImageOf($imagePuzzle);
                }
            } catch (PuzzleNotFound) {
                $this->logger->debug('Image puzzle {puzzleId} not found, keeping survivor image', [
                    'puzzleId' => $message->selectedImagePuzzleId,
                    'survivorPuzzleId' => $message->survivorPuzzleId,
                ]);
            }
        }

        // A merged puzzle is deleted moments from now, so any product detail only it
        // carried would be gone for good. Carry those over wherever the survivor has
        // nothing of its own - this never overwrites a value the reviewer chose.
        $this->preserveDetailsFromMergedPuzzles($puzzlesToMerge, $survivorPuzzle);

        // The reviewer's artists replace the union of them all - a typed new name becomes an artist here, credited to
        // the reviewer (the merged puzzles' rows go with them when they are deleted)
        if ($message->mergedArtists !== null) {
            $survivorPuzzle->changeArtists($this->artistResolver->resolve($message->mergedArtists, $reviewer, $this->clock->now()));
        }

        return $keptAsBox;
    }

    /**
     * @param list<Puzzle> $puzzlesToMerge
     *
     * @throws PuzzleNeedsModerator
     */
    private function assertPlayerMayJoin(PuzzleMergeRequest $mergeRequest, Puzzle $olderPuzzle, array $puzzlesToMerge, Player $player): void
    {
        if ($mergeRequest->scannedEan === null || $mergeRequest->reporter?->id->equals($player->id) !== true || count($puzzlesToMerge) !== 1) {
            throw new PuzzleNeedsModerator(['not the player\'s own answer after a scanned barcode']);
        }

        $reasons = $this->justAddedPuzzle->needsModeratorBecause(
            newPuzzleId: $puzzlesToMerge[0]->id->toString(),
            olderPuzzleId: $olderPuzzle->id->toString(),
            playerId: $player->id->toString(),
            scannedEan: $mergeRequest->scannedEan,
            mergeRequestId: $mergeRequest->id->toString(),
        );

        if ($reasons !== []) {
            throw new PuzzleNeedsModerator($reasons);
        }
    }

    /**
     * The main picture the reviewer keeps as the box picture: of one of the puzzles, and another one than the main picture
     * of the merged puzzle.
     *
     * @param array<Puzzle> $puzzles Every puzzle of the merge by its id
     *
     * @throws InvalidPuzzleValues
     * @throws PuzzleIsStillSecret
     */
    private function pictureKeptAsBox(ApprovePuzzleMergeRequest $message, array $puzzles, Puzzle $survivorPuzzle): null|StoredPicture
    {
        if ($message->keptAsBoxPuzzleId === null) {
            return null;
        }

        $picture = ($puzzles[strtolower($message->keptAsBoxPuzzleId)] ?? null)?->image;

        if ($picture === null) {
            throw new InvalidPuzzleValues('Only a picture of one of these puzzles can stay as the box picture.');
        }

        // While a picture is hidden, a box picture would show what it is
        foreach ($puzzles as $puzzle) {
            if ($puzzle->isImageHiddenAt($this->clock->now())) {
                throw new PuzzleIsStillSecret($puzzle->id->toString());
            }
        }

        if ($message->uploadedImage === null) {
            $selected = $message->selectedImagePuzzleId !== null ? $puzzles[strtolower($message->selectedImagePuzzleId)] ?? null : null;
            $mainPicture = $selected->image ?? $survivorPuzzle->image;

            // Without one, the merged puzzle takes the first picture there is - maybe this one
            if ($mainPicture === null || $mainPicture === $picture) {
                throw new InvalidPuzzleValues('The main picture cannot stay as the box picture as well - pick another one.');
            }
        }

        return new StoredPicture($picture, $puzzles[strtolower($message->keptAsBoxPuzzleId)]->imageRatio);
    }

    /**
     * Fills gaps on the survivor from the puzzles about to be deleted.
     *
     * Only ever writes where the survivor holds nothing, so an explicit choice made
     * by the reviewer always wins. Without this, merging a bare duplicate into a
     * richer record silently discards whichever EAN, catalogue number or cover image
     * only the duplicate happened to have (names: PuzzleMergeNames).
     *
     * @param array<Puzzle> $puzzlesToMerge
     */
    private function preserveDetailsFromMergedPuzzles(array $puzzlesToMerge, Puzzle $survivorPuzzle): void
    {
        foreach ($puzzlesToMerge as $puzzleToMerge) {
            // A puzzle legitimately carries several codes - one per edition or region. Merging two records takes the
            // union: the merged puzzle is about to be deleted, and a code dropped here identified a real product.
            // The survivor's codes stay first
            $survivorPuzzle->updateProductIdentifiers(
                $survivorPuzzle->eans()->union($puzzleToMerge->eans()),
                $survivorPuzzle->brandCodes()->union($puzzleToMerge->brandCodes()),
            );

            if ($survivorPuzzle->image === null && $puzzleToMerge->image !== null) {
                $survivorPuzzle->takeImageOf($puzzleToMerge);
            }

            if ($survivorPuzzle->manufacturer === null && $puzzleToMerge->manufacturer !== null) {
                $survivorPuzzle->manufacturer = $puzzleToMerge->manufacturer;
            }

            // Every artist of both, the survivor's first, each once - up to Puzzle::MAX_ARTISTS; the merged puzzle's
            // rows go with it (docs/features/artists/README.md)
            $artists = [];

            foreach ([...$survivorPuzzle->artists(), ...$puzzleToMerge->artists()] as $artist) {
                $artists[strtolower($artist->id->toString())] ??= $artist;
            }

            $survivorPuzzle->changeArtists(array_slice(array_values($artists), 0, Puzzle::MAX_ARTISTS));
        }
    }

    /**
     * @param array<Puzzle> $puzzlesToMerge
     * @return array<string, mixed>
     */
    private function migrateRecordsToSurvivor(array $puzzlesToMerge, Puzzle $survivorPuzzle, null|StoredPicture $keptAsBox, Player $reviewer): array
    {
        $inventory = [
            'solvingTimes' => [],
            'collectionItems' => ['moved' => [], 'droppedAsDuplicate' => []],
            'wishListItems' => ['moved' => [], 'droppedAsDuplicate' => []],
            'lentPuzzles' => ['moved' => [], 'droppedAsDuplicate' => []],
            'lentPuzzleTransfers' => [],
            'puzzleQaEntries' => [],
            'puzzleQaDuplicateTips' => [],
            'previouslyOwnedPuzzles' => [],
            'hiddenResults' => [],
            'leaguePlannedPuzzles' => [],
            'leaguePuzzleSetItems' => ['moved' => [], 'droppedAsDuplicate' => []],
            // A place given up because the survivor is in the same box is written down whole: two puzzles of one box
            // merged by mistake is what boxes are for, and the revert gives the place back
            'puzzleBoxItems' => ['moved' => [], 'givenUp' => []],
            'puzzleBoxSeparationItems' => ['moved' => [], 'givenUp' => []],
            'eventCollectionEntries' => ['moved' => [], 'droppedAsDuplicate' => []],
            'competitionRoundPuzzles' => ['moved' => [], 'droppedAsDuplicate' => [], 'unboxedSet' => []],
            'conversations' => [],
            'stopwatches' => [],
            'puzzleChessGames' => [],
            'changeRequests' => [],
            'borrowRequestItems' => ['moved' => [], 'droppedAsDuplicate' => []],
            'listingRequestItems' => [],
            'listingRequestOffers' => [],
            'importPuzzles' => [],
            'importPuzzleDecisions' => [],
            'tags' => [],
            // Sell/swap offers and sales, of one puzzle and of a whole box
            ...$this->mergedPuzzlesInOffers->moveOntoSurvivor($puzzlesToMerge, $survivorPuzzle),
            // The box picture and the further ones, each written down as it was (docs/features/puzzle-pictures.md)
            'puzzlePictures' => $this->mergedPuzzlePictures->moveToSurvivor($puzzlesToMerge, $survivorPuzzle, $keptAsBox, $reviewer),
        ];
        // What this merge already moved onto the survivor, by the key of each unique constraint: with several merged
        // puzzles the second one's lookup goes to the database, which does not hold the first one's moves before the
        // flush - two rows would land on the survivor and the flush would fail
        $onSurvivor = [];
        // Round puzzles moved onto the survivor, by round - the row a later duplicate is dropped against
        /** @var array<string, CompetitionRoundPuzzle> $roundPuzzlesOnSurvivor */
        $roundPuzzlesOnSurvivor = [];
        // The same for collection items, with the item itself: per collection and player, the item on the survivor
        /** @var array<string, CollectionItem> $survivorItems */
        $survivorItems = [];

        foreach ($puzzlesToMerge as $puzzleToMerge) {
            // Migrate solving times (records PuzzleSolvingTimeModified event which triggers statistics recalculation)
            $solvingTimes = $this->entityManager->getRepository(PuzzleSolvingTime::class)->findBy(['puzzle' => $puzzleToMerge]);
            foreach ($solvingTimes as $solvingTime) {
                $solvingTime->migrateToPuzzle($survivorPuzzle);
                $inventory['solvingTimes'][] = $solvingTime->id->toString();
            }

            // Migrate collection items (unique on collection_id + player_id + puzzle_id)
            $collectionItems = $this->entityManager->getRepository(CollectionItem::class)->findBy(['puzzle' => $puzzleToMerge]);
            foreach ($collectionItems as $item) {
                // Check if player already has survivor puzzle in the same collection
                $key = 'collection|' . ($item->collection?->id->toString() ?? 'system') . '|' . $item->player->id->toString();
                // The survivor's item itself is kept, not only "there is one": a merged item's own values fill its gaps
                $survivorItem = $survivorItems[$key] ?? $this->entityManager->getRepository(CollectionItem::class)->findOneBy([
                    'collection' => $item->collection,
                    'player' => $item->player,
                    'puzzle' => $survivorPuzzle,
                ]);
                if ($survivorItem !== null) {
                    // Two items of one player become one (CollectionItemRows::becomeOne()). What the owner wrote in their
                    // own fields (docs/features/custom-fields.md "Collection items") stays on the survivor's item, and
                    // the fields it does not hold are filled from the merged one; it keeps the larger number of copies
                    // and takes every photo of the merged item's copy - re-pointed now, before the item's removal would
                    // cascade them away. Private values: never in the audit snapshot
                    $this->collectionItemRows->becomeOne([[$survivorItem, $item]]);
                    $survivorItems[$key] = $survivorItem;
                    $this->entityManager->remove($item);
                    $inventory['collectionItems']['droppedAsDuplicate'][] = $item->id->toString();
                } else {
                    // The item moves with everything on it, the owner's own values included
                    $item->puzzle = $survivorPuzzle;
                    $survivorItems[$key] = $item;
                    $inventory['collectionItems']['moved'][] = $item->id->toString();
                }
            }

            // Migrate wish list items (unique on player_id + puzzle_id)
            $wishListItems = $this->entityManager->getRepository(WishListItem::class)->findBy(['puzzle' => $puzzleToMerge]);
            foreach ($wishListItems as $item) {
                // Check if player already has survivor puzzle in their wish list
                $key = 'wishlist|' . $item->player->id->toString();
                $existing = isset($onSurvivor[$key]) || $this->entityManager->getRepository(WishListItem::class)->findOneBy([
                    'player' => $item->player,
                    'puzzle' => $survivorPuzzle,
                ]) !== null;
                if ($existing) {
                    $this->entityManager->remove($item);
                    $inventory['wishListItems']['droppedAsDuplicate'][] = $item->id->toString();
                } else {
                    $item->puzzle = $survivorPuzzle;
                    $onSurvivor[$key] = true;
                    $inventory['wishListItems']['moved'][] = $item->id->toString();
                }
            }

            // Migrate lent puzzles (unique on owner_player_id + puzzle_id)
            $lentPuzzles = $this->entityManager->getRepository(LentPuzzle::class)->findBy(['puzzle' => $puzzleToMerge]);
            foreach ($lentPuzzles as $item) {
                // Check if owner already has survivor puzzle in lent puzzles
                // A club's loan is unique on organization + puzzle (organization-collections.md O7)
                // A loan without a registered owner has no unique key to clash on (NULLs are distinct): it is there twice
                // only when one player holds both from the same typed name. Anybody else's is their own
                $key = match (true) {
                    $item->organization !== null => 'lent-club|' . $item->organization->id->toString(),
                    $item->ownerPlayer !== null => 'lent|' . $item->ownerPlayer->id->toString(),
                    $item->currentHolderPlayer !== null => 'lent-name|' . $item->currentHolderPlayer->id->toString() . '|' . $item->ownerName,
                    default => null,
                };
                $sameLoan = match (true) {
                    $item->organization !== null => ['organization' => $item->organization],
                    $item->ownerPlayer !== null => ['ownerPlayer' => $item->ownerPlayer, 'organization' => null],
                    $item->currentHolderPlayer !== null => ['ownerPlayer' => null, 'organization' => null, 'ownerName' => $item->ownerName, 'currentHolderPlayer' => $item->currentHolderPlayer],
                    default => null,
                };
                $existing = ($key !== null && isset($onSurvivor[$key]))
                    || ($sameLoan !== null && $this->entityManager->getRepository(LentPuzzle::class)->findOneBy([...$sameLoan, 'puzzle' => $survivorPuzzle]) !== null);
                if ($existing) {
                    $this->entityManager->remove($item);
                    $inventory['lentPuzzles']['droppedAsDuplicate'][] = $item->id->toString();
                } else {
                    $item->puzzle = $survivorPuzzle;

                    if ($key !== null) {
                        $onSurvivor[$key] = true;
                    }

                    $inventory['lentPuzzles']['moved'][] = $item->id->toString();
                }
            }

            // Record which transfers move before the bulk update rewrites them - afterwards
            // they can no longer be told apart from the survivor's own transfers. Only the
            // ids are read: a loaded entity would keep pointing at the merged puzzle after
            // the bulk update, and the flush following its deletion would then fail.
            /** @var list<array{id: UuidInterface}> $transfers */
            $transfers = $this->entityManager->createQuery(
                'SELECT t.id FROM SpeedPuzzling\Web\Entity\LentPuzzleTransfer t WHERE t.puzzle = :merged'
            )->execute(['merged' => $puzzleToMerge]);

            foreach ($transfers as $transfer) {
                $inventory['lentPuzzleTransfers'][] = $transfer['id']->toString();
            }

            // Migrate lent puzzle transfer references to survivor puzzle
            $this->entityManager->createQuery(
                'UPDATE SpeedPuzzling\Web\Entity\LentPuzzleTransfer t SET t.puzzle = :survivor WHERE t.puzzle = :merged'
            )->execute(['survivor' => $survivorPuzzle, 'merged' => $puzzleToMerge]);

            // Puzzle Q&A (docs/features/home-feed/phase-5-puzzle-qa.md "Puzzle merges and reverts"): the questions and tips
            // are recorded first (the revert moves them back by id - its answers follow them), then every entry of the
            // merged puzzle moves in one bulk update - a genuine bulk move like the transfers above: the rows are never
            // loaded one by one, and a loaded entry would keep pointing at the merged puzzle when it is deleted
            /** @var list<array{id: UuidInterface}> $qaEntries */
            $qaEntries = $this->entityManager->createQuery(
                "SELECT e.id FROM SpeedPuzzling\Web\Entity\PuzzleQaEntry e WHERE e.puzzle = :merged AND e.question IS NULL"
            )->execute(['merged' => $puzzleToMerge]);

            foreach ($qaEntries as $qaEntry) {
                $inventory['puzzleQaEntries'][] = $qaEntry['id']->toString();
            }

            $this->entityManager->createQuery(
                'UPDATE SpeedPuzzling\Web\Entity\PuzzleQaEntry e SET e.puzzle = :survivor WHERE e.puzzle = :merged'
            )->execute(['survivor' => $survivorPuzzle, 'merged' => $puzzleToMerge]);

            // One live tip per player and puzzle: a player who had a tip on both puzzles keeps the newer one, the older
            // one is dropped (soft) and listed, so the revert brings it back
            /** @var list<PuzzleQaEntry> $liveTips */
            $liveTips = $this->entityManager->createQuery(
                'SELECT e FROM SpeedPuzzling\Web\Entity\PuzzleQaEntry e WHERE e.puzzle = :survivor AND e.kind = :tip AND e.deletedAt IS NULL AND e.player IS NOT NULL ORDER BY e.createdAt DESC, e.id DESC'
            )->execute(['survivor' => $survivorPuzzle, 'tip' => PuzzleQaKind::Tip]);
            $tipAuthors = [];

            foreach ($liveTips as $liveTip) {
                $authorId = $liveTip->player?->id->toString() ?? '';

                if (isset($tipAuthors[$authorId])) {
                    $liveTip->droppedAsMergeDuplicate($this->clock->now());
                    $inventory['puzzleQaDuplicateTips'][] = $liveTip->id->toString();
                    continue;
                }

                $tipAuthors[$authorId] = true;
            }

            // "Previously owned" entries (the player's own history, docs/features/collections/home-collection/README.md)
            // - no unique constraint, a blocking foreign key: they move with everything on them
            $previouslyOwnedPuzzles = $this->entityManager->getRepository(PreviouslyOwnedPuzzle::class)->findBy(['puzzle' => $puzzleToMerge]);
            foreach ($previouslyOwnedPuzzles as $previouslyOwned) {
                $previouslyOwned->puzzleMergedInto($survivorPuzzle);
                $inventory['previouslyOwnedPuzzles'][] = $previouslyOwned->id->toString();
            }

            // Hidden results waiting to be shown (docs/features/hidden-results.md) - a blocking foreign key, no unique key:
            // they move and are released onto the survivor
            foreach ($this->entityManager->getRepository(HiddenResult::class)->findBy(['puzzle' => $puzzleToMerge]) as $hiddenResult) {
                $hiddenResult->puzzleMergedInto($survivorPuzzle);
                $inventory['hiddenResults'][] = $hiddenResult->id->toString();
            }

            // A league's puzzle plan (docs/features/leagues/puzzle-plan.md) means the survivor now. A set holds a puzzle
            // once: the merged one's row goes when the set has the survivor already
            foreach ($this->entityManager->getRepository(LeaguePlannedPuzzle::class)->findBy(['puzzle' => $puzzleToMerge]) as $planned) {
                $planned->puzzleMergedInto($survivorPuzzle);
                $inventory['leaguePlannedPuzzles'][] = $planned->id->toString();
            }

            foreach ($this->entityManager->getRepository(LeaguePuzzleSetItem::class)->findBy(['puzzle' => $puzzleToMerge]) as $setItem) {
                $key = 'league_set|' . $setItem->league->id->toString() . '|' . $setItem->leagueDivision?->id->toString();
                $inSet = $onSurvivor[$key] ?? $this->entityManager->getRepository(LeaguePuzzleSetItem::class)->findOneBy([
                    'league' => $setItem->league,
                    'leagueDivision' => $setItem->leagueDivision,
                    'puzzle' => $survivorPuzzle,
                ]) !== null;

                if ($inSet) {
                    $this->entityManager->remove($setItem);
                    $inventory['leaguePuzzleSetItems']['droppedAsDuplicate'][] = $setItem->id->toString();
                } else {
                    $setItem->puzzleMergedInto($survivorPuzzle);
                    $inventory['leaguePuzzleSetItems']['moved'][] = $setItem->id->toString();
                }

                $onSurvivor[$key] = true;
            }

            // Its place in a box with several puzzles (docs/features/multi-box/README.md): one per box and puzzle
            foreach ($this->puzzleBoxRepository->itemsOfPuzzles([$puzzleToMerge]) as $boxItem) {
                $key = 'puzzle_box|' . $boxItem->puzzleBox->id->toString();

                if ($onSurvivor[$key] ?? $this->puzzleBoxRepository->findItem($boxItem->puzzleBox, $survivorPuzzle) !== null) {
                    $this->oneLessInBox($boxItem, array_column($inventory['puzzleBoxItems']['givenUp'], 'id'));
                    $this->puzzleBoxRepository->deleteItem($boxItem);
                    $inventory['puzzleBoxItems']['givenUp'][] = [
                        'id' => $boxItem->id->toString(),
                        'boxId' => $boxItem->puzzleBox->id->toString(),
                        'position' => $boxItem->position,
                        'label' => $boxItem->label,
                        'wholeAsOne' => $boxItem->wholeAsOne,
                    ];
                } else {
                    $boxItem->puzzleMergedInto($survivorPuzzle);
                    $inventory['puzzleBoxItems']['moved'][] = $boxItem->id->toString();
                }

                $onSurvivor[$key] = true;
            }

            foreach ($this->puzzleBoxSeparationRepository->itemsOfPuzzles([$puzzleToMerge]) as $separationItem) {
                $key = 'puzzle_box_separation|' . $separationItem->separation->id->toString();

                if ($onSurvivor[$key] ?? $this->puzzleBoxSeparationRepository->findItem($separationItem->separation, $survivorPuzzle) !== null) {
                    $this->puzzleBoxSeparationRepository->deleteItem($separationItem);
                    $inventory['puzzleBoxSeparationItems']['givenUp'][] = [
                        'id' => $separationItem->id->toString(),
                        'separationId' => $separationItem->separation->id->toString(),
                    ];
                } else {
                    $separationItem->puzzleMergedInto($survivorPuzzle);
                    $inventory['puzzleBoxSeparationItems']['moved'][] = $separationItem->id->toString();
                }

                $onSurvivor[$key] = true;
            }

            // Who brings the puzzle to an event (docs/features/collections/event-collections.md): one entry per person there
            foreach ($this->entityManager->getRepository(EventCollectionEntry::class)->findBy(['puzzle' => $puzzleToMerge]) as $eventEntry) {
                $key = 'event_collection|' . $eventEntry->collection->id->toString() . '|' . $eventEntry->player->id->toString();
                $alreadyBrought = $onSurvivor[$key] ?? $this->entityManager->getRepository(EventCollectionEntry::class)->findOneBy([
                    'collection' => $eventEntry->collection,
                    'player' => $eventEntry->player,
                    'puzzle' => $survivorPuzzle,
                ]) !== null;

                if ($alreadyBrought) {
                    $this->entityManager->remove($eventEntry);
                    $inventory['eventCollectionEntries']['droppedAsDuplicate'][] = $eventEntry->id->toString();
                } else {
                    $eventEntry->puzzleMergedInto($survivorPuzzle);
                    $inventory['eventCollectionEntries']['moved'][] = $eventEntry->id->toString();
                }

                $onSurvivor[$key] = true;
            }

            // Competition rounds reference the puzzle with a blocking foreign key: leaving
            // these behind aborts the whole merge when the puzzle is deleted. A round must
            // not end up listing the survivor twice, so drop rather than move a row whose
            // round already uses it.
            $roundPuzzles = $this->entityManager->getRepository(CompetitionRoundPuzzle::class)->findBy(['puzzle' => $puzzleToMerge]);
            foreach ($roundPuzzles as $roundPuzzle) {
                $key = 'round|' . $roundPuzzle->round->id->toString();
                $survivorRow = $roundPuzzlesOnSurvivor[$key] ?? $this->entityManager->getRepository(CompetitionRoundPuzzle::class)->findOneBy([
                    'round' => $roundPuzzle->round,
                    'puzzle' => $survivorPuzzle,
                ]);

                if ($survivorRow instanceof CompetitionRoundPuzzle) {
                    // An unboxed challenge stays unboxed on the row that is kept (spws-unboxed-per-puzzle.md)
                    if ($roundPuzzle->unboxed && $survivorRow->unboxed === false) {
                        $survivorRow->changeUnboxed(true);
                        // RevertPuzzleMergeRequestHandler switches it off again
                        $inventory['competitionRoundPuzzles']['unboxedSet'][] = $survivorRow->id->toString();
                    }

                    $this->entityManager->remove($roundPuzzle);
                    $inventory['competitionRoundPuzzles']['droppedAsDuplicate'][] = $roundPuzzle->id->toString();
                } else {
                    $roundPuzzle->moveToPuzzle($survivorPuzzle);
                    $roundPuzzlesOnSurvivor[$key] = $roundPuzzle;
                    $inventory['competitionRoundPuzzles']['moved'][] = $roundPuzzle->id->toString();
                }
            }

            // Marketplace conversations are about a puzzle - also a blocking foreign key
            $conversations = $this->entityManager->getRepository(Conversation::class)->findBy(['puzzle' => $puzzleToMerge]);
            foreach ($conversations as $conversation) {
                $conversation->puzzle = $survivorPuzzle;
                $inventory['conversations'][] = $conversation->id->toString();
            }

            // A stopwatch loses its puzzle when that is deleted: without this, a timer somebody is
            // running right now would no longer say which puzzle it is.
            $stopwatches = $this->entityManager->getRepository(Stopwatch::class)->findBy(['puzzle' => $puzzleToMerge]);
            foreach ($stopwatches as $stopwatch) {
                $stopwatch->puzzle = $survivorPuzzle;
                $inventory['stopwatches'][] = $stopwatch->id->toString();
            }

            foreach ($this->puzzleChessGameRepository->withPuzzle($puzzleToMerge) as $chessGame) {
                $chessGame->puzzleMergedInto($survivorPuzzle);
                $inventory['puzzleChessGames'][] = $chessGame->id->toString();
            }

            // Change requests are about the same puzzle - the survivor now. Every one, decided or not: a pending one
            // stays reviewable, a decided one stays in the history. Without this the delete fails (no cascade)
            foreach ($this->puzzleChangeRequestRepository->findByPuzzle($puzzleToMerge) as $changeRequest) {
                $changeRequest->puzzleMergedInto($survivorPuzzle);
                $inventory['changeRequests'][] = $changeRequest->id->toString();
            }

            // Borrow asks are about the same box - the survivor now. Dropped when the same request already holds the
            // survivor, or the same asker is already waiting for it at the same owner (custom_borrow_item_one_waiting)
            foreach ($this->entityManager->getRepository(BorrowRequestItem::class)->findBy(['puzzle' => $puzzleToMerge]) as $borrowItem) {
                $requestKey = 'borrow-request|' . $borrowItem->request->id->toString();
                // A club's ask is keyed on the organization (custom_borrow_item_one_waiting_club)
                $waitingKey = 'borrow-waiting|' . $borrowItem->asker->id->toString() . '|'
                    . ($borrowItem->organization !== null ? 'club:' . $borrowItem->organization->id->toString() : $borrowItem->owner?->id->toString());
                $isWaiting = $borrowItem->status === BorrowRequestItemStatus::Waiting;
                $sameRequest = isset($onSurvivor[$requestKey]) || $this->entityManager->getRepository(BorrowRequestItem::class)->findOneBy([
                    'request' => $borrowItem->request,
                    'puzzle' => $survivorPuzzle,
                ]) !== null;
                $sameWaiting = $isWaiting && (isset($onSurvivor[$waitingKey]) || $this->entityManager->getRepository(BorrowRequestItem::class)->findOneBy([
                    'asker' => $borrowItem->asker,
                    ...($borrowItem->organization !== null ? ['organization' => $borrowItem->organization] : ['owner' => $borrowItem->owner]),
                    'puzzle' => $survivorPuzzle,
                    'status' => BorrowRequestItemStatus::Waiting,
                ]) !== null);

                if ($sameRequest || $sameWaiting) {
                    $this->entityManager->remove($borrowItem);
                    $inventory['borrowRequestItems']['droppedAsDuplicate'][] = $borrowItem->id->toString();
                } else {
                    $borrowItem->puzzleMergedInto($survivorPuzzle);
                    $onSurvivor[$requestKey] = true;

                    if ($isWaiting) {
                        $onSurvivor[$waitingKey] = true;
                    }

                    $inventory['borrowRequestItems']['moved'][] = $borrowItem->id->toString();
                }
            }

            // Listing requests and the puzzles offered in them are about the same box - the survivor now. No unique key
            // to clash on: an ask is one per listing, and the listing moved above
            foreach ($this->entityManager->getRepository(ListingRequestItem::class)->findBy(['puzzle' => $puzzleToMerge]) as $listingRequestItem) {
                $listingRequestItem->puzzleMergedInto($survivorPuzzle);
                $inventory['listingRequestItems'][] = $listingRequestItem->id->toString();
            }

            foreach ($this->entityManager->getRepository(ListingRequestOffer::class)->findBy(['puzzle' => $puzzleToMerge]) as $listingRequestOffer) {
                $listingRequestOffer->puzzleMergedInto($survivorPuzzle);
                $inventory['listingRequestOffers'][] = $listingRequestOffer->id->toString();
            }

            // A player's import paired a puzzle of their file with this one, and their remembered pairings name it:
            // both mean the survivor now (docs/features/data-import/pairing.md "A puzzle merge"). No unique key to
            // clash on - an import's puzzle and a remembered decision are one per puzzle key, whatever they point at.
            // Without this the delete fails for the first (no cascade) and forgets the second (cascade)
            foreach ($this->dataImportPuzzleRepository->decidedToBe($puzzleToMerge) as $importPuzzle) {
                $importPuzzle->puzzleMergedInto($survivorPuzzle);
                $inventory['importPuzzles'][] = $importPuzzle->id->toString();
            }

            foreach ($this->importPuzzleDecisionRepository->forPuzzle($puzzleToMerge) as $importPuzzleDecision) {
                $importPuzzleDecision->puzzleMergedInto($survivorPuzzle);
                $inventory['importPuzzleDecisions'][] = $importPuzzleDecision->id->toString();
            }

            // Tags also cascade-delete through the join table
            $tags = $this->entityManager->getRepository(Tag::class)->createQueryBuilder('t')
                ->join('t.puzzles', 'p')
                ->where('p = :puzzle')
                ->setParameter('puzzle', $puzzleToMerge)
                ->getQuery()
                ->getResult();

            foreach ($tags as $tag) {
                $tag->puzzles->removeElement($puzzleToMerge);

                if ($tag->puzzles->contains($survivorPuzzle) === false) {
                    $tag->puzzles->add($survivorPuzzle);
                    $inventory['tags'][] = $tag->id->toString();
                }
            }
        }

        return $inventory;
    }

    /**
     * A complete box that had one puzzle twice is complete without it too, not "one is missing". The revert raises the
     * number again (RevertPuzzleMergeRequestHandler::returnToBoxes())
     *
     * @param array<string> $givenUpIds Places this merge gave up already, still in the database
     */
    private function oneLessInBox(PuzzleBoxItem $givenUp, array $givenUpIds): void
    {
        $box = $givenUp->puzzleBox;
        $places = [];

        foreach ($this->puzzleBoxRepository->itemsOf($box) as $item) {
            if (in_array($item->id->toString(), $givenUpIds, true) === false) {
                $places[$item->id->toString()] = $item->place();
            }
        }

        $before = PuzzleBoxPlace::countInside(array_values($places));
        unset($places[$givenUp->id->toString()]);
        $after = PuzzleBoxPlace::countInside(array_values($places));

        if ($after < $before && $before >= $box->puzzlesCount) {
            $box->change(EanList::fromStored($box->ean), max(2, $after));
        }
    }
}
