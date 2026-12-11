<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use Doctrine\ORM\EntityManagerInterface;
use SpeedPuzzling\Web\Entity\PuzzleQaHelpful;

readonly final class PuzzleQaHelpfulRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function find(string $entryId, string $playerId): null|PuzzleQaHelpful
    {
        return $this->entityManager->find(PuzzleQaHelpful::class, ['entry' => $entryId, 'player' => $playerId]);
    }

    public function save(PuzzleQaHelpful $helpful): void
    {
        $this->entityManager->persist($helpful);
    }

    public function delete(PuzzleQaHelpful $helpful): void
    {
        $this->entityManager->remove($helpful);
    }
}
