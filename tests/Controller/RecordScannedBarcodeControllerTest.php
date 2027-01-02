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
 * docs/features/barcode-scanner/scan-misses.md: a search screen's scanner reports each code it read; the server records the
 * misses of signed-in players only, after the response, and always answers 204.
 */
final class RecordScannedBarcodeControllerTest extends WebTestCase
{
    private const array SAME_ORIGIN = ['HTTP_ORIGIN' => 'http://localhost'];

    public function testASignedInPlayersMissIsRecorded(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $this->report($browser, PuzzleFixture::EAN_UNKNOWN);
        self::assertResponseStatusCodeSame(204);
        // A code of the catalogue is no miss
        $this->report($browser, PuzzleFixture::EAN_PUZZLE_300);
        self::assertResponseStatusCodeSame(204);

        self::assertSame(
            [['ean' => PuzzleFixture::EAN_UNKNOWN, 'surface' => 'global_search', 'input' => 'camera', 'player_id' => PlayerFixture::PLAYER_REGULAR]],
            $this->rows($browser),
        );
    }

    public function testAGuestAndAForeignPageRecordNothing(): void
    {
        $browser = self::createClient();

        $this->report($browser, PuzzleFixture::EAN_UNKNOWN);
        self::assertResponseStatusCodeSame(204);

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        // What a browser sends for another site's page (the test browser would add its own last URL as the Referer)
        $this->report($browser, PuzzleFixture::EAN_UNKNOWN, ['HTTP_ORIGIN' => 'https://evil.example', 'HTTP_SEC_FETCH_SITE' => 'cross-site']);
        self::assertResponseStatusCodeSame(204);

        self::assertSame([], $this->rows($browser));
    }

    public function testTheEanLookupRecordsItsMissWithTheScreen(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $browser->request('GET', '/en/puzzle-by-ean-search/' . PuzzleFixture::EAN_UNKNOWN . '?surface=report_duplicate');
        self::assertResponseIsSuccessful();
        $browser->request('GET', '/en/puzzle-by-ean-search/' . PuzzleFixture::EAN_PUZZLE_300 . '?surface=report_duplicate');
        self::assertResponseIsSuccessful();

        self::assertSame(
            [['ean' => PuzzleFixture::EAN_UNKNOWN, 'surface' => 'report_duplicate', 'input' => null, 'player_id' => PlayerFixture::PLAYER_REGULAR]],
            $this->rows($browser),
        );
    }

    public function testANumberTypedInTheAddFormIsRecordedAsTyped(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $browser->request('GET', '/en/puzzle-by-ean-search/' . PuzzleFixture::EAN_UNKNOWN . '?surface=time_form&input=typed');
        self::assertResponseIsSuccessful();

        self::assertSame(
            [['ean' => PuzzleFixture::EAN_UNKNOWN, 'surface' => 'time_form', 'input' => 'typed', 'player_id' => PlayerFixture::PLAYER_REGULAR]],
            $this->rows($browser),
        );
    }

    public function testANumberTypedIntoTheAddFormsCodeFieldIsNoMissedScan(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $browser->request('GET', '/en/puzzle-by-ean-search/' . PuzzleFixture::EAN_UNKNOWN . '?surface=time_form&quiet=1');

        self::assertResponseIsSuccessful();
        self::assertSame(['puzzles' => [], 'brands' => [], 'ean' => PuzzleFixture::EAN_UNKNOWN, 'correctedEan' => null], json_decode((string) $browser->getResponse()->getContent(), true));
        self::assertSame([], $this->rows($browser));
    }

    /**
     * @param array<string, string> $server
     */
    private function report(KernelBrowser $browser, string $ean, array $server = self::SAME_ORIGIN): void
    {
        $browser->request('POST', '/scanned-barcode', [
            'ean' => $ean,
            'surface' => 'global_search',
            'input' => 'camera',
            '_token' => 'csrf-token',
        ], server: $server);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function rows(KernelBrowser $browser): array
    {
        return $browser->getContainer()->get(Connection::class)
            ->fetchAllAssociative('SELECT ean, surface, input, player_id FROM ean_scan_miss ORDER BY scanned_at, id');
    }
}
