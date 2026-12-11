<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Entity\PuzzleSolvingTime;
use SpeedPuzzling\Web\Entity\ResultCommentRead;

readonly final class ResultCommentReadRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function find(string $playerId, string $solvingTimeId): null|ResultCommentRead
    {
        return $this->entityManager->getRepository(ResultCommentRead::class)->findOneBy([
            'player' => $playerId,
            'solvingTime' => $solvingTimeId,
        ]);
    }

    /**
     * The player's read mark of the result moved to `$moment` (forward only) - a new row the first time. Callers are
     * serialized per result (the `result-social:` lock of AddResultComment / MarkResultCommentsRead), so two of them
     * never both insert.
     */
    public function readUpTo(Player $player, PuzzleSolvingTime $solvingTime, DateTimeImmutable $moment): void
    {
        $mark = $this->find($player->id->toString(), $solvingTime->id->toString());

        if ($mark !== null) {
            $mark->readUpTo($moment);

            return;
        }

        $this->entityManager->persist(new ResultCommentRead(
            id: Uuid::uuid7(),
            player: $player,
            solvingTime: $solvingTime,
            readAt: $moment,
        ));
    }
}
