<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Puzzle;
use SpeedPuzzling\Web\Entity\PuzzleBoxSeparation;
use SpeedPuzzling\Web\Entity\PuzzleBoxSeparationItem;

readonly final class PuzzleBoxSeparationRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function find(string $separationId): null|PuzzleBoxSeparation
    {
        return Uuid::isValid($separationId) ? $this->entityManager->find(PuzzleBoxSeparation::class, $separationId) : null;
    }

    public function save(PuzzleBoxSeparation $separation): void
    {
        $this->entityManager->persist($separation);
    }

    public function saveItem(PuzzleBoxSeparationItem $item): void
    {
        $this->entityManager->persist($item);
    }

    public function deleteItem(PuzzleBoxSeparationItem $item): void
    {
        $this->entityManager->remove($item);
    }

    /**
     * @param list<Puzzle> $puzzles
     * @return list<PuzzleBoxSeparationItem>
     */
    public function itemsOfPuzzles(array $puzzles): array
    {
        return $puzzles === [] ? [] : $this->entityManager->getRepository(PuzzleBoxSeparationItem::class)->findBy(['puzzle' => $puzzles]);
    }

    public function findItem(PuzzleBoxSeparation $separation, Puzzle $puzzle): null|PuzzleBoxSeparationItem
    {
        return $this->entityManager->getRepository(PuzzleBoxSeparationItem::class)->findOneBy(['separation' => $separation, 'puzzle' => $puzzle]);
    }
}
