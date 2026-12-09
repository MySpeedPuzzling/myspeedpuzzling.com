<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use Doctrine\ORM\EntityManagerInterface;
use SpeedPuzzling\Web\Entity\ResultReaction;
use SpeedPuzzling\Web\Value\ReactionKind;

readonly final class ResultReactionRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function find(string $solvingTimeId, string $playerId, ReactionKind $kind): null|ResultReaction
    {
        return $this->entityManager->getRepository(ResultReaction::class)->findOneBy([
            'solvingTime' => $solvingTimeId,
            'player' => $playerId,
            'kind' => $kind,
        ]);
    }

    public function save(ResultReaction $reaction): void
    {
        $this->entityManager->persist($reaction);
    }

    public function delete(ResultReaction $reaction): void
    {
        $this->entityManager->remove($reaction);
    }
}
