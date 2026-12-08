<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\PlayerYearRecap;
use SpeedPuzzling\Web\Exceptions\PlayerYearRecapNotFound;

readonly final class PlayerYearRecapRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @throws PlayerYearRecapNotFound
     */
    public function getFor(string $playerId, int $year): PlayerYearRecap
    {
        return $this->findFor($playerId, $year) ?? throw new PlayerYearRecapNotFound();
    }

    public function findFor(string $playerId, int $year): null|PlayerYearRecap
    {
        if (Uuid::isValid($playerId) === false) {
            return null;
        }

        $recap = $this->entityManager->getRepository(PlayerYearRecap::class)->findOneBy([
            'player' => strtolower($playerId),
            'year' => $year,
        ]);

        return $recap instanceof PlayerYearRecap ? $recap : null;
    }

    public function save(PlayerYearRecap $recap): void
    {
        $this->entityManager->persist($recap);
    }
}
