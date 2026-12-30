<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Symfony\Component\DomCrawler\Crawler;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class ReportDuplicatePuzzleControllerTest extends WebTestCase
{
    public function testTheReporterMaySayWhichLanguageEachNameIsIn(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', '/en/puzzle/' . PuzzleFixture::PUZZLE_1000_04 . '/suggest-change?tab=report');
        self::assertResponseIsSuccessful();

        $form = $crawler->filter('form[name="report_duplicate_puzzle_form"]')->form();
        $form['report_duplicate_puzzle_form[duplicatePuzzleUrl]'] = 'https://myspeedpuzzling.com/en/puzzle/' . PuzzleFixture::PUZZLE_1000_05;
        $form['report_duplicate_puzzle_form[sourceNameLanguage]'] = 'cs';
        $form['report_duplicate_puzzle_form[duplicateNameLanguage]'] = 'de';
        $browser->submit($form);

        self::assertResponseRedirects('/en/puzzle/' . PuzzleFixture::PUZZLE_1000_04);

        $languages = self::getContainer()->get(Connection::class)->fetchOne(
            'SELECT reported_name_languages FROM puzzle_merge_request WHERE source_puzzle_id = :puzzleId',
            ['puzzleId' => PuzzleFixture::PUZZLE_1000_04],
        );
        self::assertIsString($languages);
        self::assertSame([
            PuzzleFixture::PUZZLE_1000_04 => 'cs',
            PuzzleFixture::PUZZLE_1000_05 => 'de',
        ], json_decode($languages, true));
    }

    public function testTheLanguagesAreOptional(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', '/en/puzzle/' . PuzzleFixture::PUZZLE_1000_04 . '/suggest-change?tab=report');
        $form = $crawler->filter('form[name="report_duplicate_puzzle_form"]')->form();
        $form['report_duplicate_puzzle_form[duplicatePuzzleUrl]'] = PuzzleFixture::PUZZLE_1000_05;
        $browser->submit($form);

        self::assertResponseRedirects('/en/puzzle/' . PuzzleFixture::PUZZLE_1000_04);

        $languages = self::getContainer()->get(Connection::class)->fetchOne(
            'SELECT reported_name_languages FROM puzzle_merge_request WHERE source_puzzle_id = :puzzleId',
            ['puzzleId' => PuzzleFixture::PUZZLE_1000_04],
        );
        self::assertIsString($languages);
        self::assertSame([], json_decode($languages, true));
    }

    public function testAReportOfThePuzzleItselfComesBackWithTheReasonAndEverythingChosen(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', '/en/puzzle/' . PuzzleFixture::PUZZLE_1000_04 . '/suggest-change?tab=report');
        $form = $crawler->filter('form[name="report_duplicate_puzzle_form"]')->form();
        // The puzzle itself is no duplicate of itself
        $form['report_duplicate_puzzle_form[duplicatePuzzleUrl]'] = PuzzleFixture::PUZZLE_1000_04;
        $form['report_duplicate_puzzle_form[sourceNameLanguage]'] = 'cs';
        $crawler = $browser->submit($form);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('form[name="report_duplicate_puzzle_form"] .field-legend', 'One of the two is enough');
        self::assertSelectorNotExists('form[name="report_duplicate_puzzle_form"] :is(.field-star, .field-optional)');
        self::assertSelectorTextContains('form[name="report_duplicate_puzzle_form"]', 'You cannot report a puzzle as a duplicate of itself');
        self::assertSame(PuzzleFixture::PUZZLE_1000_04, $crawler->filter('input[name="report_duplicate_puzzle_form[duplicatePuzzleUrl]"]')->attr('value'));
        self::assertSame('cs', $crawler->filter('select[name="report_duplicate_puzzle_form[sourceNameLanguage]"] option[selected]')->attr('value'));
        self::assertFalse(self::getContainer()->get(Connection::class)->fetchOne(
            'SELECT id FROM puzzle_merge_request WHERE source_puzzle_id = :puzzleId',
            ['puzzleId' => PuzzleFixture::PUZZLE_1000_04],
        ), 'Nothing is filed');
    }

    public function testAPickedPuzzleComesBackWithItsOptionWhenTheReportIsRefused(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $crawler = $browser->request('GET', '/en/puzzle/' . PuzzleFixture::PUZZLE_1000_04 . '/suggest-change?tab=report');
        $form = $crawler->filter('form[name="report_duplicate_puzzle_form"]')->form();
        // A picked puzzle plus an address too long for the field: refused, the pick must survive
        $form['report_duplicate_puzzle_form[selectedPuzzleId]'] = PuzzleFixture::PUZZLE_1000_05;
        $form['report_duplicate_puzzle_form[duplicatePuzzleUrl]'] = str_repeat('x', 501);
        $crawler = $browser->submit($form);

        self::assertResponseStatusCodeSame(422);
        $picker = $crawler->filter('input[name="report_duplicate_puzzle_form[selectedPuzzleId]"]');
        self::assertSame(PuzzleFixture::PUZZLE_1000_05, $picker->attr('value'));
        $option = json_decode((string) $picker->attr('data-selected-option'), true);
        self::assertIsArray($option);
        self::assertSame(PuzzleFixture::PUZZLE_1000_05, $option['value']);
    }

    /**
     * `?ean=…&other=…` ("Is it the same puzzle?" after a scanned barcode): the other puzzle is picked, its option along - only a
     * puzzle that has the barcode, never the page's own.
     */
    public function testTheWindowOpensWithThePuzzleOfTheScannedBarcode(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $field = static fn (string $puzzleId, string $ean, string $other): Crawler => $browser
            ->request('GET', "/en/puzzle/{$puzzleId}/suggest-change?tab=report&ean={$ean}&other={$other}")
            ->filter('input[name="report_duplicate_puzzle_form[selectedPuzzleId]"]');

        $picked = $field(PuzzleFixture::PUZZLE_1000_04, PuzzleFixture::EAN_SHARED_4000_5000, PuzzleFixture::PUZZLE_5000);
        self::assertSame(PuzzleFixture::PUZZLE_5000, $picked->attr('value'));
        self::assertStringContainsString('"value":"' . PuzzleFixture::PUZZLE_5000 . '"', (string) $picked->attr('data-selected-option'));

        foreach (
            [
            'its own barcode' => [PuzzleFixture::PUZZLE_300, PuzzleFixture::EAN_PUZZLE_300, PuzzleFixture::PUZZLE_300],
            'another barcode' => [PuzzleFixture::PUZZLE_1000_04, PuzzleFixture::EAN_PUZZLE_300, PuzzleFixture::PUZZLE_5000],
            'no barcode' => [PuzzleFixture::PUZZLE_1000_04, 'no%20barcode', PuzzleFixture::PUZZLE_300],
            'no puzzle' => [PuzzleFixture::PUZZLE_1000_04, PuzzleFixture::EAN_PUZZLE_300, ''],
            ] as $case => [$puzzleId, $ean, $other]
        ) {
            self::assertSame('', (string) $field($puzzleId, $ean, $other)->attr('value'), $case);
        }
    }

    public function testAReportIsTakenWhileAChangeWaits(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        // PuzzleReportFixture: PUZZLE_500_01 has a waiting change of its EAN and a waiting report with PUZZLE_500_02
        $this->report($browser, PuzzleFixture::PUZZLE_500_01, PuzzleFixture::PUZZLE_500_03);

        self::assertResponseRedirects('/en/puzzle/' . PuzzleFixture::PUZZLE_500_01);
        self::assertSame(1, $this->pendingReportsFrom(PuzzleFixture::PUZZLE_500_01, PuzzleFixture::PUZZLE_500_03));
    }

    public function testTheSamePuzzlesReportedAgainAreNotFiledTwiceAndTheReporterIsThanked(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $before = $this->pendingReports();

        // The report PUZZLE_500_01 + PUZZLE_500_02 waits - now the other way round, from the page and from the window
        $crawler = $this->report($browser, PuzzleFixture::PUZZLE_500_02, PuzzleFixture::PUZZLE_500_01);
        self::assertStringContainsString('We are already checking whether this is the same puzzle as Puzzle 1.', $crawler->filter('#report-pane [data-testid="reported-same"]')->text());
        self::assertResponseRedirects('/en/puzzle/' . PuzzleFixture::PUZZLE_500_02);
        $browser->followRedirect();
        self::assertStringContainsString('This is reported already and we are checking it. Thank you!', (string) $browser->getResponse()->getContent());

        $this->report($browser, PuzzleFixture::PUZZLE_500_02, PuzzleFixture::PUZZLE_500_01, ['HTTP_TURBO_FRAME' => 'modal-frame', 'HTTP_ACCEPT' => 'text/vnd.turbo-stream.html']);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('This is reported already and we are checking it. Thank you!', (string) $browser->getResponse()->getContent());

        self::assertSame($before, $this->pendingReports());
    }

    /**
     * @param array<string, string> $server
     *
     * @return Crawler the form as it was before sending
     */
    private function report(KernelBrowser $browser, string $puzzleId, string $duplicateId, array $server = []): Crawler
    {
        $crawler = $browser->request('GET', '/en/puzzle/' . $puzzleId . '/suggest-change?tab=report');
        self::assertResponseIsSuccessful();
        $form = $crawler->filter('form[name="report_duplicate_puzzle_form"]')->form();
        $form['report_duplicate_puzzle_form[duplicatePuzzleUrl]'] = $duplicateId;
        $browser->submit($form, serverParameters: $server);

        return $crawler;
    }

    private function pendingReports(): int
    {
        $count = self::getContainer()->get(Connection::class)->fetchOne("SELECT COUNT(*) FROM puzzle_merge_request WHERE status = 'pending'");
        self::assertIsInt($count);

        return $count;
    }

    private function pendingReportsFrom(string $puzzleId, string $duplicateId): int
    {
        $count = self::getContainer()->get(Connection::class)->fetchOne(
            "SELECT COUNT(*) FROM puzzle_merge_request WHERE status = 'pending' AND source_puzzle_id = :id AND reported_duplicate_puzzle_ids::jsonb @> :other::jsonb",
            ['id' => $puzzleId, 'other' => json_encode([$duplicateId], JSON_THROW_ON_ERROR)],
        );
        self::assertIsInt($count);

        return $count;
    }
}
