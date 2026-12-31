<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Query;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Entity\PlayerElo;
use SpeedPuzzling\Web\Query\GetMyNumbers;
use SpeedPuzzling\Web\Query\GetPlayerSolvedPuzzles;
use SpeedPuzzling\Web\Query\GetPlayerProfile;
use SpeedPuzzling\Web\Results\MyNumbers;
use SpeedPuzzling\Web\Services\HiddenPlayers;
use SpeedPuzzling\Web\Services\Statistics\PlayerStatisticsReportBuilder;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\Statistics\StatisticsPeriod;
use SpeedPuzzling\Web\Value\Statistics\StatisticsTotals;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\MockClock;

/** The numbers on the player's card of the page "Me" (docs/design-system/phone-bar.md "Me") */
final class GetMyNumbersTest extends WebTestCase
{
    private KernelBrowser $browser;
    private Connection $database;
    private Player $player;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        $this->database = self::getContainer()->get(Connection::class);
        $this->player = new Player(Uuid::uuid7(), 'mynumb9', 'msp|' . Uuid::uuid7()->toString(), 'Nora Numbers', TestClock::now());
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->persist($this->player);
        $entityManager->flush();
    }

    public function testTheyAreTheNumbersOfTheStatisticsPage(): void
    {
        self::assertNull($this->numbers(), 'without a solve no numbers');

        // This month: alone, without a time, in a pair somebody else tracked, its first moment and its last day
        $this->solve('2026-10-14 09:00');
        $this->solve('2026-10-02', ['seconds_to_solve' => null]);
        $this->solve('2026-10-03', ['player_id' => PlayerFixture::PLAYER_REGULAR, 'puzzling_type' => 'duo', 'puzzlers_count' => 2, 'team' => $this->pair()]);
        $this->solve('2026-10-01');
        $this->solve('2026-10-31 23:59:59');
        // This year, last year, long ago
        $this->solve('2026-09-30 23:59:59');
        $this->solve('2026-01-01');
        $this->solve('2025-12-31 23:59:59');
        $this->solve('2019-05-01');
        // Never counted: waits for its check, unfinished
        $this->solve('2026-10-05', ['suspicious' => 'true']);
        $this->solve('2026-10-05', ['seconds_to_solve' => null, 'pieces_placed' => 412]);

        $numbers = $this->numbers();
        self::assertNotNull($numbers);
        self::assertSame([9, 5, 7, 1], [$numbers->solved, $numbers->thisMonth, $numbers->thisYear, $numbers->lastYear]);

        $statistics = self::getContainer()->get(PlayerStatisticsReportBuilder::class)->totalsWithin(
            $this->player->id->toString(),
            StatisticsPeriod::range(new DateTimeImmutable('2015-01-01'), new DateTimeImmutable('2026-12-31')),
            StatisticsPeriod::month(2026, 10),
            StatisticsPeriod::year(2026),
            StatisticsPeriod::year(2025),
        );
        self::assertSame([9, 5, 7, 1], array_map(static fn (StatisticsTotals $totals): int => $totals->solves, $statistics));
    }

    public function testTheMonthIsThePlayersOwn(): void
    {
        $this->solve('2026-10-31');
        $this->solve('2026-11-01');
        // Still 31 October in UTC, 1 November in Auckland
        $clock = new MockClock('2026-10-31 20:00:00 UTC');
        self::assertSame(1, $this->numbers($clock)?->thisMonth);

        $this->database->executeStatement("UPDATE player SET timezone = 'Pacific/Auckland' WHERE id = :id", ['id' => $this->player->id->toString()]);
        self::assertSame(1, $this->numbers($clock)?->thisMonth);
        $this->solve('2026-11-01');
        self::assertSame(2, $this->numbers($clock)?->thisMonth);
    }

    /** "January 2027" is of its month, "2027" of no month: it only stands on 1 January. Both are of their year. */
    public function testAResultKnownToItsMonthOrYearOnly(): void
    {
        $january = new MockClock('2027-01-20 12:00:00 UTC');
        $this->solve('2027-01-01', ['finished_at_precision' => 'month']);
        $this->solve('2027-01-01', ['finished_at_precision' => 'year']);
        $this->solve('2027-01-01', ['finished_at_precision' => 'year', 'player_id' => PlayerFixture::PLAYER_REGULAR, 'puzzling_type' => 'duo', 'puzzlers_count' => 2, 'team' => $this->pair()]);
        $this->solve('2026-12-01', ['finished_at_precision' => 'month']);
        $this->solve('2026-01-01', ['finished_at_precision' => 'year']);

        $numbers = $this->numbers($january);
        self::assertNotNull($numbers);
        self::assertSame([5, 1, 3, 2], [$numbers->solved, $numbers->thisMonth, $numbers->thisYear, $numbers->lastYear]);
        // The Statistics page's list of months says the same
        self::assertSame(
            ['2027-01' => 1, '2026-12' => 1],
            self::getContainer()->get(GetPlayerSolvedPuzzles::class)->countSolvesPerMonth($this->player->id->toString()),
        );
    }

    /** The rating; without one this year, in January last year - and nothing rather than a second zero */
    public function testWhatStandsThird(): void
    {
        $this->solve('2025-06-01');
        self::assertNull($this->numbers()?->third(), 'nothing this year');

        $this->solve('2026-02-01');
        self::assertSame('this_year', $this->numbers()?->third());
        self::assertSame('last_year', $this->numbers(new MockClock('2027-01-05 12:00:00 UTC'))?->third());
        self::assertNull($this->numbers(new MockClock('2028-01-05 12:00:00 UTC'))?->third());

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        // Of another size: the card shows 500 pieces
        $entityManager->persist(new PlayerElo(Uuid::uuid7(), $this->player, 1000, TestClock::now(), 0.4321));
        $entityManager->flush();
        self::assertSame('this_year', $this->numbers()?->third());

        $entityManager->persist(new PlayerElo(Uuid::uuid7(), $this->player, 500, TestClock::now(), 0.7416));
        $entityManager->flush();
        self::assertSame('rating', $this->numbers()?->third());
        self::assertSame(742, $this->numbers()?->rating, 'points, as on the MSP Rating page');

        // Who left the rankings sees no rating, as in the apps' widget
        $this->database->executeStatement('UPDATE player SET ranking_opted_out = true WHERE id = :id', ['id' => $this->player->id->toString()]);
        self::assertSame('this_year', $this->numbers()?->third());
    }

    /** The page a player comes back to after adding a result: right each time, and no zeros before the first one */
    public function testTheCardOnThePage(): void
    {
        TestingLogin::asPlayer($this->browser, $this->player->id->toString());
        self::assertNull($this->card(), 'no numbers before the first solve');

        $this->solve('2024-05-01');
        self::assertSame(['Solved' => '1', 'This month' => '0'], $this->card());

        $this->solve('2026-10-14');
        self::assertSame(['Solved' => '2', 'This month' => '1', 'This year' => '1'], $this->card());
        self::assertTrue($this->browser->getResponse()->headers->hasCacheControlDirective('no-store'));
    }

    /** @return null|array<string, string> */
    private function card(): null|array
    {
        $page = $this->browser->request('GET', '/en/me');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $page->filter('a.me-card .native-menu-me-name'));
        $numbers = $page->filter('a.me-card [data-testid="me-numbers"]');

        return $numbers->count() === 0 ? null : array_combine(
            $numbers->filter('dt')->each(static fn ($word): string => trim($word->text())),
            $numbers->filter('.numbers__value')->each(static fn ($value): string => trim($value->text())),
        );
    }

    /** @phpstan-impure */
    private function numbers(MockClock $clock = new MockClock(TestClock::FROZEN_NOW . ' UTC')): null|MyNumbers
    {
        $container = self::getContainer();
        $profile = $container->get(GetPlayerProfile::class)->byUserId((string) $this->player->userId);

        return new GetMyNumbers($this->database, $clock, $container->get(HiddenPlayers::class))->of($profile);
    }

    private function pair(): string
    {
        return json_encode(['team_id' => null, 'puzzlers' => [
            ['player_id' => $this->player->id->toString(), 'player_name' => null],
            ['player_id' => PlayerFixture::PLAYER_REGULAR, 'player_name' => null],
        ]], JSON_THROW_ON_ERROR);
    }

    /** @param array<string, null|int|string> $with */
    private function solve(string $finishedAt, array $with = []): void
    {
        $this->database->insert('puzzle_solving_time', [
            'id' => Uuid::uuid7()->toString(),
            'player_id' => $this->player->id->toString(),
            'puzzle_id' => PuzzleFixture::PUZZLE_500_01,
            'seconds_to_solve' => 3725,
            'tracked_at' => $finishedAt,
            'finished_at' => $finishedAt,
            'verified' => 'true',
            'puzzlers_count' => 1,
            'puzzling_type' => 'solo',
            ...$with,
        ]);
    }
}
