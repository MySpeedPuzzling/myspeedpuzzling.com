<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\PlayerYearRecap;
use SpeedPuzzling\Web\Exceptions\PlayerYearRecapNotFound;

/**
 * The write side of player_year_recap: the compute handler and the public page switch. The entity's `payload` holds raw
 * co-puzzler ids (blocked and private players unmasked) - only GetYearRecap reads it for display; never hand a loaded
 * recap's payload to a page, a share card, an export, the API or an e-mail.
 */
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
