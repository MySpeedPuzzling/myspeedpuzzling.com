<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use Doctrine\ORM\EntityManagerInterface;
use SpeedPuzzling\Web\Entity\Artist;
use SpeedPuzzling\Web\Entity\ArtistMaintainer;
use SpeedPuzzling\Web\Entity\Player;

readonly final class ArtistMaintainerRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function find(Artist $artist, Player $player): null|ArtistMaintainer
    {
        return $this->entityManager->getRepository(ArtistMaintainer::class)->findOneBy([
            'artist' => $artist,
            'player' => $player,
        ]);
    }

    /**
     * @return list<ArtistMaintainer>
     */
    public function ofArtist(Artist $artist): array
    {
        return $this->entityManager->getRepository(ArtistMaintainer::class)->findBy(['artist' => $artist]);
    }

    public function save(ArtistMaintainer $maintainer): void
    {
        $this->entityManager->persist($maintainer);
    }

    public function delete(ArtistMaintainer $maintainer): void
    {
        $this->entityManager->remove($maintainer);
    }
}
