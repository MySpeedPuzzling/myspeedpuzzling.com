<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Collections;

use SpeedPuzzling\Web\Query\GetUserPuzzleStatuses;
use SpeedPuzzling\Web\Tests\DataFixtures\CollectionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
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
        self::assertSame('Solved', trim($crawler->filter('label[for="collection-solved-1"]')->text()));

        // Every chip's label clicks its own radio: "Not solved" / "At home" (value 0) never share the id of "All"
        foreach (['solvedChip', 'lentChip'] as $target) {
            $ids = $crawler->filter('[data-collection-filter-target="' . $target . '"]')->each(static fn (Crawler $radio): string => (string) $radio->attr('id'));
            self::assertCount(3, array_unique($ids), $target);
        }
        self::assertSame('0', $crawler->filter('#' . $crawler->filter('label:contains("Not solved")')->attr('for'))->attr('value'));
        self::assertSame('0', $crawler->filter('#' . $crawler->filter('label:contains("At home")')->attr('for'))->attr('value'));
        self::assertSame(
            ['', 'oldest', 'name', 'pieces_asc', 'pieces_desc', 'brand', 'ean', 'easiest', 'hardest'],
            $crawler->filter('#collection-sort option')->each(static fn (Crawler $option): string => (string) $option->attr('value')),
        );
        self::assertSame('collection-sort:' . CollectionFixture::COLLECTION_PUBLIC, $crawler->filter('[data-collection-filter-sort-key-value]')->attr('data-collection-filter-sort-key-value'));

        $link = $crawler->filter('[data-testid="collection-filter-by-fields"]');
        self::assertCount(1, $link);
        self::assertSame('/en/my-data?tab=puzzles&collection=' . CollectionFixture::COLLECTION_PUBLIC, $link->attr('href'));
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
        self::assertSame('Solved by me', trim($crawler->filter('label[for="collection-solved-1"]')->text()));
        self::assertCount(0, $crawler->filter('[data-collection-filter-target="lentChip"]'));
        self::assertCount(0, $crawler->filter('[data-testid="collection-filter-by-fields"]'));
        // No difficulty sort without a membership
        self::assertCount(0, $crawler->filter('#collection-sort option[value="easiest"]'));
        self::assertCount(7, $crawler->filter('#collection-sort option'));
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
        self::assertCount(7, $crawler->filter('#collection-sort option'));
    }
}
