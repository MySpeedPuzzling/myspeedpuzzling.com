<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\MonthRecapCard;
use SpeedPuzzling\Web\Entity\Player;

readonly final class MonthRecapCardRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * Called under a lock per player (SerializedByLock): two answers at once never create two rows
     */
    public function getOrCreate(Player $player, DateTimeImmutable $month): MonthRecapCard
    {
        $month = $month->modify('first day of this month')->setTime(0, 0);
        $card = $this->entityManager->getRepository(MonthRecapCard::class)->findOneBy(['player' => $player, 'month' => $month]);

        if ($card === null) {
            $card = new MonthRecapCard(Uuid::uuid7(), $player, $month);
            $this->entityManager->persist($card);
        }

        return $card;
    }

    /**
     * @return list<MonthRecapCard>
     */
    public function ofPlayer(Player $player): array
    {
        return $this->entityManager->getRepository(MonthRecapCard::class)->findBy(['player' => $player]);
    }
}
