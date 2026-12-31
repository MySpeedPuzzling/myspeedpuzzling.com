<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Closure;
use Doctrine\DBAL\Connection;
use Locale;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use SpeedPuzzling\Web\Message\TellYearAgo;
use SpeedPuzzling\Web\Tests\BorrowSeeding;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleSolvingTimeFixture;
use SpeedPuzzling\Web\Tests\MonthRecapSeeding;
use SpeedPuzzling\Web\Tests\PushPhoneSeeding;
use SpeedPuzzling\Web\Tests\QuietNoticeTesting;
use SpeedPuzzling\Web\Value\NotificationType;
use SpeedPuzzling\Web\Value\PushCategory;
use SpeedPuzzling\Web\Value\QuietNotice;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * docs/features/quiet-notices.md "A year ago today". The reader lives in Prague, in summer two hours ahead of UTC.
 */
final class TellYearAgoTest extends WebTestCase
{
    use BorrowSeeding;
    use MonthRecapSeeding;
    use PushPhoneSeeding;
    use QuietNoticeTesting;

    private const string TODAY = '2026-06-10 08:00';
    private const string PUZZLE = PuzzleFixture::PUZZLE_500_01;

    private string $reader = PlayerFixture::PLAYER_WITH_STRIPE;

    private KernelBrowser $browser;

    protected function setUp(): void
    {
        $this->browser = $this->browserOn('2026-06-01 12:00', $this->reader);
        // As in a request of the English pages
        Locale::setDefault('en');
        $database = $this->database();
        $database->executeStatement("UPDATE player SET country = 'cz', locale = 'en' WHERE id = ?", [$this->reader]);
        $database->delete('notification', ['player_id' => $this->reader]);
        $database->executeStatement(
            "DELETE FROM puzzle_solving_time WHERE player_id = :reader OR (team::jsonb -> 'puzzlers') @> jsonb_build_array(jsonb_build_object('player_id', CAST(:reader AS TEXT)))",
            ['reader' => $this->reader],
        );
        $database->update('puzzle', ['name' => 'Harbour <b>lights</b>'], ['id' => self::PUZZLE]);
        self::seedPhone($this->reader);
        $this->answer(QuietNotice::YearAgo, true);
        // The first one ever, on no day of these tests
        $this->finished('2020-01-01');
    }

    public function testToldInTheMorningOfTheSameDay(): void
    {
        $result = $this->finished('2025-06-10', ['first_attempt' => true]);

        foreach (['2026-06-10 07:59', '2026-06-10 09:00', '2026-06-09 08:00', '2026-06-11 08:00'] as $moment) {
            $this->itIs($moment);
            self::assertSame(0, $this->tell(), $moment);
        }

        $this->itIs(self::TODAY);
        self::assertSame(1, $this->tell());
        self::assertSame(0, $this->tell(), 'once');
        self::assertSame(['On 10 June 2025 you finished Harbour <b>lights</b>. A nice one to remember.'], $this->said(NotificationType::YearAgo));
        self::assertSame('/en/result/' . $result, $this->lines(NotificationType::YearAgo)[0]->attr('href'));
        self::assertSame(1, $this->unread());

        $pushes = $this->pushes();
        self::assertCount(1, $pushes);
        self::assertSame(
            ['On this day', 'A year ago today you finished Harbour <b>lights</b>. A nice one to remember.', PushCategory::YearAgo],
            [$pushes[0]->title, $pushes[0]->body, $pushes[0]->category],
        );
        self::assertStringStartsWith('/en/result/' . $result, $pushes[0]->path);

        $this->browser->request('GET', '/en/result/' . $result);
        self::assertResponseIsSuccessful();
    }

    /**
     * The typed day, whatever the hour stored with it and wherever they live
     */
    #[TestWith(['Europe/Prague', '2026-06-10 08:00'])]
    #[TestWith(['America/Los_Angeles', '2026-06-10 17:00'])]
    public function testOfTheTypedDayWhateverItsHour(string $timezone, string $moment): void
    {
        $this->database()->executeStatement('UPDATE player SET timezone = ? WHERE id = ?', [$timezone, $this->reader]);
        $this->finished('2025-06-10', ['first_attempt' => true, 'finished_at' => '2025-06-10 23:30:00']);
        $this->itIs($moment);

        self::assertSame(1, $this->tell());
        self::assertSame(['On 10 June 2025 you finished Harbour <b>lights</b>. A nice one to remember.'], $this->said(NotificationType::YearAgo));
    }

    public function testMoreYearsAgoTheYearIsNamed(): void
    {
        $this->finished('2023-06-10', ['first_attempt' => true]);
        $this->itIs(self::TODAY);

        self::assertSame(1, $this->tell());
        self::assertSame('On this day in 2023 you finished Harbour <b>lights</b>. A nice one to remember.', $this->pushes()[0]->body);
    }

    /**
     * Somebody with a result for every day of the year
     */
    public function testOnceAWeekAndOfItsNicestDay(): void
    {
        for ($day = 1; $day <= 30; $day++) {
            $this->finished(sprintf('2025-06-%02d', $day), ['first_attempt' => true]);
        }

        $this->finished('2025-06-12', ['finished_puzzle_photo' => 'photo.jpg']);
        // Of one day the nicest, and of two as nice the later year
        $this->finished('2022-06-19', ['first_attempt' => true]);
        $told = [];

        for ($day = 10; $day <= 30; $day++) {
            $this->itIs(sprintf('2026-06-%02d 08:00', $day));

            if ($this->tell() === 1) {
                $told[] = $day;
            }
        }

        self::assertSame([12, 19, 26], $told);
        self::assertStringContainsString('19 June 2025', $this->said(NotificationType::YearAgo)[1]);

        // The next year it is another one's turn
        $this->itIs('2027-06-19 08:00');
        self::assertSame(1, $this->tell());
        self::assertStringContainsString('19 June 2022', $this->said(NotificationType::YearAgo)[0]);
    }

    public function testTheTwentyNinthOfFebruaryComesEveryFourYears(): void
    {
        $this->finished('2024-02-29', ['first_attempt' => true]);

        foreach (['2027-02-28 09:00' => 0, '2027-03-01 09:00' => 0, '2028-02-29 09:00' => 1] as $moment => $told) {
            $this->itIs($moment);
            self::assertSame($told, $this->tell(), $moment);
        }

        self::assertSame('On this day in 2024 you finished Harbour <b>lights</b>. A nice one to remember.', $this->pushes()[0]->body);
    }

    #[DataProvider('provideNice')]
    public function testNice(Closure $seed): void
    {
        $seed($this);
        $this->itIs(self::TODAY);

        self::assertSame(1, $this->tell());
        self::assertCount(1, $this->said(NotificationType::YearAgo));
    }

    /**
     * @return iterable<string, array{Closure(self): mixed}>
     */
    public static function provideNice(): iterable
    {
        yield 'the first puzzle ever' => [static fn (self $test) => $test->finished('2019-06-10')];
        yield 'at an event' => [static fn (self $test) => $test->finished('2025-06-10', ['competition_id' => $test->database()->fetchOne('SELECT id FROM competition LIMIT 1')])];
        yield 'with a photo' => [static fn (self $test) => $test->finished('2025-06-10', ['finished_puzzle_photo' => 'photo.jpg'])];
        yield 'of a thousand pieces' => [static fn (self $test) => $test->finished('2025-06-10', ['puzzle_id' => PuzzleFixture::PUZZLE_1000_01, 'pieces_count_snapshot' => 1000])];
        yield 'together, tracked by the other one' => [static fn (self $test) => $test->finished('2025-06-10', $test->together(PlayerFixture::PLAYER_REGULAR))];
        yield 'claimed in the results of an event, without anybody who tracked it' => [static fn (self $test) => $test->finished('2025-06-10', ['player_id' => null] + $test->together(PlayerFixture::PLAYER_REGULAR))];
    }

    #[DataProvider('provideNotNice')]
    public function testNotNice(Closure $seed): void
    {
        $seed($this);
        $this->itIs(self::TODAY);

        self::assertSame(0, $this->tell());
    }

    /**
     * @return iterable<string, array{Closure(self): mixed}>
     */
    public static function provideNotNice(): iterable
    {
        foreach (self::provideNoMemoryAnyMore() as $case => [$change]) {
            yield $case => [static fn (self $test): mixed => $change($test, null)];
        }

        yield 'nothing special' => [static fn (self $test) => $test->database()->executeStatement('UPDATE puzzle_solving_time SET first_attempt = false WHERE id = ?', [$test->finished('2025-06-10')])];
        yield 'of this year' => [static fn (self $test) => $test->finished('2026-06-10', ['first_attempt' => true])];
        // An imported spreadsheet: tracked a year ago, solved nobody knows when
        yield 'without a day' => [static fn (self $test) => $test->finished('2025-06-10', ['first_attempt' => true, 'finished_at' => null])];
        yield 'of somebody else' => [static fn (self $test) => $test->finished('2025-06-10', ['first_attempt' => true, 'player_id' => PlayerFixture::PLAYER_REGULAR])];
        yield 'after a no' => [static function (self $test): void {
            $test->finished('2025-06-10', ['first_attempt' => true]);
            $test->answer(QuietNotice::YearAgo, false);
        }];
        yield 'on the morning of the yes' => [static function (self $test): void {
            $test->finished('2025-06-10', ['first_attempt' => true]);
            $test->database()->executeStatement("UPDATE quiet_notice_answer SET answered_at = '2026-06-10 07:00:00' WHERE player_id = ?", [$test->reader]);
        }];
    }

    #[DataProvider('provideNoMemoryAnyMore')]
    public function testGoneOnceItIsNone(Closure $change): void
    {
        $result = $this->finished('2025-06-10', $this->together(PlayerFixture::PLAYER_REGULAR));
        $this->itIs(self::TODAY);
        self::assertSame(1, $this->tell());
        self::assertSame(1, $this->unread());

        $change($this, $result);

        self::assertSame([], $this->pushes());
        self::assertSame([], $this->said(NotificationType::YearAgo));
        self::assertSame(0, $this->unread());
    }

    /**
     * @return iterable<string, array{Closure(self, null|string): mixed}>
     */
    public static function provideNoMemoryAnyMore(): iterable
    {
        $with = static fn (string $set): Closure => static function (self $test, null|string $result = null) use ($set): void {
            $test->database()->executeStatement("UPDATE puzzle_solving_time SET $set WHERE id = ?", [$result ?? $test->finished('2025-06-10', $test->together(PlayerFixture::PLAYER_REGULAR))]);
        };

        yield 'waiting for verification' => [$with('suspicious = true')];
        yield 'not finished' => [$with('pieces_placed = 200, seconds_to_solve = NULL, seconds_spent = 3000')];
        yield 'known to the month only' => [$with("finished_at_precision = 'month'")];
        yield 'of somebody else now' => [$with("player_id = '" . PlayerFixture::PLAYER_REGULAR . "', team = NULL")];
        yield 'a secret puzzle' => [static function (self $test, null|string $result = null) use ($with): void {
            $with('first_attempt = true')($test, $result);
            $test->database()->executeStatement("UPDATE puzzle SET hide_until = '2026-07-01' WHERE id = ?", [self::PUZZLE]);
        }];

        foreach (['with somebody they block' => true, 'with somebody who blocks them' => false] as $case => $readerBlocks) {
            yield $case => [static function (self $test, null|string $result = null) use ($with, $readerBlocks): void {
                $with('first_attempt = true')($test, $result);
                $people = [$test->reader, PlayerFixture::PLAYER_REGULAR];
                $test->seedBlock(...($readerBlocks ? $people : array_reverse($people)));
            }];
        }
    }

    public function testOfferedOnOnesOwnCalendarOnceThereIsAYearToLookBackAt(): void
    {
        $this->database()->executeStatement('DELETE FROM quiet_notice_answer WHERE player_id = ?', [$this->reader]);
        $offer = fn (string $player): Crawler => $this->browser->request('GET', '/en/activity-calendar/' . $player)->filter('[data-testid="quiet-notice-year_ago"]');

        self::assertStringContainsString('We can remind you of a nice puzzle from this day a year ago.', $offer($this->reader)->text());
        self::assertCount(0, $offer(PlayerFixture::PLAYER_REGULAR), 'the calendar of somebody else');

        $this->database()->executeStatement('DELETE FROM puzzle_solving_time WHERE player_id = ?', [$this->reader]);
        $this->finished('2025-12-24');
        self::assertCount(0, $offer($this->reader), 'nothing older than a year');

        $this->finished('2025-05-01');
        $this->browser->submit($offer($this->reader)->filter('button[value="no"]')->form(), [], ['HTTP_TURBO_FRAME' => 'quiet-notice-year_ago']);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $offer($this->reader));
    }

    private function tell(): int
    {
        return $this->runJob(new TellYearAgo());
    }

    /**
     * @param array<string, mixed> $as
     */
    private function finished(string $day, array $as = []): string
    {
        return $this->cloneSolvingTime(PuzzleSolvingTimeFixture::TIME_01, $as + [
            'player_id' => $this->reader, 'puzzle_id' => self::PUZZLE, 'finished_at' => $day . ' 00:00:00', 'tracked_at' => $day . ' 18:00:00',
            'suspicious' => false, 'first_attempt' => false, 'finished_puzzle_photo' => null, 'competition_id' => null, 'competition_round_id' => null, 'competition_series_id' => null,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function together(string $with): array
    {
        return [
            'player_id' => $with,
            'puzzling_type' => 'duo',
            'puzzlers_count' => 2,
            'first_attempt' => true,
            'team' => ['team_id' => null, 'puzzlers' => [['player_id' => $with, 'player_name' => null], ['player_id' => $this->reader, 'player_name' => null]]],
        ];
    }

    private function database(): Connection
    {
        return self::getContainer()->get(Connection::class);
    }
}
