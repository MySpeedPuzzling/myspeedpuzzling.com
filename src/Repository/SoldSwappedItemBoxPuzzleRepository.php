<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use Doctrine\ORM\EntityManagerInterface;
use SpeedPuzzling\Web\Doctrine\AmongUuidsFunction;
use SpeedPuzzling\Web\Entity\SoldSwappedItemBoxPuzzle;
use SpeedPuzzling\Web\Entity\Puzzle;

readonly final class SoldSwappedItemBoxPuzzleRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * Every row any of the puzzles has in sales of a whole box, in the order of the boxes. A box's first puzzle has no
     * row: it is on the sale itself.
     *
     * @param array<Puzzle> $puzzles
     * @return list<SoldSwappedItemBoxPuzzle>
     */
    public function ofPuzzles(array $puzzles): array
    {
        /** @var list<SoldSwappedItemBoxPuzzle> $boxPuzzles */
        $boxPuzzles = $this->entityManager->createQueryBuilder()
            ->select('boxPuzzle', 'sale')
            ->from(SoldSwappedItemBoxPuzzle::class, 'boxPuzzle')
            ->join('boxPuzzle.sale', 'sale')
            ->where('AMONG_UUIDS(IDENTITY(boxPuzzle.puzzle), :puzzleIds) = true')
            ->orderBy('boxPuzzle.position')
            ->addOrderBy('boxPuzzle.id')
            ->setParameter('puzzleIds', AmongUuidsFunction::listOf(array_map(static fn (Puzzle $puzzle): string => $puzzle->id->toString(), $puzzles)))
            ->getQuery()
            ->getResult();

        return $boxPuzzles;
    }

    public function save(SoldSwappedItemBoxPuzzle $boxPuzzle): void
    {
        $this->entityManager->persist($boxPuzzle);
    }

    public function delete(SoldSwappedItemBoxPuzzle $boxPuzzle): void
    {
        $this->entityManager->remove($boxPuzzle);
    }
}
