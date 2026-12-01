<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Artist;
use SpeedPuzzling\Web\Entity\Puzzle;
use SpeedPuzzling\Web\Entity\PuzzleArtist;
use SpeedPuzzling\Web\Exceptions\ArtistNotFound;

readonly final class ArtistRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @throws ArtistNotFound
     */
    public function get(string $artistId): Artist
    {
        if (Uuid::isValid($artistId) === false) {
            throw new ArtistNotFound();
        }

        return $this->entityManager->find(Artist::class, Uuid::fromString($artistId)) ?? throw new ArtistNotFound();
    }

    /**
     * The artist of a folded name (ArtistResolver::nameKey()) - unique.
     */
    public function findByNameKey(string $nameKey): null|Artist
    {
        return $this->entityManager->getRepository(Artist::class)->findOneBy(['nameKey' => $nameKey]);
    }

    public function slugExists(string $slug): bool
    {
        return $this->entityManager->getRepository(Artist::class)->findOneBy(['slug' => $slug]) !== null;
    }

    /**
     * Every puzzle that has the artist - a merge changes their artists through Puzzle::changeArtists().
     *
     * @return list<Puzzle>
     */
    public function puzzlesOf(Artist $artist): array
    {
        /** @var list<Puzzle> $puzzles */
        $puzzles = $this->entityManager->createQueryBuilder()
            ->select('puzzle')
            ->from(Puzzle::class, 'puzzle')
            ->innerJoin(PuzzleArtist::class, 'puzzle_artist', 'WITH', 'puzzle_artist.puzzle = puzzle')
            ->where('puzzle_artist.artist = :artist')
            ->setParameter('artist', $artist->id->toString())
            ->orderBy('puzzle.id')
            ->getQuery()
            ->getResult();

        return $puzzles;
    }

    public function save(Artist $artist): void
    {
        $this->entityManager->persist($artist);
    }

    public function delete(Artist $artist): void
    {
        $this->entityManager->remove($artist);
    }
}
