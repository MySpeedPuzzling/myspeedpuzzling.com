<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Query;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Query\GetPlayerMonths;
use SpeedPuzzling\Web\Results\PlayerMonth;
use SpeedPuzzling\Web\Results\PlayerMonthPicture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Tests\TestingViewer;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;
use Twig\Environment;

/**
 * "My months" and the Calendar's list of a month (docs/features/my-months.md): the number of the one is the rows of the other
 */
final class GetPlayerMonthsTest extends WebTestCase
{
    use InteractsWithLiveComponents;

    private const string PARTNER = PlayerFixture::PLAYER_REGULAR;

    private KernelBrowser $browser;
    private Connection $database;
    private string $player;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        $this->database = self::getContainer()->get(Connection::class);
        $player = new Player(Uuid::uuid7(), 'months9', 'msp|' . Uuid::uuid7()->toString(), 'Mona Months', TestClock::now());
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist($player);
        $entityManager->flush();
        $this->player = $player->id->toString();
        $this->database->executeStatement("UPDATE puzzle SET image = id || '.jpg', image_ratio = 1.5, hide_until = NULL, hide_image_until = NULL");
    }

    public function testTheNumberOfAMonthIsWhatTheCalendarListsUnderIt(): void
    {
        $relay = Uuid::uuid7()->toString();
        $this->database->executeStatement('INSERT INTO relay_result (id, seconds, created_at) VALUES (:id, 9000, ' . TestClock::SQL_NOW . ')', ['id' => $relay]);
        // The partner tracked the pair's result and is somebody the player has blocked since: one's own history stays whole
        $this->database->executeStatement(
            "INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (:id, :blocker, :blocked, " . TestClock::SQL_NOW . ", 'self')",
            ['id' => Uuid::uuid7()->toString(), 'blocker' => $this->player, 'blocked' => self::PARTNER],
        );

        $listed = [
            $this->solve('2020-01-31 21:00', PuzzleFixture::PUZZLE_500_01),
            $this->solve('2020-01-20', PuzzleFixture::PUZZLE_500_02, ['seconds_to_solve' => null]),
            $this->solve('2020-01-10', PuzzleFixture::PUZZLE_1000_01, ['player_id' => self::PARTNER, 'puzzling_type' => 'duo', 'puzzlers_count' => 2, 'team' => $this->team(2)]),
            $this->solve('2020-01-05', PuzzleFixture::PUZZLE_500_03, ['puzzling_type' => 'team', 'puzzlers_count' => 3, 'team' => $this->team(3), 'relay_result_id' => $relay, 'seconds_to_solve' => null]),
            $this->solve('2020-01-05', PuzzleFixture::PUZZLE_500_04, ['puzzling_type' => 'team', 'puzzlers_count' => 3, 'team' => $this->team(3), 'relay_result_id' => $relay, 'seconds_to_solve' => null]),
            // The first of the month at midnight belongs to it, and so does a result that knows no more than its month
            $this->solve('2020-01-01', PuzzleFixture::PUZZLE_500_01),
            $this->solve('2020-01-01', PuzzleFixture::PUZZLE_500_05, ['finished_at_precision' => 'month']),
        ];
        // Not counted and not listed: waits for its check, unfinished, known to its year only
        $waits = $this->solve('2020-01-15', PuzzleFixture::PUZZLE_500_05, ['suspicious' => 'true']);
        $unfinished = $this->solve('2020-01-15', PuzzleFixture::PUZZLE_500_05, ['seconds_to_solve' => null, 'pieces_placed' => 412]);
        $this->solve('2020-01-01', PuzzleFixture::PUZZLE_500_05, ['finished_at_precision' => 'year']);
        // Three months have a row, an empty one between them has none, the fourth is left to the Calendar
        $this->solve('2019-12-31 23:59:59', PuzzleFixture::PUZZLE_500_01);
        $this->solve('2019-05-02', PuzzleFixture::PUZZLE_500_01);
        $this->solve('2019-05-01', PuzzleFixture::PUZZLE_500_01);
        $this->solve('2018-03-01', PuzzleFixture::PUZZLE_500_01);

        TestingViewer::signIn(self::getContainer(), $this->player);
        $months = $this->months();
        self::assertSame(
            [[2020, 1, 7], [2019, 12, 1], [2019, 5, 2]],
            array_map(static fn (PlayerMonth $month): array => [$month->year, $month->month, $month->solves], $months),
        );

        TestingLogin::asPlayer($this->browser, $this->player);
        $rows = [];

        foreach ($months as $month) {
            $calendar = $this->calendar($month->year, $month->month);
            $rows[] = $calendar->filter('[data-testid="calendar-month-solves"] > li')->count();
            self::assertSame(
                $month->firstDay()->format('F Y') . ', ' . $month->solves . ($month->solves === 1 ? ' solve' : ' solves'),
                $calendar->filter('[data-testid="calendar-month-count"]')->text(),
            );
        }

        self::assertSame([7, 1, 2], $rows);

        $january = $this->calendar(2020, 1);
        self::assertSame($listed, $this->idsOf($january, 'calendar-month-solves'), 'the newest first, a result without its day last');
        self::assertSame(
            ['31 Jan 2020', '20 Jan 2020', '10 Jan 2020', '5 Jan 2020', '5 Jan 2020', '1 Jan 2020', 'in January'],
            $january->filter('[data-testid="calendar-month-solves"] time')->each(static fn (Crawler $time): string => $time->text()),
        );

        // The chosen day takes the list's place, with what waits and what is unfinished as before
        $day = $this->calendar(2020, 1, '2020-01-15');
        self::assertEqualsCanonicalizing([$waits, $unfinished], $this->idsOf($day, 'calendar-day-results'));
        self::assertCount(0, $day->filter('[data-testid="calendar-month-solves"]'));
        self::assertCount(1, $this->idsOf($this->calendar(2020, 1, '2020-01-01'), 'calendar-day-results'), 'a result known to its month or year is on no day');
    }

    public function testAMonthWithSolvesButNoneOnADayDoesNotSayItIsEmpty(): void
    {
        $this->solve('2020-01-01', PuzzleFixture::PUZZLE_500_01, ['finished_at_precision' => 'month']);

        $january = $this->calendar(2020, 1);
        self::assertCount(1, $january->filter('[data-testid="calendar-month-solves"] > li'));
        self::assertCount(0, $january->filter('[data-testid="calendar-month-empty"]'));

        $february = $this->calendar(2020, 2);
        self::assertCount(0, $february->filter('[data-testid="calendar-month-solves"], [data-testid="calendar-month-count"]'));
        self::assertCount(1, $february->filter('[data-testid="calendar-month-empty"]'));
    }

    public function testTheFirstTenSolvesStandThereThenFiftyMoreAtATime(): void
    {
        for ($i = 0; $i < 62; $i++) {
            $this->solve(sprintf('2020-01-%02d', 1 + $i % 28), PuzzleFixture::PUZZLE_500_01);
        }

        $calendar = $this->createLiveComponent('ActivityCalendar', ['playerId' => $this->player, 'year' => 2020, 'month' => 1], $this->browser);
        $calendar->setRouteLocale('en');
        $page = $calendar->render()->crawler();
        self::assertSame('January 2020, 62 solves', $page->filter('[data-testid="calendar-month-count"]')->text());
        self::assertCount(10, $page->filter('[data-testid="calendar-month-solves"] > li'));
        self::assertSame('Show 50 more', $page->filter('.show-more-button [data-show-more-label]')->text());

        $calendar->call('showMore');
        self::assertCount(60, $calendar->render()->crawler()->filter('[data-testid="calendar-month-solves"] > li'));
        self::assertSame('Show 2 more', $calendar->render()->crawler()->filter('.show-more-button [data-show-more-label]')->text());

        // Another month begins with its first rows again
        $calendar->call('prevMonth');
        $calendar->call('nextMonth');
        self::assertCount(10, $calendar->render()->crawler()->filter('[data-testid="calendar-month-solves"] > li'));

        $calendar->call('showAllRows');
        self::assertCount(62, $calendar->render()->crawler()->filter('[data-testid="calendar-month-solves"] > li'));
        self::assertCount(0, $calendar->render()->crawler()->filter('.show-more'));
    }

    public function testAPuzzleIsPicturedOnceAndASecretPictureNever(): void
    {
        $this->solve('2020-01-20', PuzzleFixture::PUZZLE_500_01);
        $this->solve('2020-01-19', PuzzleFixture::PUZZLE_500_02);
        $this->solve('2020-01-18', PuzzleFixture::PUZZLE_500_03);
        $this->solve('2020-01-17', PuzzleFixture::PUZZLE_500_01);
        $this->solve('2020-01-16', PuzzleFixture::PUZZLE_500_04);
        $this->solve('2020-01-15', PuzzleFixture::PUZZLE_500_05);
        $this->solve('2019-12-15', PuzzleFixture::PUZZLE_1000_01);
        $this->database->executeStatement('UPDATE puzzle SET hide_image_until = ' . TestClock::SQL_NOW . " + INTERVAL '1 day' WHERE id = :id", ['id' => PuzzleFixture::PUZZLE_500_02]);
        $this->database->executeStatement('UPDATE puzzle SET image = NULL WHERE id = :id', ['id' => PuzzleFixture::PUZZLE_1000_01]);

        [$january, $december] = $this->months();
        self::assertSame(6, $january->solves);
        self::assertSame(
            [PuzzleFixture::PUZZLE_500_01 . '.jpg', PuzzleFixture::PUZZLE_500_03 . '.jpg', PuzzleFixture::PUZZLE_500_04 . '.jpg'],
            array_map(static fn (PlayerMonthPicture $picture): string => $picture->image, $january->pictures),
        );
        self::assertSame(1.5, $january->pictures[0]->ratio);
        self::assertSame(1, $december->solves);
        self::assertSame([], $december->pictures);
    }

    public function testNothingBeforeTheSecondSolve(): void
    {
        self::assertSame([], $this->months());
        self::assertSame('', $this->block([]));

        $this->solve('2020-01-20', PuzzleFixture::PUZZLE_500_01);
        self::assertSame([], $this->months());

        $this->solve('2019-12-20', PuzzleFixture::PUZZLE_500_01);
        self::assertCount(2, $this->months());
    }

    public function testEachMonthOfTheBlockOpensTheCalendarOnIt(): void
    {
        $thisMonth = TestClock::now()->modify('first day of this month');
        $this->solve($thisMonth->format('Y-m-d'), PuzzleFixture::PUZZLE_500_01);
        $this->solve('2019-12-20', PuzzleFixture::PUZZLE_500_01);
        $this->solve('2019-12-19', PuzzleFixture::PUZZLE_500_02);

        $block = new Crawler($this->block($this->months()));
        $rows = $block->filter('[data-testid="my-month"]');
        self::assertSame(
            [$thisMonth->format('F') . ' 1 solve', 'December 2019 2 solves'],
            $rows->each(static fn (Crawler $row): string => $row->filter('.my-months-name')->text() . ' ' . $row->filter('.ns-row-value')->text()),
        );
        self::assertStringEndsWith('/activity-calendar/' . $this->player . '?year=2019&month=12', (string) $rows->eq(1)->attr('href'));
        self::assertStringEndsWith('/activity-calendar/' . $this->player, (string) $block->filter('[data-testid="my-months-all"]')->attr('href'));
        self::assertSame('All months', $block->filter('[data-testid="my-months-all"]')->text());
    }

    /**
     * 20:00 UTC on 31 October: the 1st of November in Auckland, not yet in Los Angeles. A day is never converted
     */
    #[TestWith(['Pacific/Auckland', 2])]
    #[TestWith(['America/Los_Angeles', 1])]
    public function testTheRunningMonthIsThePlayersOwn(string $zone, int $months): void
    {
        $clock = $this->clock();
        self::assertInstanceOf(MockClock::class, $clock);
        $clock->modify('2026-10-31 20:00:00');
        $this->database->executeStatement('UPDATE player SET timezone = :zone WHERE id = :id', ['zone' => $zone, 'id' => $this->player]);
        $this->solve('2026-11-01', PuzzleFixture::PUZZLE_500_01);
        $this->solve('2026-10-31', PuzzleFixture::PUZZLE_500_02);
        $this->solve('2026-10-30', PuzzleFixture::PUZZLE_500_02);

        self::assertCount($months, $this->months());
    }

    public function testAnInvalidPlayer(): void
    {
        $this->expectException(PlayerNotFound::class);
        self::getContainer()->get(GetPlayerMonths::class)->latest('nobody');
    }

    /**
     * @phpstan-impure
     * @return list<PlayerMonth>
     */
    private function months(): array
    {
        return self::getContainer()->get(GetPlayerMonths::class)->latest($this->player);
    }

    /**
     * @param list<PlayerMonth> $months
     */
    private function block(array $months): string
    {
        return trim(self::getContainer()->get(Environment::class)->render('activity_calendar/_my_months.html.twig', ['months' => $months, 'player_id' => $this->player]));
    }

    private function calendar(int $year, int $month, null|string $day = null): Crawler
    {
        $calendar = $this->createLiveComponent('ActivityCalendar', ['playerId' => $this->player, 'year' => $year, 'month' => $month, 'selectedDay' => $day], $this->browser);
        $calendar->setRouteLocale('en');

        return $calendar->render()->crawler();
    }

    /**
     * @return list<string>
     */
    private function idsOf(Crawler $calendar, string $list): array
    {
        return $calendar->filter('[data-testid="' . $list . '"] [data-row-link-target="link"]')
            ->each(static fn (Crawler $link): string => basename((string) $link->attr('href')));
    }

    private function team(int $size): string
    {
        $puzzlers = [['player_id' => $this->player, 'player_name' => null], ['player_id' => self::PARTNER, 'player_name' => null], ['player_id' => null, 'player_name' => 'Aunt May']];

        return json_encode(['team_id' => null, 'puzzlers' => array_slice($puzzlers, 0, $size)], JSON_THROW_ON_ERROR);
    }

    /**
     * @param array<string, null|int|string> $with
     */
    private function solve(string $finishedAt, string $puzzleId, array $with = []): string
    {
        $id = Uuid::uuid7()->toString();
        $this->database->insert('puzzle_solving_time', [
            'id' => $id,
            'player_id' => $this->player,
            'puzzle_id' => $puzzleId,
            'seconds_to_solve' => 3725,
            'tracked_at' => $finishedAt,
            'finished_at' => $finishedAt,
            'verified' => 'true',
            'puzzlers_count' => 1,
            'puzzling_type' => 'solo',
            ...$with,
        ]);

        return $id;
    }

    private function clock(): ClockInterface
    {
        return self::getContainer()->get(ClockInterface::class);
    }
}
