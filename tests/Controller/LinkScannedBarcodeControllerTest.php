<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * "Scan barcode" on "Puzzles needing improvement" (docs/features/puzzles-needing-improvement.md "Scan the barcodes of
 * your puzzles"). PLAYER_REGULAR's collections hold PUZZLE_1000_01 and PUZZLE_1000_02 without an EAN, and PUZZLE_500_01
 * without one but with an EAN suggestion waiting for review.
 */
final class LinkScannedBarcodeControllerTest extends WebTestCase
{
    private const string LIST = '/en/puzzles-needing-improvement?missing=ean&collection=1';
    private const string STREAM = 'text/vnd.turbo-stream.html, text/html';

    public function testGuestsGetNoScanButtonAndCannotPost(): void
    {
        $browser = self::createClient();

        $crawler = $browser->request('GET', '/en/puzzles-needing-improvement?missing=ean');
        self::assertCount(0, $crawler->filter('[id^="improvement-scan-"]'));
        self::assertCount(0, $crawler->filter('[data-controller~="improvement-scan"]'));

        $browser->request('POST', $this->url(PuzzleFixture::PUZZLE_1000_01), ['ean' => PuzzleFixture::EAN_UNKNOWN, '_token' => 'x']);
        $this->assertResponseRedirects();
    }

    public function testAScannedBarcodeGoesOnThePuzzleAtOnce(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $token = $this->token($browser);

        $browser->request('POST', $this->url(PuzzleFixture::PUZZLE_1000_01), [
            'ean' => PuzzleFixture::EAN_UNKNOWN,
            '_token' => $token,
        ], server: ['HTTP_ACCEPT' => self::STREAM]);

        $this->assertResponseIsSuccessful();
        $stream = (string) $browser->getResponse()->getContent();
        self::assertStringContainsString('target="improvement-ean-' . PuzzleFixture::PUZZLE_1000_01 . '"', $stream);
        self::assertStringContainsString('Barcode added', $stream);
        self::assertStringContainsString('action="remove" target="improvement-scan-' . PuzzleFixture::PUZZLE_1000_01 . '"', $stream);
        self::assertStringContainsString('action="remove" target="improvement-hint-' . PuzzleFixture::PUZZLE_1000_01 . '"', $stream, 'the line on the puzzle page');
        self::assertStringContainsString('Barcode ' . PuzzleFixture::EAN_UNKNOWN . ' is now on this puzzle', $stream);

        $connection = self::getContainer()->get(Connection::class);
        self::assertSame(PuzzleFixture::EAN_UNKNOWN, $connection->fetchOne('SELECT ean FROM puzzle WHERE id = ?', [PuzzleFixture::PUZZLE_1000_01]));
        // The audit row approves itself (karma counts it - docs/features/karma.md)
        self::assertSame('approved', $connection->fetchOne(
            'SELECT status FROM puzzle_change_request WHERE puzzle_id = ? AND reporter_id = ? AND proposed_ean = ?',
            [PuzzleFixture::PUZZLE_1000_01, PlayerFixture::PLAYER_REGULAR, PuzzleFixture::EAN_UNKNOWN],
        ));

        // The row has its EAN now - gone from the list
        $crawler = $browser->request('GET', self::LIST);
        self::assertCount(0, $crawler->filter('#improvement-ean-' . PuzzleFixture::PUZZLE_1000_01));
    }

    public function testThePageOffersScanningOnlyWhereNothingWaitsForReview(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', self::LIST);

        $this->assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('#improvement-scan-' . PuzzleFixture::PUZZLE_1000_01));
        self::assertCount(1, $crawler->filter('#improvement-scan-' . PuzzleFixture::PUZZLE_1000_02));
        self::assertCount(0, $crawler->filter('#improvement-scan-' . PuzzleFixture::PUZZLE_500_01), 'an EAN waits for review');
        // The suggestion form stays next to it
        self::assertCount(1, $crawler->filter('#improvement-action-' . PuzzleFixture::PUZZLE_1000_01));
    }

    public function testABarcodeOfAnotherPuzzleIsRefused(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $token = $this->token($browser);

        $browser->request('POST', $this->url(PuzzleFixture::PUZZLE_1000_01), [
            'ean' => PuzzleFixture::EAN_PUZZLE_300,
            '_token' => $token,
        ], server: ['HTTP_ACCEPT' => self::STREAM]);

        $this->assertResponseStatusCodeSame(422);
        $stream = (string) $browser->getResponse()->getContent();
        self::assertStringContainsString('already belongs to another puzzle', $stream);
        self::assertStringContainsString('floating-message is-trouble', $stream);
        self::assertStringNotContainsString('improvement-ean-', $stream, 'the row stays as it was');

        $connection = self::getContainer()->get(Connection::class);
        self::assertContains($connection->fetchOne('SELECT ean FROM puzzle WHERE id = ?', [PuzzleFixture::PUZZLE_1000_01]), [null, '']);
    }

    public function testACodeThatIsNoBarcodeIsRefused(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $token = $this->token($browser);

        $browser->request('POST', $this->url(PuzzleFixture::PUZZLE_1000_01), [
            'ean' => '4005556555551',
            '_token' => $token,
        ], server: ['HTTP_ACCEPT' => self::STREAM]);

        $this->assertResponseStatusCodeSame(422);
        self::assertStringContainsString("doesn&#039;t look like a puzzle barcode", (string) $browser->getResponse()->getContent());
    }

    public function testAWrongTokenIsForbidden(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $browser->request('POST', $this->url(PuzzleFixture::PUZZLE_1000_01), ['ean' => PuzzleFixture::EAN_UNKNOWN, '_token' => 'x']);

        $this->assertResponseStatusCodeSame(403);
    }

    private function url(string $puzzleId): string
    {
        return '/en/puzzle/' . $puzzleId . '/scanned-barcode';
    }

    private function token(KernelBrowser $browser): string
    {
        $crawler = $browser->request('GET', self::LIST);

        return (string) $crawler->filter('[data-improvement-scan-token-value]')->attr('data-improvement-scan-token-value');
    }
}
