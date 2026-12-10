<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\PuzzleQuestionAsk;

readonly final class PuzzleQuestionAskRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function find(string $questionId, string $playerId): null|PuzzleQuestionAsk
    {
        if (Uuid::isValid($questionId) === false) {
            return null;
        }

        return $this->entityManager->find(PuzzleQuestionAsk::class, ['question' => $questionId, 'player' => $playerId]);
    }
}
