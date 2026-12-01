<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Query;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Query\GetArtistPages;
use SpeedPuzzling\Web\Query\GetArtists;
use SpeedPuzzling\Web\Query\GetMarketplaceListings;
use SpeedPuzzling\Web\Query\GetPuzzleListInsights;
use SpeedPuzzling\Web\Query\SearchPuzzle;
use SpeedPuzzling\Web\Results\ArtistOption;
use SpeedPuzzling\Web\Results\MarketplaceListingItem;
use SpeedPuzzling\Web\Results\PuzzleOverview;
use SpeedPuzzling\Web\Tests\ChangesPuzzleRecords;
use SpeedPuzzling\Web\Tests\DataFixtures\ArtistFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\LinksPuzzleArtists;
use SpeedPuzzling\Web\Value\PiecesRange;
use SpeedPuzzling\Web\Value\PuzzleSearchCriteria;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Filtering and searching by artist (docs/features/artists/README.md "P5"): the semi-joins of the puzzle list and the
 * marketplace, the artist tier of the puzzle text search, the batch reads - and a secret puzzle (PUZZLE_HIDDEN_IMAGE,
 * its picture hidden until 2099) is never found through its artist, nor names one.
 */
final class ArtistFiltersTest extends KernelTestCase
{
    use ChangesPuzzleRecords;
    use LinksPuzzleArtists;

    private SearchPuzzle $searchPuzzle;
    private GetArtists $getArtists;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->searchPuzzle = self::getContainer()->get(SearchPuzzle::class);
        $this->getArtists = self::getContainer()->get(GetArtists::class);
    }

    public function testTheArtistFilterListsAndCountsOnlyTheArtistsPuzzles(): void
    {
        self::linkArtists(PuzzleFixture::PUZZLE_500_01, [ArtistFixture::ARTIST_MILO, ArtistFixture::ARTIST_CLARA]);

        self::assertSame([PuzzleFixture::PUZZLE_4000], $this->byArtist(ArtistFixture::ARTIST_CLARA, search: 'Puzzle 16'));
        self::assertEqualsCanonicalizing(
            [PuzzleFixture::PUZZLE_4000, PuzzleFixture::PUZZLE_500_01],
            $this->byArtist(ArtistFixture::ARTIST_MILO),
        );
        self::assertSame(2, $this->countByArtist(ArtistFixture::ARTIST_MILO));
        // Upper case is the same artist; a puzzle has an artist once - never a row twice
        self::assertSame(2, $this->countByArtist(strtoupper(ArtistFixture::ARTIST_CLARA)));

        // With the other filters: the 500-piece one (PUZZLE_500_01) only
        self::assertSame([PuzzleFixture::PUZZLE_500_01], $this->byArtist(ArtistFixture::ARTIST_MILO, pieces: PiecesRange::between(500, 500)));

        // An artist without puzzles, an unknown one and no UUID at all find nothing
        self::assertSame([], $this->byArtist(ArtistFixture::ARTIST_ONDREJ));
        self::assertSame(0, $this->countByArtist('018d0080-0000-0000-0000-0000000000ff'));
        self::assertSame(0, $this->countByArtist('not-a-uuid'));
    }

    public function testASecretPuzzleIsNeverFoundThroughItsArtist(): void
    {
        self::linkArtists(PuzzleFixture::PUZZLE_HIDDEN_IMAGE, [ArtistFixture::ARTIST_ONDREJ, ArtistFixture::ARTIST_MILO]);

        self::assertSame([], $this->byArtist(ArtistFixture::ARTIST_ONDREJ));
        self::assertSame(0, $this->countByArtist(ArtistFixture::ARTIST_ONDREJ));
        self::assertSame([PuzzleFixture::PUZZLE_4000], $this->byArtist(ArtistFixture::ARTIST_MILO));

        // Nor by its artist's name - though the list itself shows the puzzle (only its picture is hidden)
        self::assertSame([], $this->search('paletka'));
        self::assertNotSame([], $this->search('Puzzle', limit: 100));

        // The filter's options never name an artist only secret puzzles have, nor the batch read the secret puzzle's
        self::assertSame([], $this->getArtists->forFilter('paletka'));
        self::assertNull($this->getArtists->forFilterLabel(ArtistFixture::ARTIST_ONDREJ));
        self::assertSame([], $this->getArtists->ofPuzzles([PuzzleFixture::PUZZLE_HIDDEN_IMAGE]));
        self::assertTrue(self::getContainer()->get(GetPuzzleListInsights::class)->forPuzzles([PuzzleFixture::PUZZLE_HIDDEN_IMAGE], false)[PuzzleFixture::PUZZLE_HIDDEN_IMAGE]->artists->isEmpty());
    }

    public function testAnArtistsNameFindsTheirPuzzlesInTheLowestTier(): void
    {
        // PUZZLE_9000 has the word in its own name, PUZZLE_4000 only through its artist Milo Inkwell
        self::renamePuzzle(PuzzleFixture::PUZZLE_9000, 'Inkwell Lighthouse');

        self::assertSame([PuzzleFixture::PUZZLE_9000, PuzzleFixture::PUZZLE_4000], $this->search('inkwell'));
        self::assertSame([PuzzleFixture::PUZZLE_9000, PuzzleFixture::PUZZLE_4000], $this->search('INKWÉLL'));
        self::assertSame(2, $this->searchPuzzle->countByUserInput(null, 'inkwell', PiecesRange::any(), null));

        // A part of the name, folded; two of the artists' names never join up
        self::assertSame([PuzzleFixture::PUZZLE_4000], $this->search('brushw'));
        self::assertSame([], $this->search('brushwood inkwell'));

        // From 3 characters on: "mi" alone never searches the artists
        self::assertNotContains(PuzzleFixture::PUZZLE_4000, $this->search('mi', limit: 100));
        self::assertContains(PuzzleFixture::PUZZLE_4000, $this->search('mil', limit: 100));
    }

    public function testTheMarketplaceFiltersAndSearchesByArtist(): void
    {
        /** @var GetMarketplaceListings $listings */
        $listings = self::getContainer()->get(GetMarketplaceListings::class);
        self::linkArtists(PuzzleFixture::PUZZLE_500_01, [ArtistFixture::ARTIST_CLARA]);

        $all = $listings->search(puzzleId: PuzzleFixture::PUZZLE_500_01, limit: 100);
        self::assertNotSame([], $all, 'Premise: PUZZLE_500_01 is listed');

        $byClara = $listings->search(artistId: ArtistFixture::ARTIST_CLARA, limit: 100);
        self::assertSame(self::listingIds($all), self::listingIds($byClara));
        self::assertSame(count($all), $listings->countParts(artistId: ArtistFixture::ARTIST_CLARA)->total);
        self::assertSame([], $listings->search(artistId: ArtistFixture::ARTIST_ONDREJ));
        self::assertSame(0, $listings->count(artistId: 'nonsense'));

        // The text search finds them by the artist's name too
        self::assertSame(self::listingIds($all), self::listingIds($listings->search(searchTerm: 'brushwood', limit: 100)));

        // The options: artists of listed puzzles with the number of listings
        $options = $listings->getArtistsWithActiveListings();
        self::assertSame([['artist_id' => ArtistFixture::ARTIST_CLARA, 'artist_name' => ArtistFixture::ARTIST_CLARA_NAME, 'listing_count' => count($all)]], $options);

        // A secret puzzle's artist is no option and finds nothing
        self::linkArtists(PuzzleFixture::PUZZLE_500_01, []);
        self::linkArtists(PuzzleFixture::PUZZLE_HIDDEN_IMAGE, [ArtistFixture::ARTIST_CLARA]);
        self::assertSame([], $listings->getArtistsWithActiveListings());
    }

    public function testTheFilterOptionsAndTheBatchRead(): void
    {
        self::linkArtists(PuzzleFixture::PUZZLE_500_01, [ArtistFixture::ARTIST_MILO]);

        // Only artists with a puzzle that is not secret, most puzzles first - Ondřej has none
        self::assertSame(
            [[ArtistFixture::ARTIST_MILO_NAME, 2], [ArtistFixture::ARTIST_CLARA_NAME, 1]],
            array_map(static fn (ArtistOption $artist): array => [$artist->name, $artist->puzzlesCount], $this->getArtists->forFilter('')),
        );
        self::assertSame(ArtistFixture::ARTIST_CLARA_NAME, $this->getArtists->forFilterLabel(strtoupper(ArtistFixture::ARTIST_CLARA))?->name);
        self::assertNull($this->getArtists->forFilterLabel(ArtistFixture::ARTIST_ONDREJ));
        self::assertNull($this->getArtists->forFilterLabel('nonsense'));

        // One statement for many puzzles, each list in order; none for a puzzle without artists
        $artists = $this->getArtists->ofPuzzles([PuzzleFixture::PUZZLE_4000, strtoupper(PuzzleFixture::PUZZLE_500_01), PuzzleFixture::PUZZLE_9000, 'nonsense']);
        self::assertSame([ArtistFixture::ARTIST_CLARA_NAME, ArtistFixture::ARTIST_MILO_NAME], $artists[PuzzleFixture::PUZZLE_4000]->names());
        self::assertSame([ArtistFixture::ARTIST_MILO], $artists[PuzzleFixture::PUZZLE_500_01]->ids());
        self::assertArrayNotHasKey(PuzzleFixture::PUZZLE_9000, $artists);

        // The puzzle lists' batch carries them too (collections, wishlist, sell/swap…)
        $insights = self::getContainer()->get(GetPuzzleListInsights::class)->forPuzzles([PuzzleFixture::PUZZLE_4000, PuzzleFixture::PUZZLE_9000], false);
        self::assertSame([ArtistFixture::ARTIST_CLARA_NAME, ArtistFixture::ARTIST_MILO_NAME], $insights[PuzzleFixture::PUZZLE_4000]->artists->names());
        self::assertSame("clara brushwood\nmilo inkwell\n", $insights[PuzzleFixture::PUZZLE_4000]->artists->searchLines());
        self::assertTrue($insights[PuzzleFixture::PUZZLE_9000]->artists->isEmpty());
    }

    public function testTheArtistListIsListedOnlyWithAnArtist(): void
    {
        $pages = self::getContainer()->get(GetArtistPages::class);
        self::assertTrue($pages->anyListed());

        // PUZZLE_4000 is the only puzzle with artists - kept secret, nobody is listed
        self::getContainer()->get(Connection::class)->executeStatement(
            "UPDATE puzzle SET hide_until = '2099-12-31' WHERE id = :id",
            ['id' => PuzzleFixture::PUZZLE_4000],
        );
        self::assertFalse($pages->anyListed());
    }

    public function testTheCriteriaCarryTheArtist(): void
    {
        $criteria = PuzzleSearchCriteria::fromUserInput(null, null, null, null, [], null, false, artistId: strtoupper(ArtistFixture::ARTIST_CLARA));
        self::assertSame(ArtistFixture::ARTIST_CLARA, $criteria->artistId);
        self::assertFalse($criteria->isDefault());
        self::assertSame(['artist' => ArtistFixture::ARTIST_CLARA], $criteria->toQueryParameters());

        self::assertNull(PuzzleSearchCriteria::fromUserInput(null, null, null, null, [], null, false, artistId: 'nonsense')->artistId);
        self::assertTrue(PuzzleSearchCriteria::fromUserInput(null, null, null, null, [], null, false, artistId: '')->isDefault());
    }

    /**
     * @return list<string>
     */
    private function byArtist(string $artistId, null|string $search = null, null|PiecesRange $pieces = null): array
    {
        return array_map(
            static fn (PuzzleOverview $puzzle): string => $puzzle->puzzleId,
            $this->searchPuzzle->byUserInput(null, $search, $pieces ?? PiecesRange::any(), null, limit: 100, artistId: $artistId),
        );
    }

    private function countByArtist(string $artistId): int
    {
        return $this->searchPuzzle->countByUserInput(null, null, PiecesRange::any(), null, artistId: $artistId);
    }

    /**
     * @return list<string>
     */
    private function search(string $search, int $limit = 20): array
    {
        return array_map(
            static fn (PuzzleOverview $puzzle): string => $puzzle->puzzleId,
            $this->searchPuzzle->byUserInput(null, $search, PiecesRange::any(), null, PuzzleSearchCriteria::BEST_MATCH, limit: $limit),
        );
    }

    /**
     * @param array<MarketplaceListingItem> $items
     *
     * @return list<string>
     */
    private static function listingIds(array $items): array
    {
        $ids = array_map(static fn (MarketplaceListingItem $item): string => $item->itemId, $items);
        sort($ids);

        return $ids;
    }
}
