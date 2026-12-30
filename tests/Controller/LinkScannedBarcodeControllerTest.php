<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Message\LinkEanToPuzzle;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\Services\SamePuzzle\JustAddedPuzzleSeeding;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * "Scan barcode" on "Puzzles needing improvement" (docs/features/puzzles-needing-improvement.md "Scan the barcodes of
 * your puzzles"). PLAYER_REGULAR's collections hold PUZZLE_1000_01 and PUZZLE_1000_02 without an EAN, and PUZZLE_500_01
 * without one but with an EAN suggestion waiting for review.
 */
final class LinkScannedBarcodeControllerTest extends WebTestCase
{
    use JustAddedPuzzleSeeding;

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

    /**
     * On the puzzle's page the line turns into a card: the puzzle that has the barcode, "Is it the same puzzle?" and two answers.
     * "Yes" opens a short window with the two, and only the player sends it. The list keeps its message.
     * A puzzle another player picked for the same code is no answer here, and its suggestion stays with the moderators.
     */
    public function testThePuzzlePageAsksWhetherItIsTheSamePuzzle(): void
    {
        $browser = self::createClient();
        self::getContainer()->get(MessageBusInterface::class)->dispatch(
            new LinkEanToPuzzle(PuzzleFixture::PUZZLE_1000_01, PlayerFixture::PLAYER_WITH_STRIPE, PuzzleFixture::EAN_PUZZLE_300, proposeOnly: true),
        );
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $card = $this->cardAfterAScan($browser, PuzzleFixture::EAN_PUZZLE_300);
        self::assertSame('This barcode already belongs to another puzzle.', $card->filter('.card p')->first()->text());
        self::assertSame(['Puzzle 11'], $card->filter('.puzzle-row-name')->each(static fn (Crawler $name): string => $name->text()));
        self::assertStringContainsString("300\u{00A0}pieces", $card->filter('.puzzle-row-meta')->text());
        self::assertStringContainsString('Is it the same puzzle?', $card->text());
        self::assertStringNotContainsString('Picked by another player', $card->text());
        self::assertSame(['yes' => 'Yes, the same', 'no' => 'No, a different one'], array_column($card->filter('[data-action="same-puzzle#answer"]')->each(
            static fn (Crawler $answer): array => [$answer->attr('data-same-puzzle-answer-param'), $answer->text()],
        ), 1, 0));

        $yes = $card->filter('a[data-turbo-frame="modal-frame"][data-same-puzzle-answer-param="yes"]');
        self::assertSame('/en/puzzle/' . PuzzleFixture::PUZZLE_9000 . '/same-puzzle?ean=' . PuzzleFixture::EAN_PUZZLE_300 . '&other=' . PuzzleFixture::PUZZLE_300, $yes->attr('href'));
        self::assertCount(0, $card->filter('form'), 'not theirs to join');

        // After "No" the sentence stays, and the way to scan the right box or to type its number
        $after = $card->filter('.puzzle-misses[hidden][data-same-puzzle-target="after"]');
        self::assertSame('This barcode already belongs to another puzzle. Scan again Add it', $after->text());
        self::assertSame(PuzzleFixture::PUZZLE_9000, $after->filter('button[data-action="improvement-scan#open"]')->attr('data-puzzle-id'));
        $typeLink = $after->filter('a[data-improvement-scan-target="typeLink"][href$="/suggest-change?field=ean"]');
        self::assertStringNotContainsString('d-lg-inline', (string) $typeLink->attr('class'), 'no "Add it" on a computer: it would read as this barcode');

        // The short window, and the same one in the page: it opens with the tap
        $browser->request('GET', (string) $yes->attr('href'), server: ['HTTP_TURBO_FRAME' => 'modal-frame']);
        $this->assertResponseIsSuccessful();
        $window = $browser->getCrawler();
        self::assertSame('The same puzzle twice', $window->filter('.modal-title')->text());
        self::assertSame(['On this page', 'Has this barcode'], $window->filter('.two-puzzles-which')->each(static fn (Crawler $which): string => $which->text()));
        self::assertSame(['Puzzle 19', 'Puzzle 11'], $window->filter('.two-puzzles-name')->each(static fn (Crawler $name): string => $name->text()));
        self::assertSame($window->filter('.modal-body')->html(), $card->filter('#' . $yes->attr('data-window-waiting') . ', [data-modal-size] .modal-body')->last()->html());

        $form = $window->filter('form')->form();
        $browser->submit($form, serverParameters: ['HTTP_TURBO_FRAME' => 'modal-frame', 'HTTP_ACCEPT' => self::STREAM]);
        $this->assertResponseIsSuccessful();
        self::assertStringContainsString('Sent. A moderator will compare them. Thank you!', (string) $browser->getResponse()->getContent());
        self::assertStringContainsString('action="remove" target="improvement-hint-' . PuzzleFixture::PUZZLE_9000 . '"', (string) $browser->getResponse()->getContent());
        self::assertSame(1, self::getContainer()->get(Connection::class)->fetchOne('SELECT count(*) FROM puzzle_merge_request WHERE source_puzzle_id = ? AND reporter_id = ? AND scanned_ean = ?', [PuzzleFixture::PUZZLE_9000, PlayerFixture::PLAYER_REGULAR, PuzzleFixture::EAN_PUZZLE_300]));
        self::assertSame('pending', self::getContainer()->get(Connection::class)->fetchOne('SELECT status FROM puzzle_change_request WHERE puzzle_id = ? AND proposed_ean = ?', [PuzzleFixture::PUZZLE_1000_01, PuzzleFixture::EAN_PUZZLE_300]));
    }

    /**
     * Several puzzles have the barcode: each row is the answer and opens the report with that puzzle picked.
     */
    public function testEveryPuzzleWithTheBarcodeIsAnAnswer(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $card = $this->cardAfterAScan($browser, PuzzleFixture::EAN_SHARED_4000_5000);
        self::assertStringContainsString('already belongs to other puzzles. Is it one of these?', $card->text());
        $rows = $card->filter('[data-same-puzzle-answer-param="yes"] li a[data-turbo-frame="modal-frame"]');
        self::assertEqualsCanonicalizing(['Puzzle 16', 'Puzzle 17'], $rows->each(static fn (Crawler $row): string => $row->text()));
        self::assertSame(['No, none of these'], $card->filter('.card .btn')->each(static fn (Crawler $answer): string => $answer->text()));

        $picked = $rows->each(static fn (Crawler $row): string => $browser->request('GET', (string) $row->attr('href'), server: ['HTTP_TURBO_FRAME' => 'modal-frame'])->filter('.two-puzzles-name')->last()->text());
        self::assertEqualsCanonicalizing(['Puzzle 16', 'Puzzle 17'], $picked);
    }

    /**
     * Of the player who has just added the puzzle "Yes" joins the two at once: the page comes again with the older one.
     */
    public function testTheirOwnNewPuzzleIsJoinedAtOnce(): void
    {
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);
        $this->seedJustAddedPuzzle($database);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $card = $this->cardAfterAScan($browser, PuzzleFixture::EAN_PUZZLE_300, self::NEW_PUZZLE, '/en/my-page?a=1');
        $yes = $card->filter('button[data-same-puzzle-answer-param="yes"]');
        $form = $card->filter('form#' . $yes->attr('form'));
        self::assertSame('replace', $form->attr('data-turbo-action'), 'Back never leads to the puzzle that is gone');
        $fields = array_column($form->filter('input')->each(static fn (Crawler $input): array => [$input->attr('name'), $input->attr('value')]), 1, 0);
        self::assertSame('/en/my-page?a=1', $fields['return'] ?? null);
        $url = (string) $form->attr('action');

        // Somebody used it between the scan and the tap: the card again, with the short window open, nothing sent
        $database->executeStatement('UPDATE puzzle_solving_time SET puzzle_id = ? WHERE id = (SELECT id FROM puzzle_solving_time WHERE player_id = ? LIMIT 1)', [self::NEW_PUZZLE, PlayerFixture::PLAYER_WITH_STRIPE]);
        $browser->request('POST', $url, $fields, server: ['HTTP_ACCEPT' => self::STREAM]);
        $this->assertResponseStatusCodeSame(422);
        $again = $this->cardOf((string) $browser->getResponse()->getContent());
        self::assertSame('true', $again->attr('data-same-puzzle-opens-value'));
        self::assertCount(1, $again->filter('a[data-same-puzzle-target="opens"]'));
        self::assertSame(0, $database->fetchOne('SELECT COUNT(*) FROM puzzle_merge_request WHERE source_puzzle_id = ?', [self::NEW_PUZZLE]));

        $database->executeStatement('UPDATE puzzle_solving_time SET player_id = ? WHERE puzzle_id = ?', [PlayerFixture::PLAYER_REGULAR, self::NEW_PUZZLE]);
        $windowUrl = (string) $again->filter('a[data-same-puzzle-target="opens"]')->attr('href');
        $window = $browser->request('GET', $windowUrl, server: ['HTTP_TURBO_FRAME' => 'modal-frame'])->filter('form')->form();
        $browser->request('POST', $url, $fields, server: ['HTTP_ACCEPT' => self::STREAM]);
        $this->assertResponseRedirects('/en/my-page?a=1', 303);

        // The second tap, without a page that stays: the older puzzle's, with the message
        $browser->request('POST', $url, ['return' => 'https://elsewhere.example/'] + $fields, server: ['HTTP_ACCEPT' => self::STREAM]);
        $this->assertResponseRedirects('/en/puzzle/' . PuzzleFixture::PUZZLE_300, 303);
        self::assertStringContainsString('It is one puzzle now, with your result.', $browser->followRedirect()->filter('body')->text());

        // A window still open somewhere else closes and goes there too, the old address leads there
        $browser->submit($window, serverParameters: ['HTTP_TURBO_FRAME' => 'modal-frame', 'HTTP_ACCEPT' => self::STREAM]);
        self::assertStringContainsString('<turbo-stream action="visit" url="/en/puzzle/' . PuzzleFixture::PUZZLE_300 . '" replace>', (string) $browser->getResponse()->getContent());
        $browser->request('GET', $windowUrl, server: ['HTTP_TURBO_FRAME' => 'modal-frame']);
        $this->assertResponseRedirects('/en/puzzle/' . PuzzleFixture::PUZZLE_300);
        $browser->request('GET', '/en/puzzle/' . self::NEW_PUZZLE);
        $this->assertResponseRedirects('/en/puzzle/' . PuzzleFixture::PUZZLE_300, 301);
    }

    /**
     * What the window is not for: a page of its own, a barcode that is on no such puzzle (any more), another token.
     */
    public function testTheWindowIsOnlyForThePuzzlesOfTheBarcode(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $window = static fn (string $ean, string $other): string => '/en/puzzle/' . PuzzleFixture::PUZZLE_9000 . '/same-puzzle?ean=' . $ean . '&other=' . $other;
        $long = '/en/puzzle/' . PuzzleFixture::PUZZLE_9000 . '/suggest-change?tab=report';

        $browser->request('GET', $window(PuzzleFixture::EAN_PUZZLE_300, PuzzleFixture::PUZZLE_300));
        $this->assertResponseRedirects($long . '&ean=' . PuzzleFixture::EAN_PUZZLE_300 . '&other=' . PuzzleFixture::PUZZLE_300);
        self::assertSame(PuzzleFixture::PUZZLE_300, $browser->followRedirect()->filter('input[name="report_duplicate_puzzle_form[selectedPuzzleId]"]')->attr('value'));

        foreach ([PuzzleFixture::PUZZLE_2000, PuzzleFixture::PUZZLE_9000, 'nothing'] as $other) {
            $browser->request('GET', $window(PuzzleFixture::EAN_PUZZLE_300, $other), server: ['HTTP_TURBO_FRAME' => 'modal-frame']);
            self::assertStringStartsWith($long, (string) $browser->getResponse()->headers->get('Location'), $other);
        }

        foreach (['', '/join'] as $path) {
            $browser->request('POST', '/en/puzzle/' . PuzzleFixture::PUZZLE_9000 . '/same-puzzle' . $path, ['_token' => 'x', 'ean' => PuzzleFixture::EAN_PUZZLE_300, 'other' => PuzzleFixture::PUZZLE_300]);
            $this->assertResponseStatusCodeSame(403);
        }

        self::assertSame(0, self::getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM puzzle_merge_request WHERE scanned_ean IS NOT NULL'));
    }

    private function cardAfterAScan(KernelBrowser $browser, string $ean, string $puzzleId = PuzzleFixture::PUZZLE_9000, null|string $page = null): Crawler
    {
        // A new puzzle asks on the page after its saved result, its own page only once it is approved
        $scanner = $browser->request('GET', '/en/puzzle/' . PuzzleFixture::PUZZLE_9000)->filter('[data-controller~="improvement-scan"]');
        $url = str_replace('__PUZZLE__', $puzzleId, (string) $scanner->attr('data-improvement-scan-url-value'));
        $browser->request('POST', $url . ($page !== null ? '&return=' . rawurlencode($page) : ''), [
            'ean' => $ean,
            '_token' => (string) $scanner->attr('data-improvement-scan-token-value'),
        ], server: ['HTTP_ACCEPT' => self::STREAM]);

        $this->assertResponseStatusCodeSame(422);
        $stream = (string) $browser->getResponse()->getContent();
        self::assertStringContainsString('<turbo-stream action="replace" target="improvement-hint-' . $puzzleId . '"', $stream);
        self::assertStringNotContainsString('floating-message', $stream, 'the card says it, no red message on top');

        return $this->cardOf($stream);
    }

    private function cardOf(string $stream): Crawler
    {
        // A template inside the card is a <div> here: the parser would keep what is in it to itself
        $html = (string) preg_replace(['#</?turbo-stream[^>]*>|^\s*<template>#', '#<template id=#', '#</template>#'], ['', '<div class="window" id=', '</div>'], $stream);

        return new Crawler($html, 'http://localhost/')->filter('[data-testid="improvement-same"]');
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
