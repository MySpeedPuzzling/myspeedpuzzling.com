<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * "N puzzles in your collection have no barcode yet" on the own puzzle library (Collections:BarcodesHint, docs/features/puzzles-needing-improvement.md
 * "Scan the barcodes of your puzzles"). PLAYER_REGULAR's collections hold 2 puzzles without an EAN nobody suggested one
 * for (PUZZLE_1000_01, PUZZLE_1000_02); PLAYER_WITH_FAVORITES has none.
 */
final class CollectionBarcodesHintTest extends WebTestCase
{
    private const string HINT = '[data-testid="collection-barcodes-hint"]';

    public function testTheOwnerSeesItOnTheLibrary(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', '/en/puzzle-library/' . PlayerFixture::PLAYER_REGULAR);

        $this->assertResponseIsSuccessful();
        $hint = $crawler->filter(self::HINT);
        self::assertCount(1, $hint);
        self::assertStringContainsString('2 puzzles in your collection have no barcode yet.', $hint->text());
        self::assertStringContainsString('missing=ean', (string) $hint->filter('a')->attr('href'));
        self::assertStringContainsString('collection=1', (string) $hint->filter('a')->attr('href'));

        // Not on the collection pages - their statement budget is spent (YourCopyTest), the library is the hub
        $crawler = $browser->request('GET', '/en/puzzle-collection/' . PlayerFixture::PLAYER_REGULAR);
        $this->assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter(self::HINT));
    }

    public function testNobodyElseSeesIt(): void
    {
        $browser = self::createClient();

        $crawler = $browser->request('GET', '/en/puzzle-library/' . PlayerFixture::PLAYER_REGULAR);
        $this->assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter(self::HINT), 'guest');

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_FAVORITES);
        $crawler = $browser->request('GET', '/en/puzzle-library/' . PlayerFixture::PLAYER_REGULAR);
        self::assertCount(0, $crawler->filter(self::HINT), 'another player');

        $crawler = $browser->request('GET', '/en/puzzle-library/' . PlayerFixture::PLAYER_WITH_FAVORITES);
        self::assertCount(0, $crawler->filter(self::HINT), 'nothing to scan');
    }

    public function testDismissedForGood(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $browser->request('POST', '/en/dismiss-hint', ['type' => 'collection_barcodes']);
        $this->assertResponseStatusCodeSame(204);

        $crawler = $browser->request('GET', '/en/puzzle-library/' . PlayerFixture::PLAYER_REGULAR);
        self::assertCount(0, $crawler->filter(self::HINT));
    }
}
