<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use SpeedPuzzling\Web\Entity\RoundCard;

readonly final class RoundCardRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function findOfRound(string $roundId): null|RoundCard
    {
        return $this->entityManager->getRepository(RoundCard::class)->findOneBy(['round' => $roundId]);
    }

    /**
     * Rounds whose next look never came: its message was lost, or the switch was off then
     *
     * @return list<RoundCard>
     */
    public function findOverdue(DateTimeImmutable $before): array
    {
        /** @var list<RoundCard> */
        return $this->entityManager->createQuery('SELECT card FROM ' . RoundCard::class . ' card WHERE card.nextLookAt < :before ORDER BY card.nextLookAt')
            ->setParameter('before', $before)
            ->getResult();
    }

    public function save(RoundCard $card): void
    {
        $this->entityManager->persist($card);
    }
}
