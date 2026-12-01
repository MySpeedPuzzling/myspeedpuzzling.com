<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use Doctrine\ORM\EntityManagerInterface;
use SpeedPuzzling\Web\Entity\Artist;
use SpeedPuzzling\Web\Entity\Puzzle;

/**
 * Gives a fixture puzzle its artists the way the app does (Puzzle::changeArtists()) - ArtistFixture links only
 * PUZZLE_4000 (Clara Brushwood, Milo Inkwell).
 */
trait LinksPuzzleArtists
{
    /**
     * @param list<string> $artistIds in order
     */
    protected static function linkArtists(string $puzzleId, array $artistIds): void
    {
        /** @var EntityManagerInterface $entityManager */
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $puzzle = $entityManager->find(Puzzle::class, $puzzleId);
        self::assertNotNull($puzzle);

        $puzzle->changeArtists(array_map(
            static fn (string $artistId): Artist => $entityManager->find(Artist::class, $artistId) ?? throw new \LogicException('No artist ' . $artistId),
            $artistIds,
        ));
        $entityManager->flush();
        $entityManager->clear();
    }
}
