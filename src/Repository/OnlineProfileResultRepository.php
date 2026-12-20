<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\OnlineProfileResult;
use SpeedPuzzling\Web\Value\OnlineProfileResultStatus;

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

    /**
     * The entries of a round (RoundEntryRef::toString()) whose result stands on a profile - one statement for all of them
     *
     * @return list<string>
     */
    public function entryRefsOnProfiles(string $roundId): array
    {
        /** @var list<string> $refs */
        $refs = $this->entityManager->createQueryBuilder()
            ->select('link.entryRef')
            ->from(OnlineProfileResult::class, 'link')
            ->where('link.round = :roundId')
            ->andWhere('link.status IN (:standing)')
            ->setParameter('roundId', $roundId)
            ->setParameter('standing', array_values(array_filter(OnlineProfileResultStatus::cases(), static fn (OnlineProfileResultStatus $status): bool => $status->standsOnProfile())))
            ->getQuery()
            ->getSingleColumnResult();

        return $refs;
    }

    public function save(OnlineProfileResult $link): void
    {
        $this->entityManager->persist($link);
    }
}
