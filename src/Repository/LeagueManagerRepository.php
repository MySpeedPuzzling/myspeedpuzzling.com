<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use Doctrine\ORM\EntityManagerInterface;
use SpeedPuzzling\Web\Entity\League;
use SpeedPuzzling\Web\Entity\LeagueManager;
use SpeedPuzzling\Web\Entity\Player;

readonly final class LeagueManagerRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function save(LeagueManager $manager): void
    {
        $this->entityManager->persist($manager);
    }

    public function delete(LeagueManager $manager): void
    {
        $this->entityManager->remove($manager);
    }

    public function findOne(League $league, Player $player): null|LeagueManager
    {
        return $this->entityManager->getRepository(LeagueManager::class)->findOneBy([
            'league' => $league,
            'player' => $player,
        ]);
    }

    public function countOf(League $league): int
    {
        return $this->entityManager->getRepository(LeagueManager::class)->count(['league' => $league]);
    }
}
