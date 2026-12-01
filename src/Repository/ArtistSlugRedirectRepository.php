<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use Doctrine\ORM\EntityManagerInterface;
use SpeedPuzzling\Web\Entity\Artist;
use SpeedPuzzling\Web\Entity\ArtistSlugRedirect;

readonly final class ArtistSlugRedirectRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function save(ArtistSlugRedirect $redirect): void
    {
        $this->entityManager->persist($redirect);
    }

    public function find(string $slug): null|ArtistSlugRedirect
    {
        return $this->entityManager->find(ArtistSlugRedirect::class, $slug);
    }

    /**
     * An artist renamed back takes its old slug again - it is no redirect any more.
     */
    public function delete(ArtistSlugRedirect $redirect): void
    {
        $this->entityManager->remove($redirect);
    }

    /**
     * @return list<ArtistSlugRedirect>
     */
    public function findByArtist(Artist $artist): array
    {
        return array_values($this->entityManager->getRepository(ArtistSlugRedirect::class)->findBy(['artist' => $artist]));
    }
}
