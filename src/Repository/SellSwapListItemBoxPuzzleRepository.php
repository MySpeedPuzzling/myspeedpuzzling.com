<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use Doctrine\ORM\EntityManagerInterface;
use SpeedPuzzling\Web\Doctrine\AmongUuidsFunction;
use SpeedPuzzling\Web\Entity\Puzzle;
use SpeedPuzzling\Web\Entity\SellSwapListItem;
use SpeedPuzzling\Web\Entity\SellSwapListItemBoxPuzzle;

readonly final class SellSwapListItemBoxPuzzleRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * Every row any of the puzzles has in offers of a whole box, in the order of the boxes. A box's first puzzle has no
     * row: it is on the listing itself.
     *
     * @param array<Puzzle> $puzzles
     * @return list<SellSwapListItemBoxPuzzle>
     */
    public function ofPuzzles(array $puzzles): array
    {
        /** @var list<SellSwapListItemBoxPuzzle> $boxPuzzles */
        $boxPuzzles = $this->entityManager->createQueryBuilder()
            ->select('boxPuzzle', 'listing')
            ->from(SellSwapListItemBoxPuzzle::class, 'boxPuzzle')
            ->join('boxPuzzle.listing', 'listing')
            ->where('AMONG_UUIDS(IDENTITY(boxPuzzle.puzzle), :puzzleIds) = true')
            ->orderBy('boxPuzzle.position')
            ->addOrderBy('boxPuzzle.id')
            ->setParameter('puzzleIds', AmongUuidsFunction::listOf(array_map(static fn (Puzzle $puzzle): string => $puzzle->id->toString(), $puzzles)))
            ->getQuery()
            ->getResult();

        return $boxPuzzles;
    }

    /**
     * The other puzzles of these offers in the order of each box. Asks nothing when none of them is of a box.
     *
     * @param array<SellSwapListItem> $offers
     * @return array<string, non-empty-list<SellSwapListItemBoxPuzzle>> offer id => its places
     */
    public function ofOffers(array $offers): array
    {
        $boxes = array_values(array_filter($offers, static fn (SellSwapListItem $offer): bool => $offer->isOfWholeBox()));

        if ($boxes === []) {
            return [];
        }

        /** @var list<SellSwapListItemBoxPuzzle> $places */
        $places = $this->entityManager->createQueryBuilder()
            ->select('place', 'puzzle')
            ->from(SellSwapListItemBoxPuzzle::class, 'place')
            ->join('place.puzzle', 'puzzle')
            ->where('AMONG_UUIDS(IDENTITY(place.listing), :offers) = true')
            ->orderBy('place.position')
            ->addOrderBy('place.id')
            ->setParameter('offers', AmongUuidsFunction::listOf(array_map(static fn (SellSwapListItem $offer): string => $offer->id->toString(), $boxes)))
            ->getQuery()
            ->getResult();

        $byOffer = [];

        foreach ($places as $place) {
            $byOffer[$place->listing->id->toString()][] = $place;
        }

        return $byOffer;
    }

    /**
     * Every puzzle of an offer, the box's first one first
     *
     * @return non-empty-list<Puzzle>
     */
    public function puzzlesOf(SellSwapListItem $offer): array
    {
        return [
            $offer->puzzle,
            ...array_map(
                static fn (SellSwapListItemBoxPuzzle $place): Puzzle => $place->puzzle,
                $this->ofOffers([$offer])[$offer->id->toString()] ?? [],
            ),
        ];
    }

    public function save(SellSwapListItemBoxPuzzle $boxPuzzle): void
    {
        $this->entityManager->persist($boxPuzzle);
    }

    public function delete(SellSwapListItemBoxPuzzle $boxPuzzle): void
    {
        $this->entityManager->remove($boxPuzzle);
    }
}
