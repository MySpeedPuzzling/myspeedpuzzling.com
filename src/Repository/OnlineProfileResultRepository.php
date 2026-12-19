<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\OnlineProfileResult;

readonly final class OnlineProfileResultRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * The link of an official entry of a round (RoundEntryRef::toString()) - null while nothing went to a profile
     */
    public function ofEntry(string $roundId, string $entryRef): null|OnlineProfileResult
    {
        if (!Uuid::isValid($roundId)) {
            return null;
        }

        /** @var null|OnlineProfileResult $link */
        $link = $this->entityManager->createQueryBuilder()
            ->select('link')
            ->from(OnlineProfileResult::class, 'link')
            ->where('link.round = :roundId')
            ->andWhere('link.entryRef = :entryRef')
            ->setParameter('roundId', $roundId)
            ->setParameter('entryRef', $entryRef)
            ->getQuery()
            ->getOneOrNullResult();

        return $link;
    }

    public function save(OnlineProfileResult $link): void
    {
        $this->entityManager->persist($link);
    }
}
