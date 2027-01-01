<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Ramsey\Uuid\Uuid;
use Ramsey\Uuid\UuidInterface;
use SpeedPuzzling\Web\Entity\Artist;
use SpeedPuzzling\Web\Entity\BorrowRequestItem;
use SpeedPuzzling\Web\Entity\CollectionItem;
use SpeedPuzzling\Web\Entity\CompetitionRoundPuzzle;
use SpeedPuzzling\Web\Entity\Conversation;
use SpeedPuzzling\Web\Entity\DataImportPuzzle;
use SpeedPuzzling\Web\Entity\ImportPuzzleDecision;
use SpeedPuzzling\Web\Entity\EventCollectionEntry;
use SpeedPuzzling\Web\Entity\LeaguePlannedPuzzle;
use SpeedPuzzling\Web\Entity\LeaguePuzzleSetItem;
use SpeedPuzzling\Web\Entity\LentPuzzle;
use SpeedPuzzling\Web\Entity\LentPuzzleTransfer;
use SpeedPuzzling\Web\Entity\ListingRequestItem;
use SpeedPuzzling\Web\Entity\ListingRequestOffer;
use SpeedPuzzling\Web\Entity\Manufacturer;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Entity\HiddenResult;
use SpeedPuzzling\Web\Entity\PreviouslyOwnedPuzzle;
use SpeedPuzzling\Web\Entity\Puzzle;
use SpeedPuzzling\Web\Entity\PuzzleChangeRequest;
use SpeedPuzzling\Web\Entity\PuzzleChessGame;
use SpeedPuzzling\Web\Entity\PuzzleQaEntry;
use SpeedPuzzling\Web\Entity\PuzzleSolvingTime;
use SpeedPuzzling\Web\Entity\SellSwapListItem;
use SpeedPuzzling\Web\Entity\SellSwapListItemBoxPuzzle;
use SpeedPuzzling\Web\Entity\SoldSwappedItem;
use SpeedPuzzling\Web\Entity\SoldSwappedItemBoxPuzzle;
use SpeedPuzzling\Web\Entity\Stopwatch;
use SpeedPuzzling\Web\Entity\Tag;
use SpeedPuzzling\Web\Entity\WishListItem;
use SpeedPuzzling\Web\Exceptions\InvalidPuzzleValues;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Exceptions\PuzzleChangedMeanwhile;
use SpeedPuzzling\Web\Exceptions\PuzzleMergeRequestNotFound;
use SpeedPuzzling\Web\Message\RecalculateBadgesForPlayer;
use SpeedPuzzling\Web\Message\RecalculateKarma;
use SpeedPuzzling\Web\Message\RecalculateXpForPlayer;
use SpeedPuzzling\Web\Message\RevertPuzzleMergeRequest;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\PuzzleMergeAuditRepository;
use SpeedPuzzling\Web\Repository\PuzzleMergeRequestRepository;
use SpeedPuzzling\Web\Repository\PuzzleRedirectRepository;
use SpeedPuzzling\Web\Repository\PuzzleRepository;
use SpeedPuzzling\Web\Services\ArtistResolver;
use SpeedPuzzling\Web\Services\PuzzleBoxes\MergedPuzzlesInOffers;
use SpeedPuzzling\Web\Services\PuzzleModerationDecisionRecorder;
use SpeedPuzzling\Web\Services\PuzzlePictures\MergedPuzzlePictures;
use SpeedPuzzling\Web\Services\SecretPuzzleHides;
use SpeedPuzzling\Web\Value\BrandCodeList;
use SpeedPuzzling\Web\Value\EanList;
use SpeedPuzzling\Web\Value\PuzzleModerationAction;
use SpeedPuzzling\Web\Value\PuzzleName;
use SpeedPuzzling\Web\Value\PuzzleNames;
use SpeedPuzzling\Web\Value\PuzzleReportStatus;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use SpeedPuzzling\Web\Entity\PuzzleBoxItem;
use SpeedPuzzling\Web\Entity\PuzzleBoxSeparationItem;
use SpeedPuzzling\Web\Repository\PuzzleBoxRepository;
use SpeedPuzzling\Web\Repository\PuzzleBoxSeparationRepository;
use SpeedPuzzling\Web\Value\PuzzleBoxPlace;

/**
 * Undoes an approved merge from its puzzle_merge_audit row (docs/features/puzzle-approvals.md, "Reverting a merge"):
 *
 * - the merged puzzle exists again under its own id (old links work again: its redirect goes), as the snapshot before
 *   the merge holds it;
 * - every record the merge moved onto the survivor (by the ids in the audit's inventory) goes back, when it is still
 *   on the survivor - what was logged on the survivor after the merge stays there, nothing tells it apart;
 * - the survivor gets back each field the merge changed, unless somebody changed that field after the merge (then the
 *   newer value stays and the decision says so).
 *
 * Rows the merge dropped as duplicates (a second collection item of the same player…) are gone - the audit has their
 * ids only. Merges approved before the audit existed (2026-09-16) and merges of several puzzles at once (the
 * inventory does not say which puzzle a row came from) are refused - those are reverted by hand.
 */
#[AsMessageHandler]
readonly final class RevertPuzzleMergeRequestHandler
{
    public function __construct(
        private PuzzleMergeRequestRepository $puzzleMergeRequestRepository,
        private PuzzleMergeAuditRepository $puzzleMergeAuditRepository,
        private PuzzleRepository $puzzleRepository,
        private PlayerRepository $playerRepository,
        private PuzzleRedirectRepository $puzzleRedirectRepository,
        private PuzzleModerationDecisionRecorder $puzzleModerationDecisionRecorder,
        private SecretPuzzleHides $secretPuzzleHides,
        private EntityManagerInterface $entityManager,
        private ClockInterface $clock,
        private MessageBusInterface $messageBus,
        private LoggerInterface $logger,
        private ArtistResolver $artistResolver,
        private PuzzleBoxRepository $puzzleBoxRepository,
        private PuzzleBoxSeparationRepository $puzzleBoxSeparationRepository,
        private MergedPuzzlesInOffers $mergedPuzzlesInOffers,
        private MergedPuzzlePictures $mergedPuzzlePictures,
    ) {
    }

    /**
     * @throws PuzzleMergeRequestNotFound
     * @throws PlayerNotFound
     * @throws InvalidPuzzleValues
     * @throws PuzzleChangedMeanwhile
     */
    public function __invoke(RevertPuzzleMergeRequest $message): void
    {
        $mergeRequest = $this->puzzleMergeRequestRepository->get($message->mergeRequestId);
        $admin = $this->playerRepository->get($message->adminId);

        if ($mergeRequest->status !== PuzzleReportStatus::Approved || $mergeRequest->survivorPuzzleId === null) {
            throw new InvalidPuzzleValues('Only an approved merge can be reverted.');
        }

        if (strtolower($mergeRequest->survivorPuzzleId->toString()) !== strtolower($message->survivorPuzzleId)) {
            throw new InvalidPuzzleValues('The puzzle this merge kept is not the one given.');
        }

        $audit = $this->puzzleMergeAuditRepository->findLatestForMergeRequest($mergeRequest->id)
            ?? throw new InvalidPuzzleValues('This merge was approved before merges were audited (2026-09-16) - nothing records what it changed, so it can only be reverted by hand.');

        $survivorBefore = self::arrayOf($audit->snapshotBefore['survivorPuzzle'] ?? null);
        $survivorAfter = self::arrayOf($audit->snapshotAfter['survivorPuzzle'] ?? null);
        $migrated = self::arrayOf($audit->snapshotBefore['migrated'] ?? null);
        $mergedSnapshots = array_values(array_filter(
            self::arrayOf($audit->snapshotBefore['mergedPuzzles'] ?? null),
            is_array(...),
        ));

        if (count($mergedSnapshots) !== 1) {
            throw new InvalidPuzzleValues('This merge joined several puzzles at once - its audit does not say which record came from which puzzle, so it can only be reverted by hand.');
        }

        /** @var array<string, mixed> $mergedSnapshot */
        $mergedSnapshot = $mergedSnapshots[0];
        $restoredId = self::stringOf($mergedSnapshot['id'] ?? null);

        if ($restoredId === null || Uuid::isValid($restoredId) === false || $survivorBefore === [] || $survivorAfter === []) {
            throw new InvalidPuzzleValues('The audit of this merge is incomplete - it can only be reverted by hand.');
        }

        // Sellers first, then the puzzle: the order everybody who writes offers keeps (SellerOffersLock)
        $lockedSellerIds = $this->mergedPuzzlesInOffers->lockSellers([$mergeRequest->survivorPuzzleId->toString()]);

        // The survivor is locked like a merge locks it: an edit committing meanwhile waits until the revert commits
        $locked = [];

        foreach ($this->puzzleRepository->findByIdsForUpdate([$mergeRequest->survivorPuzzleId->toString(), $restoredId]) as $puzzle) {
            $locked[strtolower($puzzle->id->toString())] = $puzzle;
        }

        $this->mergedPuzzlesInOffers->assertNoOtherSeller([$mergeRequest->survivorPuzzleId->toString()], $lockedSellerIds);

        if (isset($locked[strtolower($restoredId)])) {
            throw new InvalidPuzzleValues('The merged puzzle exists - this merge was reverted already.');
        }

        $survivor = $locked[strtolower($mergeRequest->survivorPuzzleId->toString())]
            ?? throw new InvalidPuzzleValues('The puzzle this merge kept no longer exists (a later merge or a deletion) - revert that first.');

        $restored = $this->restorePuzzle($mergedSnapshot, $restoredId);
        $this->puzzleRepository->save($restored);

        $keptOnSurvivor = $this->restoreSurvivor($survivor, $survivorBefore, $survivorAfter);
        [$movedBack, $affectedPlayerIds] = $this->moveRecordsBack($migrated, $survivor, $restored);
        $pictures = $this->mergedPuzzlePictures->giveBack($migrated['puzzlePictures'] ?? null, $survivor, $restored);
        $movedBack['puzzlePictures'] = $pictures['returned'];

        // Its old address shows the puzzle again instead of redirecting to the survivor
        $redirect = $this->puzzleRedirectRepository->findByOldPuzzleId($restoredId);

        if ($redirect !== null) {
            $this->puzzleRedirectRepository->delete($redirect);
        }

        $this->secretPuzzleHides->resync($survivor, $restored);

        $now = $this->clock->now();
        $mergeRequest->revert($admin, $now, [$restored->id->toString()]);

        $notRestored = [];

        foreach ($migrated as $kind => $records) {
            if (is_array($records) && is_array($records['droppedAsDuplicate'] ?? null) && $records['droppedAsDuplicate'] !== []) {
                $notRestored[(string) $kind] = count($records['droppedAsDuplicate']);
            }
        }

        // A place whose box a moderator undid after the merge has nowhere to go back to
        $placesWithoutBox = count(array_filter(
            self::arrayOf(self::arrayOf($migrated['puzzleBoxItems'] ?? null)['givenUp'] ?? null),
            fn (mixed $place): bool => $this->puzzleBoxRepository->find(self::stringOf(self::arrayOf($place)['boxId'] ?? null) ?? '') === null,
        ));

        if ($placesWithoutBox > 0) {
            $notRestored['puzzleBoxItems'] = $placesWithoutBox;
        }

        // Replaced or taken away by somebody after the merge
        if ($pictures['notReturned'] > 0) {
            $notRestored['puzzlePictures'] = $pictures['notReturned'];
        }

        $this->puzzleModerationDecisionRecorder->record(
            action: PuzzleModerationAction::MergeRequestReverted,
            decidedBy: $admin,
            source: $message->decisionSource,
            puzzleId: $survivor->id,
            puzzleName: $survivor->name,
            mergeRequestId: $mergeRequest->id,
            note: $message->note,
            details: [
                'survivorPuzzleId' => $survivor->id->toString(),
                // The same key as an approved merge's details: the restored puzzle's history finds the revert by it
                'mergedPuzzleIds' => [$restored->id->toString()],
                'mergedPuzzleNames' => [$restored->name],
                'movedBack' => $movedBack,
                // Fields somebody changed on the survivor after the merge - the newer value stayed
                'keptOnSurvivor' => $keptOnSurvivor,
                // Rows the merge deleted as duplicates - not restorable
                'notRestored' => $notRestored,
            ],
        );

        // Results moved: whose first solve of which puzzle changes on both puzzles - the chain rebuild of one result
        // does not see the puzzle it left, a player's full rebuild does
        foreach ($affectedPlayerIds as $playerId) {
            $this->messageBus->dispatch(new RecalculateXpForPlayer($playerId));
            $this->messageBus->dispatch(new RecalculateBadgesForPlayer($playerId));
        }

        // The reporter's accepted report is not one any more, the merged puzzle's adder has their own puzzle again
        $this->messageBus->dispatch(RecalculateKarma::forPlayers(
            $mergeRequest->reporter,
            $mergeRequest->reviewedBy,
            $admin,
            $survivor->addedByUser,
            $restored->addedByUser,
        ));

        if ($mergeRequest->reporter !== null) {
            $this->messageBus->dispatch(new RecalculateBadgesForPlayer($mergeRequest->reporter->id->toString()));
        }

        $this->logger->info('Puzzle merge {mergeRequestId} reverted: {restoredPuzzleId} restored from {survivorPuzzleId}', [
            'mergeRequestId' => $mergeRequest->id->toString(),
            'survivorPuzzleId' => $survivor->id->toString(),
            'restoredPuzzleId' => $restored->id->toString(),
            'movedBack' => $movedBack,
            'keptOnSurvivor' => $keptOnSurvivor,
            'notRestored' => $notRestored,
        ]);
    }

    /**
     * @param array<mixed> $snapshot
     */
    private function restorePuzzle(array $snapshot, string $id): Puzzle
    {
        $manufacturerId = self::stringOf($snapshot['manufacturerId'] ?? null);
        $addedById = self::stringOf($snapshot['addedByUserId'] ?? null);
        $name = self::stringOf($snapshot['name'] ?? null) ?? '';
        $pieces = $snapshot['piecesCount'] ?? null;
        $ratio = $snapshot['imageRatio'] ?? null;

        $puzzle = new Puzzle(
            id: Uuid::fromString($id),
            piecesCount: is_int($pieces) ? $pieces : 0,
            name: $name,
            approved: ($snapshot['approved'] ?? false) === true,
            image: self::stringOf($snapshot['image'] ?? null),
            imageRatio: is_int($ratio) || is_float($ratio) ? (float) $ratio : null,
            manufacturer: $manufacturerId !== null ? $this->entityManager->find(Manufacturer::class, $manufacturerId) : null,
            alternativeNames: self::namesOf($snapshot),
            addedByUser: $addedById !== null ? $this->entityManager->find(Player::class, $addedById) : null,
            addedAt: self::dateOf($snapshot['addedAt'] ?? null),
            brandCodes: BrandCodeList::fromStored(self::stringOf($snapshot['identificationNumber'] ?? null)),
            eans: EanList::fromStored(self::stringOf($snapshot['ean'] ?? null)),
            isAvailable: ($snapshot['isAvailable'] ?? false) === true,
            hideImageUntil: self::dateOf($snapshot['hideImageUntil'] ?? null),
            hideUntil: self::dateOf($snapshot['hideUntil'] ?? null),
            nameLanguage: self::stringOf($snapshot['nameLanguage'] ?? null),
        );

        // Its artists as the audit has them - an audit from before the artists has none
        $puzzle->changeArtists($this->artistsOf($snapshot));

        return $puzzle;
    }

    /**
     * Each field the merge changed goes back - unless it differs from what the merge left (somebody edited it since).
     *
     * @param array<mixed> $before
     * @param array<mixed> $after
     * @return list<string> The fields kept as they are now
     */
    private function restoreSurvivor(Puzzle $survivor, array $before, array $after): array
    {
        $kept = [];
        $current = [
            'name' => $survivor->name,
            'nameLanguage' => $survivor->nameLanguage,
            'alternativeNames' => $survivor->alternativeNames,
        ];

        $namesOf = static fn (array $snapshot): array => [
            self::stringOf($snapshot['name'] ?? null),
            self::stringOf($snapshot['nameLanguage'] ?? null),
            self::namesOf($snapshot)->toArray(),
        ];

        if ($namesOf($before) !== $namesOf($after)) {
            if ($namesOf($current) === $namesOf($after)) {
                $survivor->changeNames(
                    self::stringOf($before['name'] ?? null) ?? $survivor->name,
                    self::stringOf($before['nameLanguage'] ?? null),
                    self::namesOf($before),
                    $this->clock->now(),
                );
            } else {
                $kept[] = 'names';
            }
        }

        $piecesBefore = $before['piecesCount'] ?? null;

        if (is_int($piecesBefore) && $piecesBefore !== ($after['piecesCount'] ?? null)) {
            if ($survivor->piecesCount === ($after['piecesCount'] ?? null)) {
                $survivor->piecesCount = $piecesBefore;
            } else {
                $kept[] = 'piecesCount';
            }
        }

        $eansBefore = EanList::fromStored(self::stringOf($before['ean'] ?? null));
        $eansAfter = EanList::fromStored(self::stringOf($after['ean'] ?? null));
        $codesBefore = BrandCodeList::fromStored(self::stringOf($before['identificationNumber'] ?? null));
        $codesAfter = BrandCodeList::fromStored(self::stringOf($after['identificationNumber'] ?? null));
        $eans = $survivor->eans();
        $codes = $survivor->brandCodes();

        if ($eansBefore->equals($eansAfter) === false) {
            if ($eans->equals($eansAfter)) {
                $eans = $eansBefore;
            } else {
                $kept[] = 'ean';
            }
        }

        if ($codesBefore->equals($codesAfter) === false) {
            if ($codes->equals($codesAfter)) {
                $codes = $codesBefore;
            } else {
                $kept[] = 'identificationNumber';
            }
        }

        $survivor->updateProductIdentifiers($eans, $codes);

        $manufacturerBefore = self::stringOf($before['manufacturerId'] ?? null);
        $manufacturerAfter = self::stringOf($after['manufacturerId'] ?? null);

        if ($manufacturerBefore !== $manufacturerAfter) {
            $manufacturer = $manufacturerBefore !== null ? $this->entityManager->find(Manufacturer::class, $manufacturerBefore) : null;

            if ($survivor->manufacturer?->id->toString() === $manufacturerAfter && ($manufacturerBefore === null || $manufacturer !== null)) {
                $survivor->manufacturer = $manufacturer;
            } else {
                $kept[] = 'manufacturer';
            }
        }

        $imageBefore = self::stringOf($before['image'] ?? null);
        $imageAfter = self::stringOf($after['image'] ?? null);

        if ($imageBefore !== $imageAfter) {
            if ($survivor->image === $imageAfter && $imageBefore !== null) {
                $ratio = $before['imageRatio'] ?? null;
                // The file is still in the storage - a merge deletes no picture. What it carried when uploaded is not
                // in the audit
                $survivor->useImage($imageBefore, is_int($ratio) || is_float($ratio) ? (float) $ratio : null, null);
            } else {
                $kept[] = 'image';
            }
        }

        $artistsBefore = self::artistIdsOf($before);

        if ($artistsBefore !== self::artistIdsOf($after)) {
            if ($survivor->artistIds() === self::artistIdsOf($after)) {
                $survivor->changeArtists($this->artistsOf($before));
            } else {
                $kept[] = 'artists';
            }
        }

        // The merge approved the survivor because the merged puzzle was approved - the restored puzzle carries that
        if (($before['approved'] ?? null) === false && ($after['approved'] ?? null) === true && $survivor->approved) {
            $survivor->approved = false;
            $survivor->approvedAt = null;
            $survivor->approvedBy = null;
        }

        return $kept;
    }

    /**
     * @param array<mixed> $migrated
     * @return array{0: array<string, int>, 1: list<string>} What moved back per kind, and the players whose results moved
     */
    private function moveRecordsBack(array $migrated, Puzzle $survivor, Puzzle $restored): array
    {
        $onSurvivor = static fn (null|Puzzle $puzzle): bool => $puzzle !== null && $puzzle->id->equals($survivor->id);
        $movedBack = [];
        $playerIds = [];

        $movedBack['solvingTimes'] = $this->each(PuzzleSolvingTime::class, self::movedIds($migrated, 'solvingTimes'), static function (PuzzleSolvingTime $time) use ($onSurvivor, $restored, &$playerIds): bool {
            if ($onSurvivor($time->puzzle) === false) {
                return false;
            }

            $time->returnAfterMergeRevert($restored);

            foreach ($time->memberPlayerIds() as $playerId) {
                $playerIds[$playerId] = true;
            }

            return true;
        });

        $movedBack['collectionItems'] = $this->each(CollectionItem::class, self::movedIds($migrated, 'collectionItems'), static function (CollectionItem $item) use ($onSurvivor, $restored): bool {
            if ($onSurvivor($item->puzzle) === false) {
                return false;
            }

            $item->puzzle = $restored;

            return true;
        });

        $movedBack['wishListItems'] = $this->each(WishListItem::class, self::movedIds($migrated, 'wishListItems'), static function (WishListItem $item) use ($onSurvivor, $restored): bool {
            if ($onSurvivor($item->puzzle) === false) {
                return false;
            }

            $item->puzzle = $restored;

            return true;
        });

        $movedBack['sellSwapListItems'] = $this->each(SellSwapListItem::class, self::movedIds($migrated, 'sellSwapListItems'), static function (SellSwapListItem $item) use ($onSurvivor, $restored): bool {
            if ($onSurvivor($item->puzzle) === false) {
                return false;
            }

            $item->puzzleMergedInto($restored);

            return true;
        });

        $movedBack['sellSwapListItemBoxPuzzles'] = $this->each(SellSwapListItemBoxPuzzle::class, self::movedIds($migrated, 'sellSwapListItemBoxPuzzles'), static function (SellSwapListItemBoxPuzzle $place) use ($onSurvivor, $restored): bool {
            if ($onSurvivor($place->puzzle) === false) {
                return false;
            }

            $place->puzzleMergedInto($restored);

            return true;
        }) + $this->mergedPuzzlesInOffers->returnToOffers(self::arrayOf(self::arrayOf($migrated['sellSwapListItemBoxPuzzles'] ?? null)['givenUp'] ?? null), $survivor, $restored);

        $movedBack['lentPuzzles'] = $this->each(LentPuzzle::class, self::movedIds($migrated, 'lentPuzzles'), static function (LentPuzzle $item) use ($onSurvivor, $restored): bool {
            if ($onSurvivor($item->puzzle) === false) {
                return false;
            }

            $item->puzzle = $restored;

            return true;
        });

        $movedBack['lentPuzzleTransfers'] = $this->each(LentPuzzleTransfer::class, self::movedIds($migrated, 'lentPuzzleTransfers'), static function (LentPuzzleTransfer $transfer) use ($onSurvivor, $restored): bool {
            if ($onSurvivor($transfer->puzzle) === false) {
                return false;
            }

            $transfer->puzzleMergeReverted($restored);

            return true;
        });

        $movedBack['soldSwappedItems'] = $this->each(SoldSwappedItem::class, self::movedIds($migrated, 'soldSwappedItems'), static function (SoldSwappedItem $item) use ($onSurvivor, $restored): bool {
            if ($onSurvivor($item->puzzle) === false) {
                return false;
            }

            $item->puzzleMergedInto($restored);

            return true;
        });

        $movedBack['soldSwappedItemBoxPuzzles'] = $this->each(SoldSwappedItemBoxPuzzle::class, self::movedIds($migrated, 'soldSwappedItemBoxPuzzles'), static function (SoldSwappedItemBoxPuzzle $place) use ($onSurvivor, $restored): bool {
            if ($onSurvivor($place->puzzle) === false) {
                return false;
            }

            $place->puzzleMergedInto($restored);

            return true;
        }) + $this->mergedPuzzlesInOffers->returnToSales(self::arrayOf(self::arrayOf($migrated['soldSwappedItemBoxPuzzles'] ?? null)['givenUp'] ?? null), $survivor, $restored);

        $movedBack['previouslyOwnedPuzzles'] = $this->each(PreviouslyOwnedPuzzle::class, self::movedIds($migrated, 'previouslyOwnedPuzzles'), static function (PreviouslyOwnedPuzzle $entry) use ($onSurvivor, $restored): bool {
            if ($onSurvivor($entry->puzzle) === false) {
                return false;
            }

            $entry->puzzleMergedInto($restored);

            return true;
        });

        $movedBack['hiddenResults'] = $this->each(HiddenResult::class, self::movedIds($migrated, 'hiddenResults'), static function (HiddenResult $hiddenResult) use ($onSurvivor, $restored): bool {
            if ($onSurvivor($hiddenResult->puzzle) === false) {
                return false;
            }

            $hiddenResult->puzzleMergedInto($restored);

            return true;
        });

        $movedBack['leaguePlannedPuzzles'] = $this->each(LeaguePlannedPuzzle::class, self::movedIds($migrated, 'leaguePlannedPuzzles'), static function (LeaguePlannedPuzzle $planned) use ($onSurvivor, $restored): bool {
            if ($onSurvivor($planned->puzzle) === false) {
                return false;
            }

            $planned->puzzleMergedInto($restored);

            return true;
        });

        $movedBack['leaguePuzzleSetItems'] = $this->each(LeaguePuzzleSetItem::class, self::movedIds($migrated, 'leaguePuzzleSetItems'), static function (LeaguePuzzleSetItem $setItem) use ($onSurvivor, $restored): bool {
            if ($onSurvivor($setItem->puzzle) === false) {
                return false;
            }

            $setItem->puzzleMergedInto($restored);

            return true;
        });

        $movedBack['puzzleBoxItems'] = $this->each(PuzzleBoxItem::class, self::movedIds($migrated, 'puzzleBoxItems'), static function (PuzzleBoxItem $boxItem) use ($onSurvivor, $restored): bool {
            if ($onSurvivor($boxItem->puzzle) === false) {
                return false;
            }

            $boxItem->puzzleMergedInto($restored);

            return true;
        }) + $this->returnToBoxes(self::arrayOf(self::arrayOf($migrated['puzzleBoxItems'] ?? null)['givenUp'] ?? null), $restored);

        $movedBack['puzzleBoxSeparationItems'] = $this->each(PuzzleBoxSeparationItem::class, self::movedIds($migrated, 'puzzleBoxSeparationItems'), static function (PuzzleBoxSeparationItem $separationItem) use ($onSurvivor, $restored): bool {
            if ($onSurvivor($separationItem->puzzle) === false) {
                return false;
            }

            $separationItem->puzzleMergedInto($restored);

            return true;
        }) + $this->returnToSeparations(self::arrayOf(self::arrayOf($migrated['puzzleBoxSeparationItems'] ?? null)['givenUp'] ?? null), $restored);

        $movedBack['eventCollectionEntries'] = $this->each(EventCollectionEntry::class, self::movedIds($migrated, 'eventCollectionEntries'), static function (EventCollectionEntry $entry) use ($onSurvivor, $restored): bool {
            if ($onSurvivor($entry->puzzle) === false) {
                return false;
            }

            $entry->puzzleMergedInto($restored);

            return true;
        });

        $movedBack['competitionRoundPuzzles'] = $this->each(CompetitionRoundPuzzle::class, self::movedIds($migrated, 'competitionRoundPuzzles'), static function (CompetitionRoundPuzzle $roundPuzzle) use ($onSurvivor, $restored): bool {
            if ($onSurvivor($roundPuzzle->puzzle) === false) {
                return false;
            }

            $roundPuzzle->moveToPuzzle($restored);

            return true;
        });

        // A kept row the merge made unboxed (a dropped unboxed duplicate, spws-unboxed-per-puzzle.md) is boxed again
        $roundPuzzleRecords = $migrated['competitionRoundPuzzles'] ?? null;
        $unboxedSet = is_array($roundPuzzleRecords) ? ($roundPuzzleRecords['unboxedSet'] ?? []) : [];
        foreach (is_array($unboxedSet) ? array_filter($unboxedSet, is_string(...)) : [] as $roundPuzzleId) {
            $roundPuzzle = Uuid::isValid($roundPuzzleId) ? $this->entityManager->find(CompetitionRoundPuzzle::class, $roundPuzzleId) : null;
            $roundPuzzle?->changeUnboxed(false);
        }

        $movedBack['conversations'] = $this->each(Conversation::class, self::movedIds($migrated, 'conversations'), static function (Conversation $conversation) use ($onSurvivor, $restored): bool {
            if ($onSurvivor($conversation->puzzle) === false) {
                return false;
            }

            $conversation->puzzle = $restored;

            return true;
        });

        $movedBack['stopwatches'] = $this->each(Stopwatch::class, self::movedIds($migrated, 'stopwatches'), static function (Stopwatch $stopwatch) use ($onSurvivor, $restored): bool {
            if ($onSurvivor($stopwatch->puzzle) === false) {
                return false;
            }

            $stopwatch->puzzle = $restored;

            return true;
        });

        $movedBack['puzzleChessGames'] = $this->each(PuzzleChessGame::class, self::movedIds($migrated, 'puzzleChessGames'), static function (PuzzleChessGame $chessGame) use ($onSurvivor, $restored): bool {
            if ($onSurvivor($chessGame->puzzle) === false) {
                return false;
            }

            $chessGame->puzzleMergedInto($restored);

            return true;
        });

        $movedBack['changeRequests'] = $this->each(PuzzleChangeRequest::class, self::movedIds($migrated, 'changeRequests'), static function (PuzzleChangeRequest $changeRequest) use ($onSurvivor, $restored): bool {
            if ($onSurvivor($changeRequest->puzzle) === false) {
                return false;
            }

            $changeRequest->puzzleMergeReverted($restored);

            return true;
        });

        $movedBack['borrowRequestItems'] = $this->each(BorrowRequestItem::class, self::movedIds($migrated, 'borrowRequestItems'), static function (BorrowRequestItem $item) use ($onSurvivor, $restored): bool {
            if ($onSurvivor($item->puzzle) === false) {
                return false;
            }

            $item->puzzleMergedInto($restored);

            return true;
        });

        $movedBack['listingRequestItems'] = $this->each(ListingRequestItem::class, self::movedIds($migrated, 'listingRequestItems'), static function (ListingRequestItem $item) use ($onSurvivor, $restored): bool {
            if ($onSurvivor($item->puzzle) === false) {
                return false;
            }

            $item->puzzleMergedInto($restored);

            return true;
        });

        $movedBack['listingRequestOffers'] = $this->each(ListingRequestOffer::class, self::movedIds($migrated, 'listingRequestOffers'), static function (ListingRequestOffer $offer) use ($onSurvivor, $restored): bool {
            if ($onSurvivor($offer->puzzle) === false) {
                return false;
            }

            $offer->puzzleMergedInto($restored);

            return true;
        });

        $movedBack['importPuzzles'] = $this->each(DataImportPuzzle::class, self::movedIds($migrated, 'importPuzzles'), static function (DataImportPuzzle $importPuzzle) use ($onSurvivor, $restored): bool {
            if ($onSurvivor($importPuzzle->puzzle) === false) {
                return false;
            }

            $importPuzzle->puzzleMergedInto($restored);

            return true;
        });

        $movedBack['importPuzzleDecisions'] = $this->each(ImportPuzzleDecision::class, self::movedIds($migrated, 'importPuzzleDecisions'), static function (ImportPuzzleDecision $decision) use ($onSurvivor, $restored): bool {
            if ($onSurvivor($decision->puzzle) === false) {
                return false;
            }

            $decision->puzzleMergedInto($restored);

            return true;
        });

        // Puzzle Q&A (docs/features/home-feed/phase-5-puzzle-qa.md "Puzzle merges and reverts"): the questions and tips the
        // merge moved go back while they are still on the survivor, and every answer follows its question - also one
        // written on the survivor after the merge (an answer's puzzle is always its question's). A genuine bulk move
        // (the merge's own was one): the entries are never loaded one by one. Newer questions and tips stay
        $movedBack['puzzleQaEntries'] = $this->each(PuzzleQaEntry::class, self::movedIds($migrated, 'puzzleQaEntries'), function (PuzzleQaEntry $entry) use ($onSurvivor, $restored): bool {
            if ($onSurvivor($entry->puzzle) === false) {
                return false;
            }

            $entry->movedBackTo($restored);

            foreach ($this->entityManager->getRepository(PuzzleQaEntry::class)->findBy(['question' => $entry]) as $answer) {
                $answer->movedBackTo($restored);
            }

            return true;
        });

        // The older tips the merge dropped as a player's second live tip come back (unless deleted otherwise meanwhile)
        $movedBack['puzzleQaDuplicateTips'] = $this->each(PuzzleQaEntry::class, self::movedIds($migrated, 'puzzleQaDuplicateTips'), static fn (PuzzleQaEntry $tip): bool => $tip->restoredAfterMergeRevert());

        // The inventory lists the tags the merge added to the survivor - a tag both puzzles had stays on the survivor
        $movedBack['tags'] = $this->each(Tag::class, self::movedIds($migrated, 'tags'), static function (Tag $tag) use ($survivor, $restored): bool {
            $tag->puzzles->removeElement($survivor);

            if ($tag->puzzles->contains($restored) === false) {
                $tag->puzzles->add($restored);
            }

            return true;
        });

        return [array_filter($movedBack), array_keys($playerIds)];
    }

    /**
     * The places the merge gave up because both puzzles were in the same box - in every box that still exists. Under
     * their old ids: an earlier merge that moved the same row finds it again when it is reverted too.
     *
     * @param array<mixed> $places
     */
    private function returnToBoxes(array $places, Puzzle $restored): int
    {
        $returned = 0;

        foreach ($places as $place) {
            $place = self::arrayOf($place);
            $box = $this->puzzleBoxRepository->find(self::stringOf($place['boxId'] ?? null) ?? '');

            if ($box === null) {
                continue;
            }

            $wholeAsOne = ($place['wholeAsOne'] ?? false) === true;
            $inside = PuzzleBoxPlace::countInside([
                ...array_map(static fn (PuzzleBoxItem $item): PuzzleBoxPlace => $item->place(), $this->puzzleBoxRepository->itemsOf($box)),
                new PuzzleBoxPlace($restored->id->toString(), self::stringOf($place['label'] ?? null), $wholeAsOne),
            ]);

            // A moderator may have lowered the number after the merge
            if ($inside > $box->puzzlesCount) {
                $box->change(EanList::fromStored($box->ean), $inside);
            }

            $this->puzzleBoxRepository->saveItem(new PuzzleBoxItem(
                id: self::idOf($place),
                puzzleBox: $box,
                puzzle: $restored,
                position: is_int($place['position'] ?? null) ? $place['position'] : 0,
                label: self::stringOf($place['label'] ?? null),
                wholeAsOne: $wholeAsOne,
            ));
            $returned++;
        }

        return $returned;
    }

    /**
     * @param array<mixed> $places
     */
    private function returnToSeparations(array $places, Puzzle $restored): int
    {
        $returned = 0;

        foreach ($places as $place) {
            $place = self::arrayOf($place);
            $separation = $this->puzzleBoxSeparationRepository->find(self::stringOf($place['separationId'] ?? null) ?? '');

            if ($separation !== null) {
                $this->puzzleBoxSeparationRepository->saveItem(new PuzzleBoxSeparationItem(self::idOf($place), $separation, $restored));
                $returned++;
            }
        }

        return $returned;
    }

    /**
     * @param array<mixed> $record
     */
    private static function idOf(array $record): UuidInterface
    {
        $id = self::stringOf($record['id'] ?? null);

        return $id !== null && Uuid::isValid($id) ? Uuid::fromString($id) : Uuid::uuid7();
    }

    /**
     * @template T of object
     * @param class-string<T> $class
     * @param list<string> $ids
     * @param callable(T): bool $moveBack
     */
    private function each(string $class, array $ids, callable $moveBack): int
    {
        $moved = 0;

        foreach ($ids as $id) {
            $entity = Uuid::isValid($id) ? $this->entityManager->find($class, $id) : null;

            if ($entity !== null && $moveBack($entity)) {
                $moved++;
            }
        }

        return $moved;
    }

    /**
     * The ids the merge moved of one kind - a plain list, or {moved, droppedAsDuplicate} (dropped ones are gone).
     * Kinds the merge did not move yet when it ran are missing from older audits.
     *
     * @param array<mixed> $migrated
     * @return list<string>
     */
    private static function movedIds(array $migrated, string $kind): array
    {
        $records = $migrated[$kind] ?? [];

        if (is_array($records) && array_key_exists('moved', $records)) {
            $records = $records['moved'];
        }

        return is_array($records) ? array_values(array_filter($records, is_string(...))) : [];
    }

    /**
     * The artists' ids of a snapshot, in order - none in an audit from before the artists.
     *
     * @param array<mixed> $snapshot
     * @return list<string>
     */
    private static function artistIdsOf(array $snapshot): array
    {
        $ids = $snapshot['artistIds'] ?? [];

        return is_array($ids) ? array_values(array_map(strtolower(...), array_filter($ids, is_string(...)))) : [];
    }

    /**
     * The artists of a snapshot that still exist. One merged or deleted since is found by its name (another artist
     * of that name now), else left out - never created again.
     *
     * @param array<mixed> $snapshot
     * @return list<Artist>
     */
    private function artistsOf(array $snapshot): array
    {
        $names = is_array($snapshot['artistNames'] ?? null) ? array_values($snapshot['artistNames']) : [];
        $artists = [];

        foreach (self::artistIdsOf($snapshot) as $index => $artistId) {
            $artist = Uuid::isValid($artistId) ? $this->entityManager->find(Artist::class, $artistId) : null;
            $name = $names[$index] ?? null;

            if ($artist === null && is_string($name)) {
                $artist = $this->artistResolver->findExisting($name);
            }

            if ($artist !== null) {
                $artists[strtolower($artist->id->toString())] = $artist;
            }
        }

        return array_slice(array_values($artists), 0, Puzzle::MAX_ARTISTS);
    }

    /**
     * Snapshots hold `alternativeNames` + `nameLanguage` since the names editor, older ones an `alternativeName` string.
     *
     * @param array<mixed> $snapshot
     */
    private static function namesOf(array $snapshot): PuzzleNames
    {
        if (is_array($snapshot['alternativeNames'] ?? null)) {
            return PuzzleNames::fromArray($snapshot['alternativeNames']);
        }

        $legacy = self::stringOf($snapshot['alternativeName'] ?? null);

        return $legacy !== null ? new PuzzleNames([new PuzzleName($legacy, null)]) : new PuzzleNames();
    }

    /**
     * @return array<mixed>
     */
    private static function arrayOf(mixed $value): array
    {
        return is_array($value) ? $value : [];
    }

    private static function stringOf(mixed $value): null|string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }

    private static function dateOf(mixed $value): null|DateTimeImmutable
    {
        $value = self::stringOf($value);

        if ($value === null) {
            return null;
        }

        $date = DateTimeImmutable::createFromFormat(DATE_ATOM, $value);

        return $date !== false ? $date : null;
    }
}
