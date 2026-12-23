<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Query;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Query\GetArtistPages;
use SpeedPuzzling\Web\Query\GetCataloguePuzzles;
use SpeedPuzzling\Web\Query\GetCompetitionPuzzles;
use SpeedPuzzling\Web\Query\GetPuzzleListInsights;
use SpeedPuzzling\Web\Query\GetPuzzleOverview;
use SpeedPuzzling\Web\Query\SearchPuzzle;
use SpeedPuzzling\Web\Results\PuzzleOverview;
use SpeedPuzzling\Web\Tests\DataFixtures\ArtistFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\ManufacturerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\TagFixture;
use SpeedPuzzling\Web\Value\PiecesRange;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The usual solo time of a puzzle in every query a list of puzzles is built from: the median of the solo times, and
 * nothing while it only repeats the fastest one (PuzzleSummary::hasSingleSoloTime() on the puzzle page).
 */
final class UsualSoloTimeInListsTest extends KernelTestCase
{
    private const string PUZZLE = PuzzleFixture::PUZZLE_500_02;

    private Connection $database;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->database = self::getContainer()->get(Connection::class);

        // On every list at once: tagged, by an artist, solved at an event without a secret round puzzle
        $this->database->executeStatement('DELETE FROM competition_round_puzzle WHERE puzzle_id = ?', [self::PUZZLE]);
        $this->database->executeStatement('DELETE FROM tag_puzzle WHERE puzzle_id = ?', [self::PUZZLE]);
        $this->database->insert('tag_puzzle', ['tag_id' => TagFixture::TAG_WJPC, 'puzzle_id' => self::PUZZLE]);
        $this->database->executeStatement('DELETE FROM puzzle_artist WHERE puzzle_id = ?', [self::PUZZLE]);
        $this->database->insert('puzzle_artist', ['puzzle_id' => self::PUZZLE, 'artist_id' => ArtistFixture::ARTIST_ONDREJ, 'position' => 0]);
        $this->database->executeStatement(
            'UPDATE puzzle_solving_time SET competition_id = ? WHERE puzzle_id = ? AND suspicious = false',
            [CompetitionFixture::COMPETITION_WJPC_2024, self::PUZZLE],
        );
    }

    public function testEveryListHasTheMedian(): void
    {
        $this->storeSoloTimes(fastest: 1500, median: 3580);

        foreach ($this->usualTimes() as $list => $usualTime) {
            self::assertSame(3580, $usualTime, $list);
        }
    }

    public function testASingleSoloTimeIsNoUsualTime(): void
    {
        $this->storeSoloTimes(fastest: 2700, median: 2700);

        foreach ($this->usualTimes() as $list => $usualTime) {
            self::assertNull($usualTime, $list);
        }
    }

    public function testNoSoloTimesAtAll(): void
    {
        $this->storeSoloTimes(fastest: null, median: null);

        foreach ($this->usualTimes() as $list => $usualTime) {
            self::assertNull($usualTime, $list);
        }
    }

    /**
     * @return array<string, null|int>
     */
    private function usualTimes(): array
    {
        $container = self::getContainer();
        $overviews = $container->get(GetPuzzleOverview::class);
        $search = $container->get(SearchPuzzle::class);
        $ean = $this->database->fetchOne('SELECT ean FROM puzzle WHERE id = ?', [self::PUZZLE]);
        self::assertIsString($ean);

        return [
            'by id' => $overviews->byId(self::PUZZLE)->usualTimeSolo,
            'by ids' => $overviews->byIds([self::PUZZLE])[self::PUZZLE]->usualTimeSolo,
            'by tag' => $this->usualTimeIn($overviews->byTagId(TagFixture::TAG_WJPC)),
            'search' => $this->usualTimeIn($search->byUserInput(ManufacturerFixture::MANUFACTURER_RAVENSBURGER, null, PiecesRange::any(), null, limit: 100)),
            'barcode' => $this->usualTimeIn($search->allByEan($ean)),
            'brand and piece-count pages' => $this->usualTimeIn($container->get(GetCataloguePuzzles::class)->page(null, PiecesRange::any(), 0, 100)),
            'artist page' => $this->usualTimeIn($container->get(GetArtistPages::class)->puzzles(ArtistFixture::ARTIST_ONDREJ, PiecesRange::any(), 0, 100)),
            'event page' => $this->usualTimeIn($container->get(GetCompetitionPuzzles::class)->solvedPuzzleOverviews(CompetitionFixture::COMPETITION_WJPC_2024, 100)),
            'library' => $container->get(GetPuzzleListInsights::class)->forPuzzles([self::PUZZLE], false)[self::PUZZLE]->usualTimeSolo,
        ];
    }

    /**
     * @param array<PuzzleOverview> $puzzles
     */
    private function usualTimeIn(array $puzzles): null|int
    {
        foreach ($puzzles as $puzzle) {
            if ($puzzle->puzzleId === self::PUZZLE) {
                return $puzzle->usualTimeSolo;
            }
        }

        self::fail('The puzzle is not on the list');
    }

    private function storeSoloTimes(null|int $fastest, null|int $median): void
    {
        $this->database->executeStatement(
            'UPDATE puzzle_statistics SET fastest_time_solo = :fastest, median_time_solo = :median WHERE puzzle_id = :puzzle',
            ['fastest' => $fastest, 'median' => $median, 'puzzle' => self::PUZZLE],
        );
    }
}
