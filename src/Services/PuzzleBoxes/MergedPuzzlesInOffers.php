<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\PuzzleBoxes;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Puzzle;
use SpeedPuzzling\Web\Entity\SellSwapListItem;
use SpeedPuzzling\Web\Entity\SellSwapListItemBoxPuzzle;
use SpeedPuzzling\Web\Entity\SoldSwappedItem;
use SpeedPuzzling\Web\Entity\SoldSwappedItemBoxPuzzle;
use SpeedPuzzling\Web\Exceptions\PuzzleChangedMeanwhile;
use SpeedPuzzling\Web\Exceptions\SellSwapListItemNotFound;
use SpeedPuzzling\Web\Exceptions\SoldSwappedItemNotFound;
use SpeedPuzzling\Web\Repository\ConversationRepository;
use SpeedPuzzling\Web\Repository\SellSwapListItemBoxPuzzleRepository;
use SpeedPuzzling\Web\Repository\SellSwapListItemRepository;
use SpeedPuzzling\Web\Repository\SoldSwappedItemBoxPuzzleRepository;
use SpeedPuzzling\Web\Repository\SoldSwappedItemRepository;
use SpeedPuzzling\Web\Services\ListingPhotos\ListingPhotosGoing;
use SpeedPuzzling\Web\Services\ListingRequest\ListingRequestCloser;
use SpeedPuzzling\Web\Services\SellSwap\SellerOffersLock;

/**
 * What a puzzle merge does with sell/swap offers and sales (ApprovePuzzleMergeRequestHandler), and the part of its revert
 * that brings given up places back (docs/features/multi-box/README.md "Offering a whole box").
 *
 * - An offer of one puzzle moves onto the survivor. A player offers a puzzle once: with the survivor offered already, or
 *   two merged puzzles offered, one offer stays and the others go.
 * - An offer of a whole box never goes. Its merged puzzle becomes the survivor, twice the survivor in one box is one
 *   place. When the player also offers the puzzle alone, the single offer goes.
 * - Two box offers of one player that both hold the survivor now both stay - the seller decides.
 * - A sale moves the same way and never goes.
 */
readonly final class MergedPuzzlesInOffers
{
    public function __construct(
        private SellerOffersLock $sellerOffersLock,
        private SellSwapListItemRepository $sellSwapListItemRepository,
        private SellSwapListItemBoxPuzzleRepository $listingBoxPuzzleRepository,
        private SoldSwappedItemRepository $soldSwappedItemRepository,
        private SoldSwappedItemBoxPuzzleRepository $saleBoxPuzzleRepository,
        private ListingRequestCloser $listingRequestCloser,
        private ListingPhotosGoing $listingPhotosGoing,
        private ConversationRepository $conversationRepository,
    ) {
    }

    /**
     * Everybody who offers one of the puzzles writes no offers until the merge (or its revert) commits. Called before the
     * puzzles are locked: a seller adding an offer holds this lock and then waits for the puzzle.
     *
     * @param list<string> $puzzleIds
     * @return list<string> whose offers are locked, for assertNoOtherSeller()
     */
    public function lockSellers(array $puzzleIds): array
    {
        $sellerIds = $this->sellSwapListItemRepository->sellerIdsOf($puzzleIds);
        $this->sellerOffersLock->lock($sellerIds);

        return $sellerIds;
    }

    /**
     * Called once the puzzles are locked: nobody can offer them any more, but somebody may have between the two locks.
     * Holding the puzzles we wait for no seller - with one who is writing right now the moderator tries again.
     *
     * @param list<string> $puzzleIds
     * @param list<string> $lockedSellerIds
     *
     * @throws PuzzleChangedMeanwhile
     */
    public function assertNoOtherSeller(array $puzzleIds, array $lockedSellerIds): void
    {
        $others = array_values(array_diff($this->sellSwapListItemRepository->sellerIdsOf($puzzleIds), $lockedSellerIds));

        if ($this->sellerOffersLock->tryLock($others) === false) {
            throw new PuzzleChangedMeanwhile();
        }
    }

    /**
     * All the merged puzzles in one call: the database does not know the moves of this merge before the flush.
     *
     * @param array<Puzzle> $puzzlesToMerge
     * @return array{
     *     sellSwapListItems: array{moved: list<string>, droppedAsDuplicate: list<string>},
     *     sellSwapListItemBoxPuzzles: array{moved: list<string>, givenUp: list<array{id: string, wholeId: string, puzzleId: string, position: int}>},
     *     soldSwappedItems: list<string>,
     *     soldSwappedItemBoxPuzzles: array{moved: list<string>, givenUp: list<array{id: string, wholeId: string, puzzleId: string, position: int}>},
     * } The part of the merge's inventory about offers and sales
     */
    public function moveOntoSurvivor(array $puzzlesToMerge, Puzzle $survivor): array
    {
        $merged = [];

        foreach ($puzzlesToMerge as $puzzle) {
            $merged[$puzzle->id->toString()] = count($merged);
        }

        [$listings, $listingPlaces] = $this->moveOffers($puzzlesToMerge, $merged, $survivor);
        [$sales, $salePlaces] = $this->moveSales($puzzlesToMerge, $merged, $survivor);

        return [
            'sellSwapListItems' => $listings,
            'sellSwapListItemBoxPuzzles' => $listingPlaces,
            'soldSwappedItems' => $sales,
            'soldSwappedItemBoxPuzzles' => $salePlaces,
        ];
    }

    /**
     * The places in offers the merge gave up, in every offer that is still there. Under their old ids, like
     * RevertPuzzleMergeRequestHandler::returnToBoxes().
     *
     * @param array<mixed> $places
     */
    public function returnToOffers(array $places, Puzzle $survivor, Puzzle $restored): int
    {
        $returned = 0;

        foreach ($places as $place) {
            $place = self::placeOf($place);

            if ($place === null) {
                continue;
            }

            try {
                $listing = $this->sellSwapListItemRepository->get($place['wholeId']);
            } catch (SellSwapListItemNotFound) {
                continue;
            }

            $this->listingBoxPuzzleRepository->save(new SellSwapListItemBoxPuzzle(
                Uuid::fromString($place['id']),
                $listing,
                $place['puzzleId'] === $restored->id->toString() ? $restored : $survivor,
                $place['position'],
            ));
            $returned++;
        }

        return $returned;
    }

    /**
     * The same for sales.
     *
     * @param array<mixed> $places
     */
    public function returnToSales(array $places, Puzzle $survivor, Puzzle $restored): int
    {
        $returned = 0;

        foreach ($places as $place) {
            $place = self::placeOf($place);

            if ($place === null) {
                continue;
            }

            try {
                $sale = $this->soldSwappedItemRepository->get($place['wholeId']);
            } catch (SoldSwappedItemNotFound) {
                continue;
            }

            $this->saleBoxPuzzleRepository->save(new SoldSwappedItemBoxPuzzle(
                Uuid::fromString($place['id']),
                $sale,
                $place['puzzleId'] === $restored->id->toString() ? $restored : $survivor,
                $place['position'],
            ));
            $returned++;
        }

        return $returned;
    }

    /**
     * @param array<Puzzle> $puzzlesToMerge
     * @param array<string, int> $merged ids of the merged puzzles, in their order
     * @return array{
     *     array{moved: list<string>, droppedAsDuplicate: list<string>},
     *     array{moved: list<string>, givenUp: list<array{id: string, wholeId: string, puzzleId: string, position: int}>},
     * }
     */
    private function moveOffers(array $puzzlesToMerge, array $merged, Puzzle $survivor): array
    {
        $puzzles = [$survivor, ...$puzzlesToMerge];
        $places = [];
        $byPlayer = [];

        foreach ($this->listingBoxPuzzleRepository->ofPuzzles($puzzles) as $place) {
            $places[$place->listing->id->toString()][] = $place;
            $byPlayer[$place->listing->player->id->toString()][$place->listing->id->toString()] = $place->listing;
        }

        foreach ($this->sellSwapListItemRepository->findOfPuzzles($puzzles) as $listing) {
            $byPlayer[$listing->player->id->toString()][$listing->id->toString()] = $listing;
        }

        $moved = [];
        $dropped = [];
        $boxPuzzles = ['moved' => [], 'givenUp' => []];

        foreach ($byPlayer as $listings) {
            $holdsMerged = static fn (SellSwapListItem $listing): bool => isset($merged[$listing->puzzle->id->toString()])
                || array_any($places[$listing->id->toString()] ?? [], static fn (SellSwapListItemBoxPuzzle $place): bool => isset($merged[$place->puzzle->id->toString()]));

            // Somebody who offers only the survivor has nothing to do with this merge
            if (array_any($listings, $holdsMerged) === false) {
                continue;
            }

            $inBox = false;
            $singles = [];

            foreach ($listings as $listingId => $listing) {
                if ($listing->isOfWholeBox() === false) {
                    $singles[] = $listing;

                    continue;
                }

                $inBox = true;

                if (isset($merged[$listing->puzzle->id->toString()])) {
                    $moved[] = $listingId;
                }

                [$movedPlaces, $givenUpPlaces] = self::joinPlaces($listing, $places[$listingId] ?? [], $merged, $survivor);

                foreach ($movedPlaces as $place) {
                    $boxPuzzles['moved'][] = $place->id->toString();
                }

                foreach ($givenUpPlaces as $place) {
                    $boxPuzzles['givenUp'][] = self::record($place, $listingId);
                    $this->listingBoxPuzzleRepository->delete($place);
                }
            }

            // The survivor's own offer stays before one of a merged puzzle, those in the merge's order
            usort($singles, static fn (SellSwapListItem $a, SellSwapListItem $b): int => ($merged[$a->puzzle->id->toString()] ?? -1) <=> ($merged[$b->puzzle->id->toString()] ?? -1));

            foreach ($singles as $index => $listing) {
                if ($inBox || $index > 0) {
                    $dropped[$listing->id->toString()] = $listing;
                } elseif (isset($merged[$listing->puzzle->id->toString()])) {
                    $listing->puzzleMergedInto($survivor);
                    $moved[] = $listing->id->toString();
                }
            }
        }

        if ($dropped !== []) {
            // Asks for the dropped offers close as unavailable - the buyer asks again for the one that stays
            $this->listingRequestCloser->listingsGoing($dropped);
            $this->listingPhotosGoing->listingsGoing($dropped);

            // The chats about them stay, about the survivor and no offer. Never moved to the offer that stays: it may be
            // another copy with another price, and the two may have a chat about that one already
            foreach ($this->conversationRepository->findAllByListItems($dropped) as $conversation) {
                $conversation->listingLeft();
            }

            foreach ($dropped as $listing) {
                $this->sellSwapListItemRepository->delete($listing);
            }
        }

        return [['moved' => $moved, 'droppedAsDuplicate' => array_keys($dropped)], $boxPuzzles];
    }

    /**
     * @param array<Puzzle> $puzzlesToMerge
     * @param array<string, int> $merged
     * @return array{
     *     list<string>,
     *     array{moved: list<string>, givenUp: list<array{id: string, wholeId: string, puzzleId: string, position: int}>},
     * }
     */
    private function moveSales(array $puzzlesToMerge, array $merged, Puzzle $survivor): array
    {
        $places = [];
        $sales = [];

        foreach ($this->saleBoxPuzzleRepository->ofPuzzles([$survivor, ...$puzzlesToMerge]) as $place) {
            $places[$place->sale->id->toString()][] = $place;

            if (isset($merged[$place->puzzle->id->toString()])) {
                $sales[$place->sale->id->toString()] = $place->sale;
            }
        }

        foreach ($this->soldSwappedItemRepository->findOfPuzzles($puzzlesToMerge) as $sale) {
            $sales[$sale->id->toString()] = $sale;
        }

        $moved = [];
        $boxPuzzles = ['moved' => [], 'givenUp' => []];

        foreach ($sales as $saleId => $sale) {
            if (isset($merged[$sale->puzzle->id->toString()])) {
                $moved[] = $saleId;
            }

            [$movedPlaces, $givenUpPlaces] = self::joinPlaces($sale, $places[$saleId] ?? [], $merged, $survivor);

            foreach ($movedPlaces as $place) {
                $boxPuzzles['moved'][] = $place->id->toString();
            }

            foreach ($givenUpPlaces as $place) {
                $boxPuzzles['givenUp'][] = self::record($place, $saleId);
                $this->saleBoxPuzzleRepository->delete($place);
            }
        }

        return [$moved, $boxPuzzles];
    }

    /**
     * The survivor once in the box: as its first puzzle, else in the survivor's own place, else in the merged one's. A
     * place is never changed into the survivor while another one of it is deleted - Doctrine writes updates first and the
     * pair is unique.
     *
     * @template T of SellSwapListItemBoxPuzzle|SoldSwappedItemBoxPuzzle
     * @param list<T> $places the places of the survivor and of merged puzzles
     * @param array<string, int> $merged
     * @return array{list<T>, list<T>} moved onto the survivor, given up
     */
    private static function joinPlaces(SellSwapListItem|SoldSwappedItem $whole, array $places, array $merged, Puzzle $survivor): array
    {
        $firstIsMerged = isset($merged[$whole->puzzle->id->toString()]);

        if ($firstIsMerged) {
            $whole->puzzleMergedInto($survivor);
        }

        if ($firstIsMerged || $whole->puzzle->id->equals($survivor->id)) {
            return [[], $places];
        }

        $kept = array_find($places, static fn (SellSwapListItemBoxPuzzle|SoldSwappedItemBoxPuzzle $place): bool => $place->puzzle->id->equals($survivor->id))
            ?? $places[0]
            ?? null;
        $moved = [];

        if ($kept !== null && isset($merged[$kept->puzzle->id->toString()])) {
            $kept->puzzleMergedInto($survivor);
            $moved[] = $kept;
        }

        return [$moved, array_values(array_filter($places, static fn (SellSwapListItemBoxPuzzle|SoldSwappedItemBoxPuzzle $place): bool => $place !== $kept))];
    }

    /**
     * @return array{id: string, wholeId: string, puzzleId: string, position: int}
     */
    private static function record(SellSwapListItemBoxPuzzle|SoldSwappedItemBoxPuzzle $place, string $wholeId): array
    {
        return [
            'id' => $place->id->toString(),
            'wholeId' => $wholeId,
            'puzzleId' => $place->puzzle->id->toString(),
            'position' => $place->position,
        ];
    }

    /**
     * @return null|array{id: string, wholeId: string, puzzleId: string, position: int}
     */
    private static function placeOf(mixed $place): null|array
    {
        if (is_array($place) === false) {
            return null;
        }

        $id = $place['id'] ?? null;
        $wholeId = $place['wholeId'] ?? null;
        $puzzleId = $place['puzzleId'] ?? null;
        $position = $place['position'] ?? null;

        if (is_string($id) === false || Uuid::isValid($id) === false || is_string($wholeId) === false || is_string($puzzleId) === false) {
            return null;
        }

        return ['id' => $id, 'wholeId' => $wholeId, 'puzzleId' => $puzzleId, 'position' => is_int($position) ? $position : 0];
    }
}
