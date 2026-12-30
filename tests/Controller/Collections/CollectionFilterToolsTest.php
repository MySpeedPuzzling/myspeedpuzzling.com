<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Collections;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Query\GetUserPuzzleStatuses;
use SpeedPuzzling\Web\Tests\DataFixtures\CollectionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OrganizationFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * The collection page's filters and sorts (docs/features/collections/home-collection/README.md "Owner tools"): what
 * the cards carry for whom - the client side is CollectionFilterScriptTest's.
 */
final class CollectionFilterToolsTest extends WebTestCase
{
    private const string PAGE = '/en/collection/' . CollectionFixture::COLLECTION_PUBLIC;

    public function testTheOwnerFiltersByTheirOwnSolvesAndLendingAndSortsByEverything(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $crawler = $browser->request('GET', self::PAGE);
        self::assertResponseIsSuccessful();

        $statuses = self::getContainer()->get(GetUserPuzzleStatuses::class)->byPlayerId(PlayerFixture::PLAYER_WITH_STRIPE);
        $cards = $crawler->filter('[data-collection-filter-target="item"]');
        self::assertGreaterThan(3, $cards->count());

        $cards->each(static function (Crawler $card) use ($statuses): void {
            $puzzleId = (string) $card->attr('data-puzzle-id');
            self::assertSame($statuses->isSolved($puzzleId) ? '1' : '0', $card->attr('data-solved'), $puzzleId);
            self::assertSame($statuses->isLent($puzzleId) ? '1' : '0', $card->attr('data-lent'), $puzzleId);
            self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}$/', (string) $card->attr('data-added'));
            self::assertNotNull($card->attr('data-name'));
            self::assertNotNull($card->attr('data-copies'));
        });

        // Folded name and brand, the first EAN as printed
        $card = $crawler->filter('[data-puzzle-id="' . PuzzleFixture::PUZZLE_1000_05 . '"]');
        self::assertSame('puzzle 10', $card->attr('data-name'));
        self::assertSame('ravensburger', $card->attr('data-brand'));
        self::assertSame('4005556174812', $card->attr('data-ean'));

        self::assertCount(3, $crawler->filter('[data-collection-filter-target="solvedChip"]'));
        self::assertCount(3, $crawler->filter('[data-collection-filter-target="lentChip"]'));
        self::assertSame('Solved', trim($crawler->filter('label[for="list-solved-1"]')->text()));

        // Every chip's label clicks its own radio: "Not solved" / "At home" (value 0) never share the id of "All"
        foreach (['solvedChip', 'lentChip'] as $target) {
            $ids = $crawler->filter('[data-collection-filter-target="' . $target . '"]')->each(static fn (Crawler $radio): string => (string) $radio->attr('id'));
            self::assertCount(3, array_unique($ids), $target);
        }
        self::assertSame('0', $crawler->filter('#' . $crawler->filter('label:contains("Not solved")')->attr('for'))->attr('value'));
        self::assertSame('0', $crawler->filter('#' . $crawler->filter('label:contains("At home")')->attr('for'))->attr('value'));
        self::assertSame(
            ['', 'oldest', 'name', 'pieces_asc', 'pieces_desc', 'brand', 'ean', 'easiest', 'hardest'],
            $crawler->filter('[data-collection-filter-target="sortChoice"]')->each(static fn (Crawler $choice): string => (string) $choice->attr('data-sort')),
        );
        self::assertSame(['Recently added'], $crawler->filter('[data-collection-filter-target="sortChoice"][aria-current="true"]')->each(static fn (Crawler $choice): string => trim($choice->text())));
        self::assertSame('collection-sort:' . CollectionFixture::COLLECTION_PUBLIC, $crawler->filter('[data-collection-filter-sort-key-value]')->attr('data-collection-filter-sort-key-value'));

        $link = $crawler->filter('[data-testid="collection-filter-by-fields"]');
        self::assertCount(1, $link);
        self::assertSame('/en/my-data?tab=puzzles&collection=' . CollectionFixture::COLLECTION_PUBLIC, $link->attr('href'));
        $stepsBack = $crawler->filter('[data-controller~="collection-filter"] [data-collection-filter-target="aboveRows"]');
        self::assertCount(1, $stepsBack, 'A search that finds nothing takes the two rows away');
        self::assertCount(1, $stepsBack->filter('[data-testid="collection-filter-by-fields"]'));
        self::assertCount(1, $stepsBack->filter('.collection-display'));
        self::assertCount(0, $stepsBack->filter('[data-collection-filter-target="visibleCount"], .filter-pill'), 'Never the count, the order or the pills');
    }

    /**
     * An organization's collection (organization-collections.md O3, O24): "Free now / Lent out" for everybody signed in, its
     * holder has no tools of their own there.
     */
    public function testAnOrganizationsCollectionIsFilteredByWhatIsFreeNow(): void
    {
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);
        $database->executeStatement('UPDATE collection SET organization_id = :org WHERE id = :id', ['org' => OrganizationFixture::ORGANIZATION_RIVERBEND, 'id' => CollectionFixture::COLLECTION_PUBLIC]);
        $database->executeStatement(
            'INSERT INTO lent_puzzle (id, lent_at, puzzle_id, organization_id, current_holder_name) VALUES (:id, ' . TestClock::SQL_NOW . ", :puzzle, :org, 'Wombat Borrower')",
            ['id' => Uuid::uuid7()->toString(), 'puzzle' => PuzzleFixture::PUZZLE_1000_05, 'org' => OrganizationFixture::ORGANIZATION_RIVERBEND],
        );

        foreach ([PlayerFixture::PLAYER_WITH_STRIPE, PlayerFixture::PLAYER_REGULAR] as $viewer) {
            TestingLogin::asPlayer($browser, $viewer);
            $crawler = $browser->request('GET', self::PAGE);
            self::assertSame(
                ['' => 'Any', '0' => 'Free now', '1' => 'Lent out'],
                array_column($crawler->filter('[data-collection-filter-target="lentChip"]')->each(static fn (Crawler $chip): array => [
                    'value' => (string) $chip->attr('value'),
                    'words' => trim($crawler->filter('label[for="' . $chip->attr('id') . '"]')->text()),
                ]), 'words', 'value'),
            );
            self::assertSame([PuzzleFixture::PUZZLE_1000_05], $crawler->filter('[data-lent="1"]')->each(static fn (Crawler $card): string => (string) $card->attr('data-puzzle-id')));
            self::assertSame('Solved by me', trim($crawler->filter('label[for="list-solved-1"]')->text()));
            self::assertCount(0, $crawler->filter('[data-testid="collection-filter-by-fields"], .collection-share-solved, [data-testid="collection-share-solved-hint"]'));
        }

        self::getClient()?->getCookieJar()->clear();
        self::assertCount(0, $browser->request('GET', self::PAGE)->filter('[data-collection-filter-target="lentChip"]'));
    }

    public function testTheOwnersMainCollectionLinksToTheMainCollectionOfMyData(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $crawler = $browser->request('GET', '/en/puzzle-collection/' . PlayerFixture::PLAYER_REGULAR);
        self::assertResponseIsSuccessful();

        // Three puzzles - no filter bar yet (from four), so no link either
        self::assertCount(0, $crawler->filter('[data-testid="collection-filter-by-fields"]'));
        self::assertSame('collection-sort:main:' . PlayerFixture::PLAYER_REGULAR, $crawler->filter('[data-collection-filter-sort-key-value]')->attr('data-collection-filter-sort-key-value'));
    }

    public function testAVisitorFiltersByTheirOwnSolvesAndNeverSeesTheOwnersLending(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $crawler = $browser->request('GET', self::PAGE);
        self::assertResponseIsSuccessful();

        $statuses = self::getContainer()->get(GetUserPuzzleStatuses::class)->byPlayerId(PlayerFixture::PLAYER_REGULAR);

        $crawler->filter('[data-collection-filter-target="item"]')->each(static function (Crawler $card) use ($statuses): void {
            $puzzleId = (string) $card->attr('data-puzzle-id');
            self::assertSame($statuses->isSolved($puzzleId) ? '1' : '0', $card->attr('data-solved'), $puzzleId);
            self::assertNull($card->attr('data-lent'));
        });

        self::assertCount(3, $crawler->filter('[data-collection-filter-target="solvedChip"]'));
        self::assertSame('Solved by me', trim($crawler->filter('label[for="list-solved-1"]')->text()));
        self::assertCount(0, $crawler->filter('[data-collection-filter-target="lentChip"]'));
        self::assertCount(0, $crawler->filter('[data-testid="collection-filter-by-fields"]'));
        // No difficulty sort without a membership
        self::assertCount(0, $crawler->filter('[data-sort="easiest"]'));
        self::assertCount(7, $crawler->filter('[data-collection-filter-target="sortChoice"]'));
    }

    public function testAGuestSortsButHasNoSolvesToFilterBy(): void
    {
        $browser = self::createClient();
        $crawler = $browser->request('GET', self::PAGE);
        self::assertResponseIsSuccessful();

        $crawler->filter('[data-collection-filter-target="item"]')->each(static function (Crawler $card): void {
            self::assertNull($card->attr('data-solved'));
            self::assertNull($card->attr('data-lent'));
            self::assertNotNull($card->attr('data-name'));
        });

        self::assertCount(0, $crawler->filter('[data-collection-filter-target="solvedChip"]'));
        self::assertCount(0, $crawler->filter('[data-collection-filter-target="lentChip"]'));
        self::assertCount(7, $crawler->filter('[data-collection-filter-target="sortChoice"]'));
    }

    /**
     * docs/design-system/filters.md "A list filtered in the browser": what cannot change the list is not offered - no pill, and
     * hidden in the sheet, where a card a stream brings can still bring it back
     */
    public function testOnlyWhatChangesTheListIsOffered(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $database = self::getContainer()->get(Connection::class);
        $collection = ['collection' => CollectionFixture::COLLECTION_PUBLIC];

        $offered = static function (Crawler $crawler): array {
            $pills = $crawler->filter('.filter-bar > [data-filter-pill]:not([hidden])')->each(static fn (Crawler $pill): string => (string) $pill->attr('data-filter-pill'));
            $parts = $crawler->filter('.filter-sheet [data-filter-part]:not([hidden])')->each(static fn (Crawler $part): string => (string) $part->attr('data-filter-part'));
            self::assertEqualsCanonicalizing($pills, $parts, 'the row and the sheet offer the same');

            return $pills;
        };

        // Every puzzle of one brand and size, all at home
        $database->executeStatement('UPDATE puzzle SET pieces_count = 1000, manufacturer_id = (SELECT manufacturer_id FROM puzzle WHERE id = :puzzle) WHERE id IN (SELECT puzzle_id FROM collection_item WHERE collection_id = :collection)', ['puzzle' => PuzzleFixture::PUZZLE_1000_05, ...$collection]);
        $crawler = $browser->request('GET', self::PAGE);
        self::assertNotContains('pieces', $offered($crawler));
        self::assertNotContains('brand', $offered($crawler));
        self::assertNotContains('artist', $offered($crawler));

        $database->executeStatement('UPDATE puzzle SET pieces_count = 500 WHERE id = :puzzle', ['puzzle' => PuzzleFixture::PUZZLE_1000_05]);
        self::assertContains('pieces', $offered($browser->request('GET', self::PAGE)));

        // Three puzzles: no search, no filters, no order
        $database->executeStatement('DELETE FROM collection_item WHERE collection_id = :collection AND id NOT IN (SELECT id FROM collection_item WHERE collection_id = :collection ORDER BY id LIMIT 3)', $collection);
        $crawler = $browser->request('GET', self::PAGE);
        self::assertCount(3, $crawler->filter('[data-collection-filter-target="item"]'));
        self::assertCount(0, $crawler->filter('.filter-place'));
    }
}
