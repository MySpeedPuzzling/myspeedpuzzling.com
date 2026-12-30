<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\LinkEanToPuzzle;
use SpeedPuzzling\Web\Message\SubmitPuzzleMergeRequest;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleSolvingTimeFixture;
use SpeedPuzzling\Web\Tests\QueryCountAssertions;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * "The barcode is missing. Got the box? Scan it" after a saved result (docs/features/puzzles-needing-improvement.md
 * "After a saved result"): only for whoever saved it, while the box is still at hand.
 */
final class ResultBarcodeLineTest extends WebTestCase
{
    use QueryCountAssertions;

    private const string LINE = '#improvement-hint-' . PuzzleFixture::PUZZLE_UNAPPROVED;
    private const string STREAM = 'text/vnd.turbo-stream.html, text/html';

    public function testAPuzzleJustAddedAsksForItsBarcodeAndTheScanTakesTheLineAway(): void
    {
        $browser = $this->browserWithAFreshResult();

        $this->startCountingQueries($browser);
        $crawler = $browser->request('GET', '/en/time-added/' . PuzzleSolvingTimeFixture::TIME_08);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $this->barcodeStatements($browser), 'one statement asks for it');

        // Right under "What next", the puzzle page's own line and window
        self::assertCount(1, $crawler->filter('.rp-next + .rp-misses ' . self::LINE));
        self::assertCount(1, $crawler->filter('[data-controller~="improvement-scan"] #improvement-scan-window [data-testid="type-instead"]'));
        self::assertCount(0, $crawler->filter(self::LINE . ' .btn'), 'no button beside Share');
        self::assertSame(['card' => '1', 'return' => '/en/time-added/' . PuzzleSolvingTimeFixture::TIME_08], $this->scanParameters($crawler), 'a barcode of another puzzle asks whether it is the same one, and this page stays');

        // A computer opens the form at the field - also for a puzzle nobody approved yet
        $browser->request('GET', (string) $crawler->filter(self::LINE . ' a')->attr('href'), server: ['HTTP_TURBO_FRAME' => 'modal-frame']);
        self::assertResponseIsSuccessful();

        $browser->request('POST', '/en/puzzle/' . PuzzleFixture::PUZZLE_UNAPPROVED . '/scanned-barcode', [
            'ean' => PuzzleFixture::EAN_UNKNOWN,
            '_token' => $crawler->filter('[data-improvement-scan-token-value]')->attr('data-improvement-scan-token-value'),
        ], server: ['HTTP_ACCEPT' => self::STREAM]);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('action="remove" target="' . substr(self::LINE, 1) . '"', (string) $browser->getResponse()->getContent());
        self::assertSame(PuzzleFixture::EAN_UNKNOWN, $this->database()->fetchOne('SELECT ean FROM puzzle WHERE id = ?', [PuzzleFixture::PUZZLE_UNAPPROVED]));

        self::assertFalse($this->isShown($browser), 'it has a barcode now');
    }

    public function testTheLineStandsAfterARelaxToo(): void
    {
        $browser = $this->browserWithAFreshResult();
        $this->database()->executeStatement('UPDATE puzzle_solving_time SET seconds_to_solve = NULL WHERE id = ?', [PuzzleSolvingTimeFixture::TIME_08]);

        $crawler = $browser->request('GET', '/en/tracking-added/' . PuzzleSolvingTimeFixture::TIME_08);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('.rp-next + div ' . self::LINE));
        self::assertSame(['card' => '1', 'return' => '/en/tracking-added/' . PuzzleSolvingTimeFixture::TIME_08], $this->scanParameters($crawler));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideOtherResults(): iterable
    {
        $now = TestClock::now();

        yield 'finished three days before it was saved' => [sprintf("UPDATE puzzle_solving_time SET finished_at = '%s'", $now->modify('-3 days')->format('Y-m-d H:i:s'))];
        yield 'saved three days ago' => [sprintf("UPDATE puzzle_solving_time SET finished_at = '%1\$s', tracked_at = '%1\$s'", $now->modify('-3 days')->format('Y-m-d H:i:s'))];
        yield 'nobody knows the day' => ['UPDATE puzzle_solving_time SET finished_at = NULL'];
        yield 'only the month is known' => ["UPDATE puzzle_solving_time SET finished_at_precision = 'month'"];
        yield 'somebody else saved it' => [sprintf("UPDATE puzzle_solving_time SET player_id = '%s'", PlayerFixture::PLAYER_WITH_STRIPE)];
        yield 'the event saved it' => ["UPDATE puzzle_solving_time SET created_via = 'event_import'"];
    }

    /** The statement is not even asked */
    #[DataProvider('provideOtherResults')]
    public function testAResultWithoutTheBoxAtHandAsksNothing(string $change): void
    {
        $browser = $this->browserWithAFreshResult();
        $this->database()->executeStatement($change . ' WHERE id = ?', [PuzzleSolvingTimeFixture::TIME_08]);

        $this->startCountingQueries($browser);
        self::assertFalse($this->isShown($browser));
        self::assertSame([], $this->barcodeStatements($browser));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideOtherPuzzles(): iterable
    {
        $later = TestClock::now()->modify('+1 day')->format('Y-m-d H:i:s');

        yield 'it has a barcode' => ["UPDATE puzzle SET ean = '4005556147090'"];
        yield 'the box has none' => [sprintf("UPDATE puzzle SET ean_absent_confirmed_at = '%s'", TestClock::now()->format('Y-m-d H:i:s'))];
        yield 'a secret puzzle' => [sprintf("UPDATE puzzle SET hide_until = '%1\$s', hide_image_until = '%1\$s'", $later)];
        yield 'a secret picture' => [sprintf("UPDATE puzzle SET hide_image_until = '%s'", $later)];
    }

    #[DataProvider('provideOtherPuzzles')]
    public function testAPuzzleThatMissesNothingOrIsSecretAsksNothing(string $change): void
    {
        $browser = $this->browserWithAFreshResult();
        $this->database()->executeStatement($change . ' WHERE id = ?', [PuzzleFixture::PUZZLE_UNAPPROVED]);

        self::assertFalse($this->isShown($browser));
    }

    public function testNothingIsAskedWhileASuggestionWaits(): void
    {
        $browser = $this->browserWithAFreshResult();
        self::getContainer()->get(MessageBusInterface::class)->dispatch(
            new LinkEanToPuzzle(PuzzleFixture::PUZZLE_UNAPPROVED, PlayerFixture::PLAYER_WITH_STRIPE, PuzzleFixture::EAN_UNKNOWN, proposeOnly: true),
        );

        self::assertFalse($this->isShown($browser));
    }

    /** "Is it the same puzzle?" was answered with yes: nobody is asked again */
    public function testNothingIsAskedWhileTheReportOfADuplicateWaits(): void
    {
        $browser = $this->browserWithAFreshResult();
        self::getContainer()->get(MessageBusInterface::class)->dispatch(
            new SubmitPuzzleMergeRequest(Uuid::uuid7()->toString(), PuzzleFixture::PUZZLE_UNAPPROVED, PlayerFixture::PLAYER_REGULAR, [PuzzleFixture::PUZZLE_300]),
        );

        self::assertFalse($this->isShown($browser));
    }

    /** Solved yesterday, saved just now, a puzzle added with it: no barcode, nobody approved it yet */
    private function browserWithAFreshResult(): KernelBrowser
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $this->database()->executeStatement(
            'UPDATE puzzle_solving_time SET puzzle_id = :puzzle, finished_at = :finished, tracked_at = :saved WHERE id = :id',
            [
                'puzzle' => PuzzleFixture::PUZZLE_UNAPPROVED,
                'finished' => TestClock::now()->modify('-1 day')->format('Y-m-d H:i:s'),
                'saved' => TestClock::now()->format('Y-m-d H:i:s'),
                'id' => PuzzleSolvingTimeFixture::TIME_08,
            ],
        );

        return $browser;
    }

    /**
     * What the scan sends along in its address
     *
     * @return array<array-key, mixed>
     */
    private function scanParameters(Crawler $page): array
    {
        parse_str((string) parse_url((string) $page->filter('[data-improvement-scan-url-value]')->attr('data-improvement-scan-url-value'), PHP_URL_QUERY), $parameters);

        return $parameters;
    }

    private function isShown(KernelBrowser $browser): bool
    {
        $crawler = $browser->request('GET', '/en/time-added/' . PuzzleSolvingTimeFixture::TIME_08);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('.rp-next'));

        return $crawler->filter('[data-testid="improvement-hint"], .rp-misses, #improvement-scan-window')->count() > 0;
    }

    /**
     * @return list<string>
     */
    private function barcodeStatements(KernelBrowser $browser): array
    {
        return array_values(array_filter($this->executedSql($browser), static fn (string $sql): bool => str_contains($sql, 'ean_absent_confirmed_at IS NULL')));
    }

    private function database(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
