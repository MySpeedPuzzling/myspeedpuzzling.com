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

    /**
     * The artist a folded name means - its main name, else one of its other names (docs/features/artists/
     * other-names.md). Keys are unique across artists by the moderators' checks, not by the database (a player's new
     * artist does not wait for the moderators' lock) - two hits never throw: the main name wins, then the oldest.
     */
    public function findByAnyNameKey(string $nameKey): null|Artist
    {
        if ($nameKey === '') {
            return null;
        }

        $byMainName = $this->findByNameKey($nameKey);

        if ($byMainName !== null) {
            return $byMainName;
        }

        /** @var list<Artist> $artists */
        $artists = $this->entityManager->createQueryBuilder()
            ->select('artist')
            ->from(Artist::class, 'artist')
            ->where('artist.otherNameKeys LIKE :line')
            ->setParameter('line', '%' . addcslashes("\n" . $nameKey . "\n", '%_\\') . '%')
            ->orderBy('artist.createdAt')
            ->addOrderBy('artist.id')
            ->setMaxResults(1)
            ->getQuery()
            ->getResult();

        return $artists[0] ?? null;
    }

    /**
     * Another artist than $except having any of the folded keys as a name (main or other) - a moderator's new name or
     * other name must not be someone else's.
     *
     * @param list<string> $nameKeys
     */
    public function findOtherHavingAnyNameKey(array $nameKeys, Artist $except): null|Artist
    {
        foreach ($nameKeys as $nameKey) {
            $artist = $this->findByNameKey($nameKey);

            if ($artist !== null && $artist !== $except) {
                return $artist;
            }

            if ($nameKey === '') {
                continue;
            }

            /** @var list<Artist> $artists */
            $artists = $this->entityManager->createQueryBuilder()
                ->select('artist')
                ->from(Artist::class, 'artist')
                ->where('artist.otherNameKeys LIKE :line')
                ->andWhere('artist.id != :except')
                ->setParameter('line', '%' . addcslashes("\n" . $nameKey . "\n", '%_\\') . '%')
                ->setParameter('except', $except->id->toString())
                ->orderBy('artist.createdAt')
                ->setMaxResults(1)
                ->getQuery()
                ->getResult();

            if (isset($artists[0])) {
                return $artists[0];
            }
        }

        return null;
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
