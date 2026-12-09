<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\ResultComment;
use SpeedPuzzling\Web\Exceptions\ResultCommentNotFound;

readonly final class ResultCommentRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @throws ResultCommentNotFound
     */
    public function get(string $commentId): ResultComment
    {
        if (Uuid::isValid($commentId) === false) {
            throw new ResultCommentNotFound();
        }

        return $this->entityManager->find(ResultComment::class, $commentId) ?? throw new ResultCommentNotFound();
    }

    public function save(ResultComment $comment): void
    {
        $this->entityManager->persist($comment);
    }

    public function delete(ResultComment $comment): void
    {
        $this->entityManager->remove($comment);
    }
}
