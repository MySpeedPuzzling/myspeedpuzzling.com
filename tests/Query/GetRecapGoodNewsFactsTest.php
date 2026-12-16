<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Query;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Query\GetRecapGoodNewsFacts;
use SpeedPuzzling\Web\Results\RecapGoodNewsFacts;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleSolvingTimeFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The facts behind the recap's good-news line: TIME_42 (PLAYER_WITH_STRIPE, solo, 7000 s) with a history written here -
 * every other row of the puzzle, the player and the size is cleared first, so each number is ours.
 */
final class GetRecapGoodNewsFactsTest extends KernelTestCase
{
    private Connection $database;
    private GetRecapGoodNewsFacts $query;

    protected function setUp(): void
    {
        $this->database = self::getContainer()->get(Connection::class);
        $this->query = self::getContainer()->get(GetRecapGoodNewsFacts::class);

        $this->database->executeStatement(
            'UPDATE puzzle_solving_time SET suspicious = true WHERE id <> :id AND (puzzle_id = (SELECT puzzle_id FROM puzzle_solving_time WHERE id = :id) OR player_id = :player OR team::text LIKE :member)',
            ['id' => PuzzleSolvingTimeFixture::TIME_42, 'player' => PlayerFixture::PLAYER_WITH_STRIPE, 'member' => '%' . PlayerFixture::PLAYER_WITH_STRIPE . '%'],
        );
        $this->database->executeStatement('UPDATE puzzle_solving_time SET first_attempt = true WHERE id = :id', ['id' => PuzzleSolvingTimeFixture::TIME_42]);
    }

    public function testAFirstResultHasNothingToCompareWith(): void
    {
        self::assertEquals(new RecapGoodNewsFacts(suspicious: false, firstTry: true, nthResult: 1, nthThisMonth: $this->facts()->nthThisMonth), $this->facts());
        self::assertLessThanOrEqual(1, $this->facts()->nthThisMonth);
    }

    public function testTheOwnEarlierTimes(): void
    {
        $this->add(9000, 40);
        $this->add(7500, 30);
        $this->add(8000, 20);
        // Never compared with: waiting for verification, solved after this one, a pair
        $this->add(101, 15, ['suspicious' => true]);
        $this->add(102, -1);
        $this->add(103, 15, ['puzzling_type' => 'duo', 'puzzlers_count' => 2]);
        $this->add(104, 15, ['seconds_to_solve' => null]);

        $facts = $this->facts();
        self::assertSame(7500, $facts->previousBest);
        self::assertSame(8000, $facts->previousLast);
        self::assertSame(9000, $facts->previousFirst);
        self::assertSame(7500, $facts->previousBestAtSize);
        self::assertSame(3, $facts->resultsAtSize);
        self::assertNull($facts->usualAtSize, 'Three results are no habit');
        // Counted as results: the three, the pair, the one without a time - and this one
        self::assertSame(6, $facts->nthResult);

        // "New personal best" has to beat an unboxed time too
        $this->add(6000, 15, ['unboxed' => true]);
        self::assertSame(6000, $this->facts()->previousBest);
        self::assertNull($this->facts()->previousLast, '"Why?" names the last boxed time');
        self::assertSame(9000, $this->facts()->previousFirst);
        self::assertSame(6000, $this->facts()->previousBestAtSize);

        // An unboxed solve is compared with the unboxed one before it
        $this->database->executeStatement('UPDATE puzzle_solving_time SET unboxed = true WHERE id = :id', ['id' => PuzzleSolvingTimeFixture::TIME_42]);
        self::assertSame(6000, $this->facts()->previousLast);
        self::assertTrue($this->facts()->previousLastUnboxed);
    }

    public function testTheUsualTimeOfTheYearAndOfTheYearBefore(): void
    {
        foreach ([7000, 7100, 7200, 7300, 7400] as $index => $seconds) {
            $this->add($seconds, 30 + $index);
            $this->add($seconds + 2000, 400 + $index);
        }

        $this->add(10, 25, ['unboxed' => true]);
        $this->add(11, 26, ['unboxed' => true]);

        $facts = $this->facts();
        self::assertSame(7200, $facts->usualAtSize, 'The habit is of boxed times');
        self::assertSame(9200, $facts->usualAtSizeYearEarlier);
    }

    public function testOthersAreCountedNeverNamed(): void
    {
        $this->add(7500, 10, ['player_id' => PlayerFixture::PLAYER_REGULAR, 'first_attempt' => true]);
        $this->add(6500, 10, ['player_id' => PlayerFixture::PLAYER_ADMIN, 'first_attempt' => true]);
        $this->add(9500, 9, ['player_id' => PlayerFixture::PLAYER_ADMIN, 'first_attempt' => false]);
        // An imported result has no tracker: a finisher, never a compared first try
        $this->add(9500, 9, ['player_id' => null, 'first_attempt' => true]);

        $facts = $this->facts();
        self::assertSame(2, $facts->othersFirstTries);
        self::assertSame(1, $facts->othersSlower);
        self::assertSame(3, $facts->finishersBefore);

        // Out of the rankings: not compared with anybody, in either direction
        $this->database->executeStatement('UPDATE player SET ranking_opted_out = true WHERE id = :id', ['id' => PlayerFixture::PLAYER_REGULAR]);
        self::assertSame(1, $this->facts()->othersFirstTries);
        $this->database->executeStatement('UPDATE player SET ranking_opted_out = true WHERE id = :id', ['id' => PlayerFixture::PLAYER_WITH_STRIPE]);
        self::assertSame(0, $this->facts()->othersFirstTries);
        self::assertSame(3, $this->facts()->finishersBefore);
    }

    /**
     * A result known to its year only stands on 1 January (docs/features/data-import/date-precision.md) - it is no
     * puzzle "of this month"
     */
    public function testAResultKnownToItsYearIsInNoMonth(): void
    {
        // The recap opens in the month of the solve
        $this->database->executeStatement('UPDATE puzzle_solving_time SET tracked_at = :now, finished_at = :now WHERE id = :id', ['id' => PuzzleSolvingTimeFixture::TIME_42, 'now' => TestClock::FROZEN_NOW]);
        $monthStart = TestClock::now()->modify('first day of this month')->setTime(0, 0)->format('Y-m-d H:i:s');
        $this->add(7500, 0, ['tracked_at' => $monthStart, 'finished_at' => $monthStart, 'finished_at_precision' => 'year']);
        self::assertSame(1, $this->facts()->nthThisMonth);
        self::assertSame(2, $this->facts()->nthResult);

        $this->add(7600, 0, ['tracked_at' => $monthStart, 'finished_at' => $monthStart, 'finished_at_precision' => 'month']);
        self::assertSame(2, $this->facts()->nthThisMonth);
    }

    public function testOnlyASoloTimeOfAPlayer(): void
    {
        self::assertNull($this->query->ofTime(PuzzleSolvingTimeFixture::TIME_12), 'A pair result');
        self::assertNull($this->query->ofTime('019b0000-0000-7000-8000-00000000dead'));
    }

    private function facts(): RecapGoodNewsFacts
    {
        $facts = $this->query->ofTime(PuzzleSolvingTimeFixture::TIME_42);
        self::assertNotNull($facts);

        return $facts;
    }

    /**
     * A copy of TIME_42 solved and added this many days before it
     *
     * @param array<string, null|bool|int|string> $with
     */
    private function add(int $seconds, int $daysBefore, array $with = []): void
    {
        $this->database->executeStatement(
            <<<'SQL'
            INSERT INTO puzzle_solving_time
            SELECT (jsonb_populate_record(t, jsonb_build_object(
                'id', gen_uuid_v7(),
                'seconds_to_solve', :seconds::int,
                'first_attempt', false,
                'tracked_at', t.tracked_at - make_interval(days => :days::int),
                'finished_at', COALESCE(t.finished_at, t.tracked_at) - make_interval(days => :days::int)
            ) || :with::jsonb)).*
            FROM puzzle_solving_time t
            WHERE t.id = :id
            SQL,
            ['id' => PuzzleSolvingTimeFixture::TIME_42, 'seconds' => $seconds, 'days' => $daysBefore, 'with' => json_encode($with, flags: JSON_THROW_ON_ERROR | JSON_FORCE_OBJECT)],
        );
    }
}
