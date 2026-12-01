<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Query;

use Doctrine\ORM\EntityManagerInterface;
use SpeedPuzzling\Web\Entity\Artist;
use SpeedPuzzling\Web\Entity\Puzzle;
use SpeedPuzzling\Web\Query\GetArtists;
use SpeedPuzzling\Web\Query\GetPuzzleOverview;
use SpeedPuzzling\Web\Results\ArtistOption;
use SpeedPuzzling\Web\Tests\DataFixtures\ArtistFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The picker's options and the puzzle page's artists - a puzzle kept hidden never shows nor counts its artists.
 */
final class GetArtistsTest extends KernelTestCase
{
    private GetArtists $getArtists;
    private EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->getArtists = self::getContainer()->get(GetArtists::class);
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
    }

    public function testAnEmptyQueryAnswersTheMostCommonArtistsFirstThenByName(): void
    {
        $this->link(PuzzleFixture::PUZZLE_500_01, [ArtistFixture::ARTIST_MILO]);

        self::assertSame(
            [
                [ArtistFixture::ARTIST_MILO_NAME, 2],
                [ArtistFixture::ARTIST_CLARA_NAME, 1],
                [ArtistFixture::ARTIST_ONDREJ_NAME, 0],
            ],
            $this->namesAndCounts($this->getArtists->autocomplete('')),
        );
    }

    public function testTheQueryIsComparedFoldedAndAnywhereInTheName(): void
    {
        self::assertSame([[ArtistFixture::ARTIST_ONDREJ_NAME, 0]], $this->namesAndCounts($this->getArtists->autocomplete('  ONDREJ ')));
        self::assertSame([[ArtistFixture::ARTIST_MILO_NAME, 1]], $this->namesAndCounts($this->getArtists->autocomplete('inkw')));
        self::assertSame([], $this->getArtists->autocomplete('%'));
        self::assertSame([], $this->getArtists->autocomplete('_'));
    }

    public function testAHiddenPuzzleIsNeverCountedNorShown(): void
    {
        $this->link(PuzzleFixture::PUZZLE_HIDDEN_IMAGE, [ArtistFixture::ARTIST_ONDREJ, ArtistFixture::ARTIST_MILO]);

        // An artist only a secret puzzle has is not named at all; one with a visible puzzle too keeps its visible count
        self::assertSame([], $this->getArtists->autocomplete('paletka'));
        self::assertSame([[ArtistFixture::ARTIST_MILO_NAME, 1]], $this->namesAndCounts($this->getArtists->autocomplete('milo')));

        $forModerators = $this->getArtists->byId(ArtistFixture::ARTIST_ONDREJ);
        self::assertNotNull($forModerators);
        self::assertSame(0, $forModerators->puzzlesCount);
        self::assertSame(1, $forModerators->allPuzzlesCount);
        self::assertSame([], $this->getArtists->puzzlesForModerators(ArtistFixture::ARTIST_ONDREJ));

        $overview = self::getContainer()->get(GetPuzzleOverview::class)->byId(PuzzleFixture::PUZZLE_HIDDEN_IMAGE);
        self::assertTrue($overview->artists->isEmpty());
    }

    public function testThePuzzlePageHasTheArtistsInOrder(): void
    {
        $overview = self::getContainer()->get(GetPuzzleOverview::class)->byId(PuzzleFixture::PUZZLE_4000);

        self::assertSame([ArtistFixture::ARTIST_CLARA_NAME, ArtistFixture::ARTIST_MILO_NAME], $overview->artists->names());
        self::assertSame([ArtistFixture::ARTIST_CLARA, ArtistFixture::ARTIST_MILO], $overview->artists->ids());

        self::assertTrue(self::getContainer()->get(GetPuzzleOverview::class)->byId(PuzzleFixture::PUZZLE_500_01)->artists->isEmpty());
    }

    public function testNamesByIdsLeavesOutUnknownIds(): void
    {
        self::assertSame(
            [ArtistFixture::ARTIST_MILO => ArtistFixture::ARTIST_MILO_NAME],
            $this->getArtists->namesByIds([strtoupper(ArtistFixture::ARTIST_MILO), '018d0080-0000-0000-0000-0000000000ff', 'not-an-id']),
        );
    }

    /**
     * @param list<string> $artistIds
     */
    private function link(string $puzzleId, array $artistIds): void
    {
        $puzzle = $this->entityManager->find(Puzzle::class, $puzzleId);
        self::assertNotNull($puzzle);

        $puzzle->changeArtists(array_map(
            fn (string $artistId): Artist => $this->entityManager->find(Artist::class, $artistId) ?? throw new \LogicException(),
            $artistIds,
        ));
        $this->entityManager->flush();
    }

    /**
     * @param list<ArtistOption> $artists
     * @return list<array{string, int}>
     */
    private function namesAndCounts(array $artists): array
    {
        return array_map(static fn (ArtistOption $artist): array => [$artist->name, $artist->puzzlesCount], $artists);
    }
}
