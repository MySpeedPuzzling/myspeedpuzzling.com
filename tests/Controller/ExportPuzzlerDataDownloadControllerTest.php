<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\OverridesFeatureFlagEnv;
use SpeedPuzzling\Web\Tests\PuzzleChessGameSeeding;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

final class ExportPuzzlerDataDownloadControllerTest extends WebTestCase
{
    use OverridesFeatureFlagEnv;

    protected function tearDown(): void
    {
        $this->restoreFeatureFlagEnv();
        parent::tearDown();
    }

    public function testAnonymousUserIsRedirectedToLogin(): void
    {
        $browser = self::createClient();
        $browser->request('GET', '/en/export-puzzler-data/' . PlayerFixture::PLAYER_REGULAR . '/download/json');
        $this->assertResponseRedirects();
    }

    public function testDownloadJsonReturnsCorrectContentType(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $browser->request('GET', '/en/export-puzzler-data/' . PlayerFixture::PLAYER_REGULAR . '/download/json');
        $this->assertResponseIsSuccessful();
        $this->assertResponseHeaderSame('Content-Type', 'application/json');
        $this->assertStringContainsString('attachment', $browser->getResponse()->headers->get('Content-Disposition') ?? '');
        $this->assertStringContainsString('no-store', $browser->getResponse()->headers->get('Cache-Control') ?? '');
    }

    public function testDownloadXlsxReturnsCorrectContentType(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $browser->request('GET', '/en/export-puzzler-data/' . PlayerFixture::PLAYER_REGULAR . '/download/xlsx');
        $this->assertResponseIsSuccessful();
        $this->assertResponseHeaderSame('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $this->assertStringContainsString('attachment', $browser->getResponse()->headers->get('Content-Disposition') ?? '');
    }

    public function testDownloadCsvReturnsCorrectContentType(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $browser->request('GET', '/en/export-puzzler-data/' . PlayerFixture::PLAYER_REGULAR . '/download/csv');
        $this->assertResponseIsSuccessful();
        $contentType = $browser->getResponse()->headers->get('Content-Type') ?? '';
        $this->assertStringContainsString('text/csv', $contentType);
        $this->assertStringContainsString('attachment', $browser->getResponse()->headers->get('Content-Disposition') ?? '');
    }

    public function testDownloadXmlReturnsCorrectContentType(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $browser->request('GET', '/en/export-puzzler-data/' . PlayerFixture::PLAYER_REGULAR . '/download/xml');
        $this->assertResponseIsSuccessful();
        $this->assertResponseHeaderSame('Content-Type', 'application/xml');
        $this->assertStringContainsString('attachment', $browser->getResponse()->headers->get('Content-Disposition') ?? '');
    }

    public function testInvalidFormatReturns404(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $browser->request('GET', '/en/export-puzzler-data/' . PlayerFixture::PLAYER_REGULAR . '/download/pdf');
        $this->assertResponseStatusCodeSame(404);
    }

    public function testCannotDownloadOtherPlayerData(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $browser->request('GET', '/en/export-puzzler-data/' . PlayerFixture::PLAYER_ADMIN . '/download/json');
        $this->assertResponseStatusCodeSame(403);
    }

    /**
     * Kept games of puzzle chess come after the results, and a file without them is byte for byte what it was
     */
    public function testKeptGamesOfPuzzleChess(): void
    {
        $without = $this->downloads('everybody');
        $bus = self::getContainer()->get(MessageBusInterface::class);
        PuzzleChessGameSeeding::withoutTheBlockOfThePrivatePlayer(self::getContainer()->get(Connection::class));
        $gameId = PuzzleChessGameSeeding::kept($bus, PlayerFixture::PLAYER_REGULAR_USER_ID, [['name' => '=Ann'], PlayerFixture::PLAYER_REGULAR], [PlayerFixture::PLAYER_PRIVATE], PuzzleFixture::PUZZLE_500_01);
        $with = $this->downloads('everybody');

        $json = json_decode($with['json'], true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($json);
        $last = array_pop($json);
        self::assertSame(json_decode($without['json'], true, flags: JSON_THROW_ON_ERROR), $json);
        self::assertIsArray($last);
        $games = $last['puzzle_chess_games'] ?? null;
        self::assertIsArray($games);
        self::assertCount(1, $games);
        self::assertIsArray($games[0]);
        self::assertSame(['=Ann, ' . PlayerFixture::PLAYER_REGULAR_NAME, 'another puzzler', 65, 40, 'other_side', null], array_values(array_intersect_key($games[0], array_flip(['my_side', 'other_side', 'my_side_seconds', 'other_side_seconds', 'winner', 'result_id']))));
        self::assertSame($gameId, $games[0]['game_id']);

        $xml = simplexml_load_string($with['xml']);
        self::assertNotFalse($xml);
        self::assertSame($gameId, (string) $xml->puzzle_chess_games->game->game_id);

        $book = $this->workbook($with['xlsx']);
        self::assertCount(1, $this->workbook($without['xlsx'])->getSheetNames());
        self::assertSame('puzzle_chess_games', $book->getSheetNames()[1] ?? null);
        self::assertSame(0, $book->getActiveSheetIndex());
        $cell = $book->getSheet(1)->getCell('H2');
        self::assertSame('=Ann, ' . PlayerFixture::PLAYER_REGULAR_NAME, $cell->getValue());
        self::assertFalse($cell->isFormula());

        $line = 'data-testid="export-puzzle-chess"';
        self::assertStringContainsString($line, $with['page']);
        self::assertStringNotContainsString($line, $without['page']);

        // One list is all a CSV has room for
        self::assertSame($without['csv'], $with['csv']);

        // Switched off, nothing says that there is such a thing
        $off = $this->downloads('nobody');
        self::assertSame([$without['json'], $without['xml'], $without['csv']], [$off['json'], $off['xml'], $off['csv']]);
        self::assertStringNotContainsString($line, $off['page']);
    }

    /**
     * The files, and the page they are downloaded from
     *
     * @return array<string, string>
     */
    private function downloads(string $setting): array
    {
        $this->overrideFeatureFlagEnvValue('PUZZLE_CHESS', $setting);
        self::ensureKernelShutdown();
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $browser->request('GET', '/en/export-puzzler-data/' . PlayerFixture::PLAYER_REGULAR);
        self::assertResponseIsSuccessful();
        $contents = ['page' => (string) $browser->getResponse()->getContent()];

        foreach (['json', 'xml', 'csv', 'xlsx'] as $format) {
            $browser->request('GET', '/en/export-puzzler-data/' . PlayerFixture::PLAYER_REGULAR . '/download/' . $format);
            self::assertResponseIsSuccessful();
            $contents[$format] = (string) $browser->getResponse()->getContent();
        }

        return $contents;
    }

    private function workbook(string $content): Spreadsheet
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'export_test_');

        try {
            file_put_contents($file, $content);

            return IOFactory::createReader('Xlsx')->load($file);
        } finally {
            unlink($file);
        }
    }
}
