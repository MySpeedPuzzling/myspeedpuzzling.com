<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use Doctrine\ORM\EntityManagerInterface;
use SpeedPuzzling\Web\Entity\YearRecapCommunity;

readonly final class YearRecapCommunityRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function findForYear(int $year): null|YearRecapCommunity
    {
        $community = $this->entityManager->getRepository(YearRecapCommunity::class)->findOneBy(['year' => $year]);

        return $community instanceof YearRecapCommunity ? $community : null;
    }

    public function save(YearRecapCommunity $community): void
    {
        $this->entityManager->persist($community);
    }
}
