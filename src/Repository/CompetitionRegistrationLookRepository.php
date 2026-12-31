<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use Doctrine\ORM\EntityManagerInterface;
use SpeedPuzzling\Web\Entity\Competition;
use SpeedPuzzling\Web\Entity\CompetitionRegistrationLook;
use SpeedPuzzling\Web\Entity\Player;

readonly final class CompetitionRegistrationLookRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function findOf(Competition $competition, Player $player): null|CompetitionRegistrationLook
    {
        return $this->entityManager->getRepository(CompetitionRegistrationLook::class)->findOneBy(['competition' => $competition, 'player' => $player]);
    }

    public function save(CompetitionRegistrationLook $look): void
    {
        $this->entityManager->persist($look);
    }
}
