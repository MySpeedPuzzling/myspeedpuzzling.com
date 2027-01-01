<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;

final class ActivityCalendarControllerTest extends WebTestCase
{
    use InteractsWithLiveComponents;

    public function testAnonymousUserCanAccessPublicPlayerCalendar(): void
    {
        $browser = self::createClient();

        $browser->request('GET', '/en/activity-calendar/' . PlayerFixture::PLAYER_REGULAR);

        self::assertResponseIsSuccessful();
    }

    public function testAnonymousUserIsRedirectedForPrivatePlayer(): void
    {
        $browser = self::createClient();

        $browser->request('GET', '/en/activity-calendar/' . PlayerFixture::PLAYER_PRIVATE);

        self::assertResponseRedirects();
    }

    public function testLoggedInVisitorIsRedirectedForPrivatePlayer(): void
    {
        $browser = self::createClient();

        // Not PLAYER_REGULAR: they block PLAYER_PRIVATE (UserBlockFixture), who then does not exist for them

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        $browser->request('GET', '/en/activity-calendar/' . PlayerFixture::PLAYER_PRIVATE);

        self::assertResponseRedirects();
    }

    /**
     * @return array<string, array{string}>
     */
    public static function provideMalformedQueries(): array
    {
        return [
            'quote after the year' => ["year=2025'"],
            'template injection in month' => ['month=${7*7}&year=2025'],
            'array instead of a value' => ['year[]=2024'],
        ];
    }

    /**
     * A malformed period falls back to the current month like an out-of-range one, instead of a 400.
     */
    #[DataProvider('provideMalformedQueries')]
    public function testMalformedQueryFallsBackToCurrentMonth(string $query): void
    {
        $browser = self::createClient();

        $browser->request('GET', '/en/activity-calendar/' . PlayerFixture::PLAYER_REGULAR . '?' . $query);

        self::assertResponseIsSuccessful();
    }

    /**
     * @return iterable<string, array{string, null|string, null|string, string}>
     */
    public static function daysAroundMidnight(): iterable
    {
        yield 'Auckland, New Year\'s morning' => ['2026-12-31 20:00:00', 'Pacific/Auckland', 'gb', '2027-01-01'];
        yield 'Los Angeles, New Year\'s Eve' => ['2027-01-01 03:30:00', 'America/Los_Angeles', 'gb', '2026-12-31'];
        yield 'no zone stored, New Zealand' => ['2026-12-31 20:00:00', null, 'nz', '2027-01-01'];
        yield 'no zone stored, the USA' => ['2027-01-01 03:30:00', null, 'us', '2026-12-31'];
        yield 'neither zone nor country: the server\'s day' => ['2027-01-01 03:30:00', null, null, '2027-01-01'];
    }

    /**
     * The marked day and the last month one can turn to are the viewer's, also on somebody else's calendar
     */
    #[DataProvider('daysAroundMidnight')]
    public function testTodayAndTheLastMonthAreTheViewers(string $now, null|string $timezone, null|string $country, string $today): void
    {
        $browser = self::createClient();
        $browser->disableReboot();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        /** @var MockClock $clock the test environment's clock (config/services_test.php) */
        $clock = $browser->getContainer()->get('clock');
        $clock->modify($now);
        $database = self::getContainer()->get(Connection::class);
        $database->executeStatement('UPDATE player SET timezone = :zone, country = :country WHERE id = :player', ['zone' => $timezone, 'country' => $country, 'player' => PlayerFixture::PLAYER_WITH_STRIPE]);
        // A month without a puzzle has no grid
        foreach (['2026-12-31', '2027-01-01'] as $day) {
            $database->executeStatement(
                'INSERT INTO puzzle_solving_time (id, player_id, puzzle_id, seconds_to_solve, tracked_at, finished_at, verified, first_attempt, unboxed, suspicious, puzzlers_count, puzzling_type)'
                    . " VALUES (:id, :player, :puzzle, 3600, :day, :day, true, false, false, false, 1, 'solo')",
                ['id' => Uuid::uuid7()->toString(), 'player' => PlayerFixture::PLAYER_REGULAR, 'puzzle' => PuzzleFixture::PUZZLE_500_01, 'day' => $day],
            );
        }

        // A link to a month still ahead shows the viewer's own, never the same month a year ago
        foreach (['', '?year=2027&month=2'] as $query) {
            $marked = $browser->request('GET', '/en/activity-calendar/' . PlayerFixture::PLAYER_REGULAR . $query)->filter('[aria-current="date"]');
            self::assertCount(1, $marked);
            self::assertSame($today, $marked->attr('data-live-date-param'));
        }

        $calendar = $this->createLiveComponent('ActivityCalendar', ['playerId' => PlayerFixture::PLAYER_REGULAR, 'year' => (int) substr($today, 0, 4), 'month' => (int) substr($today, 5, 2)], $browser);
        $nextMonth = static fn (): Crawler => $calendar->render()->crawler()->filter('[data-live-action-param="nextMonth"]');
        self::assertNotNull($nextMonth()->attr('disabled'), 'The last month is the viewer\'s');
        $calendar->call('prevMonth');
        self::assertNull($nextMonth()->attr('disabled'));
        $calendar->call('nextMonth')->call('nextMonth');
        self::assertSame($today, $calendar->render()->crawler()->filter('[aria-current="date"]')->attr('data-live-date-param'), 'No month after the viewer\'s own');
    }

    /**
     * @return iterable<string, array{null|string, null|string, null|int}> zone, country, the hour there
     */
    public static function clocksOfThePlayer(): iterable
    {
        yield 'their zone' => ['Pacific/Auckland', 'us', 11];
        yield 'no zone stored: their country\'s main one' => [null, 'us', 17];
        yield 'neither: no chart' => [null, null, null];
    }

    /**
     * The hours and the streak are of the player the page is about, not of the member from London who looks. Their zone is private:
     * it is nowhere on the page
     */
    #[DataProvider('clocksOfThePlayer')]
    public function testTheHoursAreOfThePlayersClock(null|string $timezone, null|string $country, null|int $hour): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $database = self::getContainer()->get(Connection::class);
        $database->executeStatement('UPDATE player SET timezone = :zone, country = :country WHERE id = :player', ['zone' => $timezone, 'country' => $country, 'player' => PlayerFixture::PLAYER_REGULAR]);
        $database->executeStatement(
            'INSERT INTO puzzle_solving_time (id, player_id, puzzle_id, seconds_to_solve, tracked_at, finished_at, verified, first_attempt, unboxed, suspicious, puzzlers_count, puzzling_type)'
                . " VALUES (:id, :player, :puzzle, 3600, '2016-01-10 22:15', '2016-01-10', true, false, false, false, 1, 'solo')",
            ['id' => Uuid::uuid7()->toString(), 'player' => PlayerFixture::PLAYER_REGULAR, 'puzzle' => PuzzleFixture::PUZZLE_500_01],
        );

        $page = $browser->request('GET', '/en/activity-calendar/' . PlayerFixture::PLAYER_REGULAR . '?year=2016&month=1');
        self::assertResponseIsSuccessful();
        self::assertCount(7, $page->filter('.activity-calendar-heat-cell'), 'The weekdays need no clock');
        self::assertStringNotContainsString('Pacific/Auckland', (string) $browser->getResponse()->getContent());

        $charts = $page->filter('canvas[data-symfony--ux-chartjs--chart-view-value]');
        self::assertSame($hour !== null, str_contains($page->text(), 'Tracking rhythm'));

        if ($hour === null) {
            self::assertCount(0, $charts);

            return;
        }

        /** @var array{data: array{datasets: list<array{data: list<int>}>}} $chart */
        $chart = json_decode((string) $charts->attr('data-symfony--ux-chartjs--chart-view-value'), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame([$hour => 1], array_filter($chart['data']['datasets'][0]['data']));
    }

    public function testOwnerCanAccessTheirOwnPrivateCalendar(): void
    {
        $browser = self::createClient();

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_PRIVATE);

        $browser->request('GET', '/en/activity-calendar/' . PlayerFixture::PLAYER_PRIVATE);

        self::assertResponseIsSuccessful();
    }

    /**
     * A result of the chosen day is a row like in every list of results (docs/features/result-row.md): the time opens the
     * result, a time that waits for its check says so, a relax result has its pill in the place of the time
     */
    public function testTheResultsOfADayAreRowsOfAList(): void
    {
        $browser = self::createClient();
        $insert = 'INSERT INTO puzzle_solving_time (id, player_id, puzzle_id, seconds_to_solve, tracked_at, finished_at, verified, first_attempt, unboxed, suspicious, puzzlers_count, puzzling_type)'
            . " VALUES (:id, :player, :puzzle, :seconds, '2016-02-10 12:00', '2016-02-10 12:00', true, false, false, :suspicious, 1, 'solo')";
        $database = self::getContainer()->get(Connection::class);
        $waiting = Uuid::uuid7()->toString();
        $relax = Uuid::uuid7()->toString();
        $database->executeStatement($insert, ['id' => $waiting, 'player' => PlayerFixture::PLAYER_REGULAR, 'puzzle' => PuzzleFixture::PUZZLE_500_01, 'seconds' => 3725, 'suspicious' => 'true']);
        $database->executeStatement($insert, ['id' => $relax, 'player' => PlayerFixture::PLAYER_REGULAR, 'puzzle' => PuzzleFixture::PUZZLE_500_02, 'seconds' => null, 'suspicious' => 'false']);

        $calendar = $this->createLiveComponent('ActivityCalendar', ['playerId' => PlayerFixture::PLAYER_REGULAR, 'year' => 2016, 'month' => 2], $browser);
        $calendar->call('selectDay', ['date' => '2016-02-10']);
        $rows = $calendar->render()->crawler()->filter('[data-testid="calendar-day-results"] > li');

        self::assertCount(2, $rows);
        $of = static fn (string $timeId): Crawler => $rows->reduce(static fn (Crawler $row): bool => $row->filter('.puzzle-row-time a[data-row-link-target="link"][href$="' . $timeId . '"]')->count() === 1);
        self::assertSame('01:02:05', $of($waiting)->filter('.puzzle-row-time')->text());
        self::assertCount(1, $of($waiting)->filter('.result-pill-verification'));
        self::assertSame('Relax', $of($relax)->filter('.puzzle-row-time')->text());
        self::assertCount(0, $of($relax)->filter('.result-pill-verification'));
        self::assertCount(0, $rows->filter('a[href*="edit"]'), 'Only whoever may edit a result has the pencil');
    }

    /**
     * The same words on everybody's calendar and for every reason (nothing solved, a result without its day, one that waits) -
     * they speak about the calendar and never hint at something hidden
     */
    public function testADayWithoutAPuzzleSaysSo(): void
    {
        $calendar = $this->createLiveComponent('ActivityCalendar', ['playerId' => PlayerFixture::PLAYER_REGULAR, 'year' => 2016, 'month' => 2], self::createClient());
        $calendar->call('selectDay', ['date' => '2016-02-10']);

        self::assertSame('No puzzles in the calendar on this day.', $calendar->render()->crawler()->filter('[data-testid="calendar-day-empty"]')->text());
        self::assertSame('No puzzles in the calendar this month.', $calendar->render()->crawler()->filter('[data-testid="calendar-month-empty"]')->text());
    }

    /**
     * A month without a puzzle is one line under the month switch: no empty grid, no zeros, no empty chart
     */
    public function testAMonthWithoutAPuzzleIsOneLine(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $calendar = $this->createLiveComponent('ActivityCalendar', ['playerId' => PlayerFixture::PLAYER_WITH_STRIPE, 'year' => 2016, 'month' => 2], $browser);
        $parts = '.activity-calendar-grid, .activity-calendar-dot, .activity-calendar-heat-cell, canvas';

        $empty = $calendar->render()->crawler();
        self::assertCount(1, $empty->filter('[data-testid="calendar-month-empty"]'));
        self::assertCount(0, $empty->filter($parts));
        self::assertCount(2, $empty->filter('[data-live-action-param="prevMonth"], [data-live-action-param="nextMonth"]'), 'the way out');

        self::getContainer()->get(Connection::class)->executeStatement(
            'INSERT INTO puzzle_solving_time (id, player_id, puzzle_id, seconds_to_solve, tracked_at, finished_at, verified, first_attempt, unboxed, suspicious, puzzlers_count, puzzling_type)'
            . " VALUES (:id, :player, :puzzle, 3600, '2016-01-10 12:00', '2016-01-10 12:00', true, false, false, false, 1, 'solo')",
            ['id' => Uuid::uuid7()->toString(), 'player' => PlayerFixture::PLAYER_WITH_STRIPE, 'puzzle' => PuzzleFixture::PUZZLE_500_01],
        );
        $full = $calendar->call('prevMonth')->render()->crawler();
        self::assertCount(0, $full->filter('[data-testid="calendar-month-empty"]'));
        self::assertCount(1, $full->filter('.activity-calendar-grid'));
        self::assertCount(7, $full->filter('.activity-calendar-heat-cell'));
        self::assertCount(1, $full->filter('canvas'));
    }
}
