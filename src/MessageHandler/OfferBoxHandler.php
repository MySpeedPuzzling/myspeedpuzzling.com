<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Puzzle;
use SpeedPuzzling\Web\Entity\SellSwapListItem;
use SpeedPuzzling\Web\Entity\SellSwapListItemBoxPuzzle;
use SpeedPuzzling\Web\Exceptions\CompetitionNotFound;
use SpeedPuzzling\Web\Exceptions\MarketplaceBanned;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Exceptions\PuzzleBoxNotFound;
use SpeedPuzzling\Web\Exceptions\PuzzleIsOfferedInBox;
use SpeedPuzzling\Web\Exceptions\PuzzleIsReserved;
use SpeedPuzzling\Web\Exceptions\SellSwapListItemNotFound;
use SpeedPuzzling\Web\Message\OfferBox;
use SpeedPuzzling\Web\Query\GetPuzzleBoxes;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\PuzzleBoxRepository;
use SpeedPuzzling\Web\Repository\PuzzleRepository;
use SpeedPuzzling\Web\Repository\SellSwapListItemBoxPuzzleRepository;
use SpeedPuzzling\Web\Repository\SellSwapListItemRepository;
use SpeedPuzzling\Web\Services\ListingEventLinks;
use SpeedPuzzling\Web\Services\SellSwap\OffersLeaveList;
use SpeedPuzzling\Web\Services\SellSwap\SellerOffersLock;
use SpeedPuzzling\Web\Value\OffersOfPuzzles;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * The offer holds what the page of the box shows (GetPuzzleBoxes) - nothing else is looked at. A puzzle that is secret,
 * or whose picture is, is therefore exactly like one the catalogue does not know yet: the same answer, the same refusals
 * and the same statements, for its organisers and moderators too. Three known puzzles of four are an offer of a "box of 4".
 *
 * The box replaces the offers of its single puzzles. They go like with "Remove", unless one is reserved: then the box is
 * refused, and so it is when a puzzle is in another box offered already.
 */
#[AsMessageHandler]
readonly final class OfferBoxHandler
{
    public function __construct(
        private SellerOffersLock $sellerOffersLock,
        private PlayerRepository $playerRepository,
        private PuzzleRepository $puzzleRepository,
        private PuzzleBoxRepository $puzzleBoxRepository,
        private GetPuzzleBoxes $getPuzzleBoxes,
        private SellSwapListItemRepository $sellSwapListItemRepository,
        private SellSwapListItemBoxPuzzleRepository $listingBoxPuzzleRepository,
        private OffersLeaveList $offersLeaveList,
        private ListingEventLinks $listingEventLinks,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws PlayerNotFound
     * @throws PuzzleBoxNotFound
     * @throws MarketplaceBanned
     * @throws PuzzleIsOfferedInBox
     * @throws PuzzleIsReserved
     * @throws SellSwapListItemNotFound the id is somebody else's offer
     * @throws CompetitionNotFound
     */
    public function __invoke(OfferBox $message): void
    {
        $this->sellerOffersLock->lock([$message->playerId]);

        $player = $this->playerRepository->get($message->playerId);

        if ($player->marketplaceBanned) {
            throw new MarketplaceBanned();
        }

        $offeredBy = $this->sellSwapListItemRepository->sellerIdOf($message->listingId->toString());

        // Sent twice: the offer is there already
        if ($offeredBy === $player->id->toString()) {
            return;
        }

        if ($offeredBy !== null) {
            throw new SellSwapListItemNotFound();
        }

        $box = $this->puzzleBoxRepository->get($message->puzzleBoxId);
        // A merge or a change of the box is over before we look inside, and none begins until the offer is saved
        $this->sellerOffersLock->holdPuzzlesOfBox($box->id->toString());

        $puzzleIds = $this->getPuzzleBoxes->byId($box->id->toString())?->puzzleIds() ?? throw new PuzzleBoxNotFound();

        // Nothing but the box as one picture is known
        if ($puzzleIds === []) {
            throw new PuzzleBoxNotFound();
        }

        $this->puzzleBoxRepository->refresh($box);
        $offers = $this->sellSwapListItemRepository->findByPlayerAndPuzzles($player, $puzzleIds);
        $this->assertNothingPromised($offers);

        $this->offersLeaveList->remove($offers->chosen());

        $puzzles = $this->puzzlesInOrder($puzzleIds);
        $offer = new SellSwapListItem(
            id: $message->listingId,
            player: $player,
            puzzle: $puzzles[0],
            listingType: $message->listingType,
            price: $message->price,
            condition: $message->condition,
            comment: $message->comment,
            addedAt: $this->clock->now(),
            publishedOnMarketplace: $message->publishedOnMarketplace,
            puzzleBox: $box,
        );
        $this->sellSwapListItemRepository->save($offer);

        // The first puzzle is on the offer itself and never among the others
        foreach (array_slice($puzzles, 1) as $index => $puzzle) {
            $this->listingBoxPuzzleRepository->save(new SellSwapListItemBoxPuzzle(Uuid::uuid7(), $offer, $puzzle, $index + 2));
        }

        if ($message->eventIds !== null) {
            $this->listingEventLinks->syncWithListingForm($offer, $message->eventIds);
        }
    }

    /**
     * Before anything changes: OffersLeaveList flushes.
     *
     * @throws PuzzleIsOfferedInBox
     * @throws PuzzleIsReserved
     */
    private function assertNothingPromised(OffersOfPuzzles $offers): void
    {
        foreach ($offers->all as $one) {
            if ($one->offer->isOfWholeBox()) {
                throw PuzzleIsOfferedInBox::by($one->puzzle, $one->offer);
            }

            if ($one->offer->reserved) {
                throw PuzzleIsReserved::by($one->puzzle, $one->offer);
            }
        }
    }

    /**
     * @param non-empty-list<string> $puzzleIds
     * @return non-empty-list<Puzzle>
     */
    private function puzzlesInOrder(array $puzzleIds): array
    {
        $puzzles = $this->puzzleRepository->findByIds($puzzleIds);

        return array_map(static fn (string $puzzleId): Puzzle => $puzzles[$puzzleId] ?? throw new PuzzleBoxNotFound(), $puzzleIds);
    }
}
