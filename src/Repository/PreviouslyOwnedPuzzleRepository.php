<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Entity\PreviouslyOwnedPuzzle;
use SpeedPuzzling\Web\Exceptions\PreviouslyOwnedPuzzleNotFound;

/**
 * Write side of "Previously owned" (docs/features/collections/home-collection/README.md "Selling and swapping"). The
 * entries hold the owner's own values: lookups a page could reach are bound to the owner.
 */
readonly final class PreviouslyOwnedPuzzleRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @throws PreviouslyOwnedPuzzleNotFound
     */
    public function get(string $previouslyOwnedPuzzleId): PreviouslyOwnedPuzzle
    {
        if (!Uuid::isValid($previouslyOwnedPuzzleId)) {
            throw new PreviouslyOwnedPuzzleNotFound();
        }

        return $this->entityManager->find(PreviouslyOwnedPuzzle::class, $previouslyOwnedPuzzleId)
            ?? throw new PreviouslyOwnedPuzzleNotFound();
    }

    /**
     * @throws PreviouslyOwnedPuzzleNotFound
     */
    public function getOwnedBy(string $previouslyOwnedPuzzleId, Player $player): PreviouslyOwnedPuzzle
    {
        $entry = $this->get($previouslyOwnedPuzzleId);

        if ($entry->player->id->equals($player->id) === false) {
            throw new PreviouslyOwnedPuzzleNotFound();
        }

        return $entry;
    }

    public function save(PreviouslyOwnedPuzzle $previouslyOwnedPuzzle): void
    {
        $this->entityManager->persist($previouslyOwnedPuzzle);
    }

    public function delete(PreviouslyOwnedPuzzle $previouslyOwnedPuzzle): void
    {
        $this->entityManager->remove($previouslyOwnedPuzzle);
    }
}
