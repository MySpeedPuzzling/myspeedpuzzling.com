<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Query;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use SpeedPuzzling\Web\Entity\Artist;
use SpeedPuzzling\Web\Entity\ArtistSlugRedirect;
use SpeedPuzzling\Web\Entity\Puzzle;
use SpeedPuzzling\Web\Exceptions\ArtistNotFound;
use SpeedPuzzling\Web\Query\GetArtistPages;
use SpeedPuzzling\Web\Results\ArtistDirectoryEntry;
use SpeedPuzzling\Web\Results\ArtistPageStats;
use SpeedPuzzling\Web\Results\PuzzleOverview;
use SpeedPuzzling\Web\Tests\DataFixtures\ArtistFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\PiecesRange;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The public artist pages (docs/features/artists/README.md "P4"): a puzzle kept secret - hidden, or its picture hidden
 * - is never listed nor counted, and an artist only secret puzzles have is not in the list nor the sitemap.
 */
final class GetArtistPagesTest extends KernelTestCase
{
    private GetArtistPages $getArtistPages;
    private EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->getArtistPages = self::getContainer()->get(GetArtistPages::class);
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
    }

    public function testTheListHasEveryArtistWithAVisiblePuzzleSortedByName(): void
    {
        // Ondřej Paletka has no puzzle - reachable by URL, never listed
        self::assertSame(
            [
                [ArtistFixture::ARTIST_CLARA_NAME, 'C', 1],
                [ArtistFixture::ARTIST_MILO_NAME, 'M', 1],
            ],
            $this->entries($this->getArtistPages->directory()),
        );

        self::assertSame([[ArtistFixture::ARTIST_MILO_NAME, 'M', 1]], $this->entries($this->getArtistPages->directory('  INKW ')));
        self::assertSame([], $this->getArtistPages->directory('%'));
    }

    public function testSecretPuzzlesAreNeitherListedNorCounted(): void
    {
        $this->link(PuzzleFixture::PUZZLE_HIDDEN_IMAGE, [ArtistFixture::ARTIST_ONDREJ, ArtistFixture::ARTIST_MILO]);
        $this->link(PuzzleFixture::PUZZLE_500_01, [ArtistFixture::ARTIST_ONDREJ, ArtistFixture::ARTIST_MILO]);
        $this->hideEntirely(PuzzleFixture::PUZZLE_500_01);

        // Ondřej has nothing but secret puzzles: not listed; Milo keeps his one visible puzzle
        self::assertSame(
            [
                [ArtistFixture::ARTIST_CLARA_NAME, 'C', 1],
                [ArtistFixture::ARTIST_MILO_NAME, 'M', 1],
            ],
            $this->entries($this->getArtistPages->directory()),
        );
        self::assertSame([], $this->getArtistPages->directory('paletka'));

        // Its page does not exist (the picker does not name it either)
        try {
            $this->getArtistPages->bySlug('ondrej-paletka');
            self::fail('An artist only secret puzzles have has no page');
        } catch (ArtistNotFound) {
        }

        self::assertSame(0, $this->getArtistPages->countPuzzles(ArtistFixture::ARTIST_ONDREJ, PiecesRange::any()));
        self::assertSame([], $this->getArtistPages->puzzles(ArtistFixture::ARTIST_ONDREJ, PiecesRange::any(), 0, 48));
        self::assertSame([], $this->getArtistPages->brands(ArtistFixture::ARTIST_ONDREJ));
        self::assertSame(0, array_sum($this->getArtistPages->piecesCounts(ArtistFixture::ARTIST_ONDREJ)));

        $milo = $this->getArtistPages->bySlug('milo-inkwell');
        self::assertSame(1, $milo->puzzlesCount);
        self::assertSame(
            [PuzzleFixture::PUZZLE_4000],
            array_map(static fn (PuzzleOverview $puzzle): string => $puzzle->puzzleId, $this->getArtistPages->puzzles(ArtistFixture::ARTIST_MILO, PiecesRange::any(), 0, 48)),
        );
        self::assertSame(1, array_sum($this->getArtistPages->piecesCounts(ArtistFixture::ARTIST_MILO)));
    }

    public function testThePageCountsAndFiltersByPieces(): void
    {
        $this->link(PuzzleFixture::PUZZLE_500_01, [ArtistFixture::ARTIST_CLARA]);
        $this->link(PuzzleFixture::PUZZLE_500_02, [ArtistFixture::ARTIST_CLARA]);

        $clara = $this->getArtistPages->bySlug(ArtistFixture::ARTIST_CLARA_SLUG);
        self::assertSame(ArtistFixture::ARTIST_CLARA, $clara->artistId);
        self::assertSame(ArtistFixture::ARTIST_CLARA_NAME, $clara->name);
        self::assertSame(3, $clara->puzzlesCount);
        self::assertTrue($clara->isIndexable());

        $counts = $this->getArtistPages->piecesCounts(ArtistFixture::ARTIST_CLARA);
        self::assertSame(2, $counts['500']);
        // PUZZLE_4000
        self::assertSame(1, $counts['2000-']);
        self::assertSame(0, $counts['1000']);

        $fiveHundred = PiecesRange::ofClass(500);
        self::assertSame(2, $this->getArtistPages->countPuzzles(ArtistFixture::ARTIST_CLARA, $fiveHundred));
        self::assertCount(2, $this->getArtistPages->puzzles(ArtistFixture::ARTIST_CLARA, $fiveHundred, 0, 48));
        // Pages do not overlap
        $first = $this->getArtistPages->puzzles(ArtistFixture::ARTIST_CLARA, PiecesRange::any(), 0, 2);
        $second = $this->getArtistPages->puzzles(ArtistFixture::ARTIST_CLARA, PiecesRange::any(), 2, 2);
        self::assertCount(2, $first);
        self::assertCount(1, $second);
        self::assertNotContains($second[0]->puzzleId, array_map(static fn (PuzzleOverview $puzzle): string => $puzzle->puzzleId, $first));
    }

    public function testTheSitemapListsOnlyArtistsWithEnoughVisiblePuzzles(): void
    {
        self::assertSame([], $this->getArtistPages->indexableForSitemap());

        $this->link(PuzzleFixture::PUZZLE_500_01, [ArtistFixture::ARTIST_CLARA]);
        $this->link(PuzzleFixture::PUZZLE_HIDDEN_IMAGE, [ArtistFixture::ARTIST_CLARA]);
        // Two visible + one secret = below the threshold
        self::assertSame([], $this->getArtistPages->indexableForSitemap());
        self::assertFalse($this->getArtistPages->bySlug(ArtistFixture::ARTIST_CLARA_SLUG)->isIndexable());

        $this->link(PuzzleFixture::PUZZLE_500_02, [ArtistFixture::ARTIST_CLARA]);
        $pages = $this->getArtistPages->indexableForSitemap();
        self::assertCount(1, $pages);
        self::assertSame(ArtistFixture::ARTIST_CLARA_SLUG, $pages[0]['slug']);
        self::assertSame('2026-11-01', $pages[0]['updatedAt']->format('Y-m-d'));
    }

    public function testAnOldSlugLeadsToTheArtistItBelongsToNow(): void
    {
        $clara = $this->entityManager->find(Artist::class, ArtistFixture::ARTIST_CLARA);
        self::assertNotNull($clara);
        $this->entityManager->persist(new ArtistSlugRedirect('clara-old', $clara, TestClock::now()));
        $this->entityManager->flush();

        self::assertSame(ArtistFixture::ARTIST_CLARA_SLUG, $this->getArtistPages->redirectedSlug('clara-old'));
        self::assertNull($this->getArtistPages->redirectedSlug('nobody'));
        self::assertNull($this->getArtistPages->redirectedSlug(ArtistFixture::ARTIST_CLARA_SLUG));
    }

    public function testAnUnknownSlugIsNotFound(): void
    {
        $this->expectException(ArtistNotFound::class);

        $this->getArtistPages->bySlug('nobody-at-all');
    }

    public function testThePageShowsOnlyWebLinks(): void
    {
        self::assertSame(
            [
                ['url' => 'https://www.example.com/shop', 'label' => 'example.com'],
                ['url' => 'http://Artist.Example.org', 'label' => 'artist.example.org'],
                ['url' => 'https://instagram.com/clara', 'label' => 'instagram.com'],
            ],
            ArtistPageStats::safeLinks([
                'https://www.example.com/shop',
                'javascript:alert(1)',
                ' http://Artist.Example.org ',
                'data:text/html,<script>alert(1)</script>',
                'https://www.example.com/shop',
                42,
                '//example.com/protocol-relative',
                'https://exa mple.com',
                'https://"onmouseover="alert(1)',
                'https://instagram.com/clara',
            ]),
        );

        self::assertCount(5, ArtistPageStats::safeLinks(array_map(static fn (int $i): string => 'https://example.com/' . $i, range(1, 8))));
        self::assertSame([], ArtistPageStats::safeLinks('not json'));
        self::assertSame([], ArtistPageStats::safeLinks(null));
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

    private function hideEntirely(string $puzzleId): void
    {
        self::getContainer()->get(Connection::class)->executeStatement(
            "UPDATE puzzle SET hide_until = '2099-12-31' WHERE id = :id",
            ['id' => $puzzleId],
        );
    }

    /**
     * @param list<ArtistDirectoryEntry> $entries
     * @return list<array{string, string, int}>
     */
    private function entries(array $entries): array
    {
        return array_map(static fn (ArtistDirectoryEntry $entry): array => [$entry->name, $entry->letter, $entry->puzzlesCount], $entries);
    }
}
