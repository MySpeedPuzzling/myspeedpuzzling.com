<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\SiteSearch;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Tests\DataFixtures\CollectionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * "You own this" in the site search (docs/features/collections/home-collection/README.md "Owner tools"): a signed-in
 * player sees, under a puzzle they have, "In your collection" (· N copies) and "Your copy" - typed or scanned alike.
 * PLAYER_WITH_STRIPE has PUZZLE_1000_05 in COLLECTION_PUBLIC and in COLLECTION_STRIPE_TREFL.
 */
final class YouOwnThisTest extends WebTestCase
{
    private const string OWNER = PlayerFixture::PLAYER_WITH_STRIPE;
    // The scanned / typed EAN of PUZZLE_1000_05
    private const string SCANNED = '/en/search/results?q=4005556174812';

    public function testTheOwnerSeesTheirCopyUnderThePuzzle(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, self::OWNER);
        $crawler = $browser->request('GET', self::SCANNED);

        self::assertResponseIsSuccessful();
        $own = $crawler->filter('[data-testid="site-search-own-copy"]');
        self::assertCount(1, $own);
        self::assertSame('In your collection Your copy', trim((string) preg_replace('/\s+/u', ' ', $own->text())));
        self::assertSame('modal-frame', $own->attr('data-turbo-frame'));
        self::assertSame('option', $own->attr('role'));

        // The oldest of the two items (neither is in the main collection), opened as "Your copy" from a collection
        $itemId = self::getContainer()->get(Connection::class)->fetchOne(
            'SELECT id FROM collection_item WHERE player_id = :player AND puzzle_id = :puzzle ORDER BY added_at, id LIMIT 1',
            ['player' => self::OWNER, 'puzzle' => PuzzleFixture::PUZZLE_1000_05],
        );
        self::assertIsString($itemId);
        // return = the puzzle's page: a move saved there never takes a card off a collection page behind the modal
        self::assertSame('/en/my-data/puzzle/' . $itemId . '?context=collection&return=/en/puzzle/' . PuzzleFixture::PUZZLE_1000_05, $own->attr('href'));

        // It follows the puzzle's row
        $previous = $own->previousAll()->first();
        self::assertStringContainsString('/en/puzzle/' . PuzzleFixture::PUZZLE_1000_05, (string) $previous->attr('href'));
    }

    public function testCopiesAreTheLargerNumberOfItsCollections(): void
    {
        $browser = self::createClient();
        self::getContainer()->get(Connection::class)->executeStatement(
            'UPDATE collection_item SET copies = 3 WHERE player_id = :player AND puzzle_id = :puzzle AND collection_id = :collection',
            ['player' => self::OWNER, 'puzzle' => PuzzleFixture::PUZZLE_1000_05, 'collection' => CollectionFixture::COLLECTION_STRIPE_TREFL],
        );
        TestingLogin::asPlayer($browser, self::OWNER);

        $crawler = $browser->request('GET', self::SCANNED);
        self::assertStringContainsString('In your collection Your copy · 3 copies', $crawler->filter('[data-testid="site-search-own-copy"]')->text());
    }

    public function testNobodyElseAndNoGuestSeesIt(): void
    {
        $browser = self::createClient();
        $crawler = $browser->request('GET', self::SCANNED);
        self::assertResponseIsSuccessful();
        self::assertGreaterThan(0, $crawler->filter('.ss-row')->count());
        self::assertCount(0, $crawler->filter('[data-testid="site-search-own-copy"]'));

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $crawler = $browser->request('GET', self::SCANNED);
        self::assertCount(0, $crawler->filter('[data-testid="site-search-own-copy"]'));
    }

    public function testTheSearchPageShowsItToo(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, self::OWNER);
        $crawler = $browser->request('GET', '/en/search?q=4005556174812');

        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('[data-testid="site-search-own-copy"]'));
        self::assertSame(['site-search#cancel'], $crawler->filter('[data-testid="site-search-own-copy"]')->each(static fn (Crawler $link): string => (string) $link->attr('data-action')));
    }
}
