<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\MyData;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Entity\Collection;
use SpeedPuzzling\Web\Query\GetMyCollectionTotals;
use SpeedPuzzling\Web\Query\GetUserPuzzleStatuses;
use SpeedPuzzling\Web\Results\MyData\MyCollectionTotals;
use SpeedPuzzling\Web\Tests\CustomFieldsScenario;
use SpeedPuzzling\Web\Tests\DataFixtures\CollectionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\QueryCountAssertions;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\StandardCustomField;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * The totals of My data's Puzzles tab (docs/features/collections/home-collection/README.md "Owner tools").
 */
final class MyDataTotalsTest extends WebTestCase
{
    use QueryCountAssertions;

    private const string OWNER = PlayerFixture::PLAYER_WITH_STRIPE;

    public function testTheTotalsCountEachPuzzleOnceAndTheViewersOwnSolves(): void
    {
        self::bootKernel();
        $container = self::getContainer();

        foreach ([null, CollectionFixture::COLLECTION_PUBLIC, Collection::SYSTEM_ID] as $collectionId) {
            $expected = $this->expected($collectionId);
            $totals = $container->get(GetMyCollectionTotals::class)->ofPlayer(self::OWNER, $collectionId);

            self::assertSame($expected['puzzles'], $totals->puzzles, (string) $collectionId);
            self::assertSame($expected['copies'], $totals->copies, (string) $collectionId);
            self::assertSame($expected['pieces'], $totals->pieces, (string) $collectionId);
            self::assertSame($expected['solved'], $totals->solved, (string) $collectionId);
            self::assertSame($expected['puzzles'] - $expected['solved'], array_sum($totals->unsolvedPieces), 'Every unsolved puzzle is in a band');
            self::assertSame(array_keys(MyCollectionTotals::BANDS), array_keys($totals->unsolvedPieces));
            self::assertLessThanOrEqual(GetMyCollectionTotals::TOP_BRANDS, count($totals->unsolvedBrands));
        }

        // The fixtures hold a puzzle in two collections - counted once
        $all = $container->get(GetMyCollectionTotals::class)->ofPlayer(self::OWNER, null);
        $itemRows = $container->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM collection_item WHERE player_id = :id', ['id' => self::OWNER]);
        self::assertGreaterThan($all->puzzles, $itemRows);
        self::assertGreaterThan(0, $all->solved);
        self::assertGreaterThan(0, $all->unsolved());

        // Another player's collection id finds nothing of the player's
        $none = $container->get(GetMyCollectionTotals::class)->ofPlayer(self::OWNER, CollectionFixture::COLLECTION_PRIVATE);
        self::assertSame(0, $none->puzzles);
    }

    public function testTheStripShowsTheSumsOfTheOwnersFieldsOnlyWhenTheyHaveThem(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, self::OWNER);

        $crawler = $browser->request('GET', '/en/my-data?tab=puzzles');
        self::assertResponseIsSuccessful();
        $expected = $this->expected(null);
        self::assertSame((string) $expected['puzzles'], $crawler->filter('[data-testid="my-data-totals-puzzles"]')->text());
        self::assertSame((string) $expected['solved'], $crawler->filter('[data-testid="my-data-totals-solved"]')->text());
        self::assertSame('All your puzzles', trim($crawler->filter('[data-testid="my-data-totals"] p')->first()->text()));
        self::assertCount(0, $crawler->filter('[data-testid="my-data-totals-missing"]'));
        self::assertCount(0, $crawler->filter('[data-testid="my-data-totals-price"]'));
        self::assertCount(1, $crawler->filter('details[data-testid="my-data-pile"]'));
        // The bands are worded, never their keys
        $bands = $crawler->filter('[data-testid="my-data-pile-pieces"] tbody tr');
        self::assertGreaterThan(0, $bands->count());
        $bands->each(static function (Crawler $band): void {
            self::assertMatchesRegularExpression('/pieces/', $band->text());
            self::assertStringNotContainsString('_', $band->text());
        });

        $scenario = new CustomFieldsScenario(self::getContainer());
        $missing = $scenario->readyMade(self::OWNER, StandardCustomField::MissingPieces);
        $price = $scenario->readyMade(self::OWNER, StandardCustomField::PricePaid);
        $item = $scenario->itemId(self::OWNER, PuzzleFixture::PUZZLE_500_01, CollectionFixture::COLLECTION_PUBLIC);
        $other = $scenario->itemId(self::OWNER, PuzzleFixture::PUZZLE_500_02, CollectionFixture::COLLECTION_PUBLIC);
        self::assertIsString($item);
        self::assertIsString($other);
        $scenario->setItemValues($item, self::OWNER, [$missing => '2', $price => '19.90']);
        $scenario->setItemValues($other, self::OWNER, [$price => '5']);

        $crawler = $browser->request('GET', '/en/my-data?tab=puzzles&collection=' . CollectionFixture::COLLECTION_PUBLIC);
        self::assertResponseIsSuccessful();
        self::assertStringStartsWith('In ', trim($crawler->filter('[data-testid="my-data-totals"] p')->first()->text()));
        // The puzzles with missing pieces - not the pieces
        self::assertSame('1 with missing pieces', trim($crawler->filter('[data-testid="my-data-totals-missing"]')->text()));
        self::assertSame('24.9', trim($crawler->filter('[data-testid="my-data-totals-price"]')->text()));

        // The main collection holds none of those
        $crawler = $browser->request('GET', '/en/my-data?tab=puzzles&collection=main');
        self::assertSame('0 with missing pieces', trim($crawler->filter('[data-testid="my-data-totals-missing"]')->text()));
    }

    public function testTheStripCostsTwoStatementsOnThePuzzlesTabOnly(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, self::OWNER);
        $browser->request('GET', '/en/my-data');

        $this->startCountingQueries($browser);
        $browser->request('GET', '/en/my-data?tab=puzzles');
        self::assertResponseIsSuccessful();
        $puzzles = $this->executedSql($browser);
        self::assertCount(1, array_filter($puzzles, static fn (string $sql): bool => str_contains($sql, 'WITH owned AS')));
        self::assertCount(1, array_filter($puzzles, static fn (string $sql): bool => str_contains($sql, 'per_puzzle.standard_key')));

        foreach (['/en/my-data', '/en/my-data?tab=wishlist'] as $page) {
            $this->startCountingQueries($browser);
            $browser->request('GET', $page);
            self::assertResponseIsSuccessful();

            foreach ($this->executedSql($browser) as $sql) {
                self::assertStringNotContainsString('WITH owned AS', $sql, $page);
                self::assertStringNotContainsString('per_puzzle', $sql, $page);
            }
        }
    }

    /**
     * Counted the long way: the items, the player's solved statuses.
     *
     * @return array{puzzles: int, copies: int, pieces: int, solved: int}
     */
    private function expected(null|string $collectionId): array
    {
        /** @var list<array{puzzle_id: string, copies: int, pieces_count: int, collection_id: null|string}> $rows */
        $rows = self::getContainer()->get(Connection::class)->fetchAllAssociative(
            'SELECT ci.puzzle_id, ci.copies, p.pieces_count, ci.collection_id FROM collection_item ci JOIN puzzle p ON p.id = ci.puzzle_id WHERE ci.player_id = :id',
            ['id' => self::OWNER],
        );
        $statuses = self::getContainer()->get(GetUserPuzzleStatuses::class)->byPlayerId(self::OWNER);
        $copies = [];
        $pieces = [];

        foreach ($rows as $row) {
            $inCollection = $row['collection_id'];

            if ($collectionId === Collection::SYSTEM_ID && $inCollection !== null) {
                continue;
            }

            if ($collectionId !== null && $collectionId !== Collection::SYSTEM_ID && $inCollection !== $collectionId) {
                continue;
            }

            $copies[$row['puzzle_id']] = max($copies[$row['puzzle_id']] ?? 0, $row['copies']);
            $pieces[$row['puzzle_id']] = $row['pieces_count'];
        }

        $piecesTotal = 0;

        foreach ($copies as $puzzleId => $count) {
            $piecesTotal += $pieces[$puzzleId] * $count;
        }

        return [
            'puzzles' => count($copies),
            'copies' => array_sum($copies),
            'pieces' => $piecesTotal,
            'solved' => count(array_filter(array_keys($copies), static fn (string $puzzleId): bool => $statuses->isSolved($puzzleId))),
        ];
    }
}
