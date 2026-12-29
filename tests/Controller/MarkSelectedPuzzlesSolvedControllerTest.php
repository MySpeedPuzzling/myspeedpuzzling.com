<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use SpeedPuzzling\Web\Tests\DataFixtures\CollectionFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\ManufacturerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\MockClock;

/**
 * "Mark as solved…" on the selection bar of the collection pages and the unsolved page
 * (docs/features/collections/bulk-actions.md "Mark as solved"): members on their own pages only.
 */
final class MarkSelectedPuzzlesSolvedControllerTest extends WebTestCase
{
    private const string COLLECTION = '/en/collections/' . CollectionFixture::COLLECTION_PUBLIC . '/selected/mark-solved';
    private const string UNSOLVED = '/en/my-lists/unsolved/selected/mark-solved';
    private const array FRAME = ['HTTP_TURBO_FRAME' => 'modal-frame', 'HTTP_ORIGIN' => 'http://localhost'];
    // Not solved by PLAYER_WITH_STRIPE (in COLLECTION_PUBLIC, on the unsolved page) / solved by them (TIME_27)
    private const string UNSOLVED_PUZZLE = PuzzleFixture::PUZZLE_1000_03;
    private const string SOLVED_PUZZLE = PuzzleFixture::PUZZLE_2000;

    public function testBothBarsOfferIt(): void
    {
        $browser = $this->member();

        $browser->request('GET', '/en/collection/' . CollectionFixture::COLLECTION_PUBLIC);
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('form.collection-selection-bar button[formaction$="/selected/mark-solved"]');

        $browser->request('GET', '/en/unsolved-puzzles/' . PlayerFixture::PLAYER_WITH_STRIPE);
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('form.collection-selection-bar button[formaction="' . self::UNSOLVED . '"]');
    }

    public function testTheBarOpensTheModalWithTheWhenAndCountsWhatIsAlreadySolved(): void
    {
        $browser = $this->member();

        $browser->request('POST', self::COLLECTION, [
            '_token' => 'csrf-token',
            'puzzleIds' => [self::UNSOLVED_PUZZLE, self::SOLVED_PUZZLE],
        ], server: self::FRAME);

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.modal-title', 'Mark one puzzle as solved');
        self::assertSelectorTextContains('.modal-body', 'One of the selected puzzles is already solved');
        self::assertSelectorExists('turbo-frame#modal-frame form[action="' . self::COLLECTION . '"] select[name="when_year"]');
        self::assertSelectorExists('select[name="when_month"]');
        self::assertSelectorExists('select[name="when_day"]');
        self::assertSelectorExists('input[name="confirm"]');
        self::assertSame(0, $this->results(self::UNSOLVED_PUZZLE), 'Opening the modal writes nothing');
    }

    public function testAMemberMarksThemOnACollectionPageAndThePageIsLoadedAgain(): void
    {
        $browser = $this->member();

        $browser->request('POST', self::COLLECTION, [
            '_token' => 'csrf-token',
            'puzzleIds' => [self::UNSOLVED_PUZZLE, self::SOLVED_PUZZLE],
            'confirm' => '1',
            'when_year' => '2021',
            'when_month' => '3',
            'when_day' => '',
        ], server: self::FRAME);

        self::assertResponseIsSuccessful();
        $content = (string) $browser->getResponse()->getContent();
        self::assertStringContainsString('<turbo-stream action="refresh" scroll="preserve">', $content);

        $row = $this->connection()->fetchAssociative(
            'SELECT seconds_to_solve, created_via, finished_at, finished_at_precision FROM puzzle_solving_time WHERE player_id = :player AND puzzle_id = :puzzle',
            ['player' => PlayerFixture::PLAYER_WITH_STRIPE, 'puzzle' => self::UNSOLVED_PUZZLE],
        );
        self::assertSame(['seconds_to_solve' => null, 'created_via' => 'bulk', 'finished_at' => '2021-03-01 00:00:00', 'finished_at_precision' => 'month'], $row);
        self::assertSame(1, $this->results(self::SOLVED_PUZZLE), 'A puzzle already solved gets no second result');

        $browser->request('GET', '/en/collection/' . CollectionFixture::COLLECTION_PUBLIC);
        self::assertSelectorTextContains('body', 'One puzzle marked as solved. One was already solved.');
    }

    public function testTheUnsolvedPageMarksThemWithoutADate(): void
    {
        $browser = $this->member();

        $browser->request('POST', self::UNSOLVED, [
            '_token' => 'csrf-token',
            'puzzleIds' => [self::UNSOLVED_PUZZLE],
            'confirm' => '1',
        ], server: self::FRAME);

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('<turbo-stream action="refresh" scroll="preserve">', (string) $browser->getResponse()->getContent());

        $row = $this->connection()->fetchAssociative(
            'SELECT created_via, finished_at, finished_at_precision FROM puzzle_solving_time WHERE player_id = :player AND puzzle_id = :puzzle',
            ['player' => PlayerFixture::PLAYER_WITH_STRIPE, 'puzzle' => self::UNSOLVED_PUZZLE],
        );
        self::assertSame(['created_via' => 'bulk', 'finished_at' => null, 'finished_at_precision' => null], $row);
    }

    public function testWithoutTurboItGoesBackToTheListWithAFlash(): void
    {
        $browser = $this->member();

        $browser->request('POST', self::UNSOLVED, [
            '_token' => 'csrf-token',
            'puzzleIds' => [self::UNSOLVED_PUZZLE],
            'confirm' => '1',
        ], server: ['HTTP_ORIGIN' => 'http://localhost']);

        self::assertResponseRedirects('/en/unsolved-puzzles/' . PlayerFixture::PLAYER_WITH_STRIPE);
    }

    /**
     * @return iterable<string, array{array<string, string>, string}>
     */
    public static function badDates(): iterable
    {
        yield 'no such day' => [['when_year' => '2023', 'when_month' => '2', 'when_day' => '30'], 'This date doesn\'t exist.'];
        yield 'a day without its month' => [['when_year' => '2023', 'when_month' => '', 'when_day' => '5'], 'This date doesn\'t exist.'];
        // The test clock stands on 2026-10-14
        yield 'in the future' => [['when_year' => '2026', 'when_month' => '12', 'when_day' => ''], 'This date is in the future.'];
    }

    /**
     * @param array<string, string> $when
     */
    #[DataProvider('badDates')]
    public function testABadDateAnswers422AndWritesNothing(array $when, string $message): void
    {
        $browser = $this->member();

        $browser->request('POST', self::COLLECTION, [
            '_token' => 'csrf-token',
            'puzzleIds' => [self::UNSOLVED_PUZZLE],
            'confirm' => '1',
        ] + $when, server: self::FRAME);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.invalid-feedback', $message);
        self::assertSelectorExists('select[name="when_year"] option[value="' . $when['when_year'] . '"][selected]');
        self::assertSame(0, $this->results(self::UNSOLVED_PUZZLE));
    }

    /**
     * @return iterable<string, array{string, null|string, null|string, string, bool, string}>
     */
    public static function daysAroundMidnight(): iterable
    {
        yield 'no zone stored, a morning in New Zealand' => ['2026-10-14 20:00:00', null, 'nz', '2026-10-15', true, '2026'];
        yield 'no zone stored, New Year\'s Eve in Britain' => ['2026-12-31 20:00:00', null, 'gb', '2027-01-01', false, '2026'];
        yield 'neither zone nor country, a day begun somewhere' => ['2026-10-14 20:00:00', null, null, '2026-10-15', true, '2026'];
        yield 'Auckland, New Year\'s morning' => ['2026-12-31 20:00:00', 'Pacific/Auckland', 'gb', '2027-01-01', true, '2027'];
        yield 'Los Angeles, New Year\'s Eve' => ['2027-01-01 03:30:00', 'America/Los_Angeles', 'gb', '2026-12-31', true, '2026'];
        yield 'Los Angeles, the server\'s day is still tomorrow' => ['2026-10-15 03:30:00', 'America/Los_Angeles', 'gb', '2026-10-15', false, '2026'];
    }

    #[DataProvider('daysAroundMidnight')]
    public function testThePlayersOwnTodayIsTakenAndNoLaterDay(string $now, null|string $timezone, null|string $country, string $day, bool $taken, string $latestYear): void
    {
        $browser = $this->member();
        $browser->disableReboot();
        /** @var MockClock $clock the test environment's clock (config/services_test.php) */
        $clock = $browser->getContainer()->get('clock');
        $clock->modify($now);
        $this->connection()->executeStatement('UPDATE player SET timezone = :zone, country = :country WHERE id = :player', ['zone' => $timezone, 'country' => $country, 'player' => PlayerFixture::PLAYER_WITH_STRIPE]);

        $select = ['_token' => 'csrf-token', 'puzzleIds' => [self::UNSOLVED_PUZZLE]];
        $modal = $browser->request('POST', self::COLLECTION, $select, server: self::FRAME);
        self::assertSame($latestYear, $modal->filter('select[name="when_year"] option')->eq(1)->attr('value'), 'the latest year offered');

        [$year, $month, $dayOfMonth] = explode('-', $day);
        $browser->request('POST', self::COLLECTION, [...$select, 'confirm' => '1', 'when_year' => $year, 'when_month' => (string) (int) $month, 'when_day' => (string) (int) $dayOfMonth], server: self::FRAME);

        self::assertResponseStatusCodeSame($taken ? 200 : 422);
        self::assertSame(
            $taken ? ['finished_at' => $day . ' 00:00:00', 'competition_id' => null] : false,
            $this->connection()->fetchAssociative('SELECT finished_at, competition_id FROM puzzle_solving_time WHERE player_id = :player AND puzzle_id = :puzzle', ['player' => PlayerFixture::PLAYER_WITH_STRIPE, 'puzzle' => self::UNSOLVED_PUZZLE]),
        );
    }

    public function testOverTheCapTheModalSaysSoAndOffersNoSubmit(): void
    {
        $browser = $this->member();
        /** @var list<string> $puzzleIds */
        $puzzleIds = $this->connection()->fetchFirstColumn(
            "INSERT INTO puzzle (id, pieces_count, name, approved, manufacturer_id, is_available)
             SELECT gen_random_uuid(), 500, 'Zz cap filler ' || i, true, :manufacturer, true FROM generate_series(1, 101) AS i
             RETURNING id",
            ['manufacturer' => ManufacturerFixture::MANUFACTURER_RAVENSBURGER],
        );

        $browser->request('POST', self::UNSOLVED, ['_token' => 'csrf-token', 'puzzleIds' => $puzzleIds], server: self::FRAME);

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-testid="mark-solved-too-many"]', 'you can mark at most 100 at once');
        self::assertSelectorNotExists('input[name="confirm"]');
    }

    public function testNonMembersAndForeignCollectionsAreRefused(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $selection = ['_token' => 'csrf-token', 'puzzleIds' => [self::UNSOLVED_PUZZLE], 'confirm' => '1'];

        $browser->request('POST', '/en/collections/' . CollectionFixture::COLLECTION_PRIVATE . '/selected/mark-solved', $selection, server: self::FRAME);
        self::assertResponseStatusCodeSame(403);

        $browser->request('POST', self::UNSOLVED, $selection, server: self::FRAME);
        self::assertResponseStatusCodeSame(403);

        // A member, on somebody else's collection
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $browser->request('POST', '/en/collections/' . CollectionFixture::COLLECTION_PRIVATE . '/selected/mark-solved', $selection, server: self::FRAME);
        self::assertResponseStatusCodeSame(404);

        self::assertSame(0, $this->results(self::UNSOLVED_PUZZLE));
    }

    public function testAForgedRequestChangesNothing(): void
    {
        $browser = $this->member();

        $browser->request('POST', self::COLLECTION, [
            '_token' => 'csrf-token',
            'puzzleIds' => [self::UNSOLVED_PUZZLE],
            'confirm' => '1',
        ], server: ['HTTP_TURBO_FRAME' => 'modal-frame', 'HTTP_ORIGIN' => 'https://evil.example']);

        self::assertResponseStatusCodeSame(403);
        self::assertSame(0, $this->results(self::UNSOLVED_PUZZLE));
    }

    private function member(): KernelBrowser
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);

        return $browser;
    }

    private function connection(): Connection
    {
        /** @var Connection $connection */
        $connection = self::getContainer()->get(Connection::class);

        return $connection;
    }

    private function results(string $puzzleId): int
    {
        return self::number($this->connection()->fetchOne(
            'SELECT COUNT(*) FROM puzzle_solving_time WHERE player_id = :player AND puzzle_id = :puzzle',
            ['player' => PlayerFixture::PLAYER_WITH_STRIPE, 'puzzle' => $puzzleId],
        ));
    }

    private static function number(mixed $value): int
    {
        assert(is_numeric($value));

        return (int) $value;
    }
}
