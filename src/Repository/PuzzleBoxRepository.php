<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Puzzle;
use SpeedPuzzling\Web\Entity\PuzzleBox;
use SpeedPuzzling\Web\Entity\PuzzleBoxItem;
use SpeedPuzzling\Web\Exceptions\PuzzleBoxNotFound;

readonly final class PuzzleBoxRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @throws PuzzleBoxNotFound
     */
    public function get(string $boxId): PuzzleBox
    {
        return $this->find($boxId) ?? throw new PuzzleBoxNotFound();
    }

    public function find(string $boxId): null|PuzzleBox
    {
        return Uuid::isValid($boxId) ? $this->entityManager->find(PuzzleBox::class, $boxId) : null;
    }

    /**
     * @return list<PuzzleBox>
     */
    public function all(): array
    {
        return $this->entityManager->getRepository(PuzzleBox::class)->findBy([], ['id' => 'ASC']);
    }

    /**
     * What another transaction committed while this one waited for the puzzles' locks.
     */
    public function refresh(PuzzleBox $box): void
    {
        $this->entityManager->refresh($box);
    }

    public function save(PuzzleBox $box): void
    {
        $this->entityManager->persist($box);
    }

    /**
     * Its places go with it (ON DELETE CASCADE), the puzzles stay.
     */
    public function delete(PuzzleBox $box): void
    {
        $this->entityManager->remove($box);
    }

    public function saveItem(PuzzleBoxItem $item): void
    {
        $this->entityManager->persist($item);
    }

    public function deleteItem(PuzzleBoxItem $item): void
    {
        $this->entityManager->remove($item);
    }

    /**
     * @return list<PuzzleBoxItem> In the order of the box
     */
    public function itemsOf(PuzzleBox $box): array
    {
        return $this->entityManager->getRepository(PuzzleBoxItem::class)->findBy(['puzzleBox' => $box], ['position' => 'ASC', 'id' => 'ASC']);
    }

    /**
     * @return list<string> Read without loading the places, so they can be loaded once the puzzles are locked
     */
    public function puzzleIdsOf(PuzzleBox $box): array
    {
        /** @var list<string> $ids */
        $ids = $this->entityManager
            ->createQuery('SELECT puzzle.id FROM ' . PuzzleBoxItem::class . ' item JOIN item.puzzle puzzle WHERE item.puzzleBox = :box')
            ->setParameter('box', $box)
            ->getSingleColumnResult();

        return $ids;
    }

    /**
     * Every place any of the puzzles has in any box.
     *
     * @param list<Puzzle> $puzzles
     * @return list<PuzzleBoxItem>
     */
    public function itemsOfPuzzles(array $puzzles): array
    {
        return $puzzles === [] ? [] : $this->entityManager->getRepository(PuzzleBoxItem::class)->findBy(['puzzle' => $puzzles]);
    }

    public function findItem(PuzzleBox $box, Puzzle $puzzle): null|PuzzleBoxItem
    {
        return $this->entityManager->getRepository(PuzzleBoxItem::class)->findOneBy(['puzzleBox' => $box, 'puzzle' => $puzzle]);
    }
}
