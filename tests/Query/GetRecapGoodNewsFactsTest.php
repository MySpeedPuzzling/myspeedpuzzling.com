<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Query;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Query\GetRecapGoodNewsFacts;
use SpeedPuzzling\Web\Results\RecapGoodNewsFacts;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleSolvingTimeFixture;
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
        $this->add(9000, '40 days');
        $this->add(7500, '30 days');
        $this->add(8000, '20 days');
        // Never compared with: unboxed, waiting for verification, solved after this one, a pair
        $this->add(100, '15 days', ['unboxed' => true]);
        $this->add(101, '15 days', ['suspicious' => true]);
        $this->add(102, '-1 days');
        $this->add(103, '15 days', ['puzzling_type' => 'duo', 'puzzlers_count' => 2]);
        $this->add(104, '15 days', ['seconds_to_solve' => null]);

        $facts = $this->facts();
        self::assertSame(7500, $facts->previousBest);
        self::assertSame(8000, $facts->previousLast);
        self::assertSame(9000, $facts->previousFirst);
        self::assertSame(7500, $facts->previousBestAtSize);
        self::assertSame(3, $facts->resultsAtSize);
        self::assertNull($facts->usualAtSize, 'Three results are no habit');
        // Counted as results: the three, the unboxed one, the pair, the one without a time - and this one
        self::assertSame(7, $facts->nthResult);
    }

    public function testTheUsualTimeOfTheYearAndOfTheYearBefore(): void
    {
        foreach ([7000, 7100, 7200, 7300, 7400] as $index => $seconds) {
            $this->add($seconds, (30 + $index) . ' days');
            $this->add($seconds + 2000, (400 + $index) . ' days');
        }

        $facts = $this->facts();
        self::assertSame(7200, $facts->usualAtSize);
        self::assertSame(9200, $facts->usualAtSizeYearEarlier);
    }

    public function testOthersAreCountedNeverNamed(): void
    {
        $this->add(7500, '10 days', ['player_id' => PlayerFixture::PLAYER_REGULAR, 'first_attempt' => true]);
        $this->add(6500, '10 days', ['player_id' => PlayerFixture::PLAYER_ADMIN, 'first_attempt' => true]);
        $this->add(9500, '9 days', ['player_id' => PlayerFixture::PLAYER_ADMIN, 'first_attempt' => false]);
        // An imported result has no tracker: a finisher, never a compared first try
        $this->add(9500, '9 days', ['player_id' => null, 'first_attempt' => true]);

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
     * A copy of TIME_42 solved and added this long before it
     *
     * @param array<string, null|bool|int|string> $with
     */
    private function add(int $seconds, string $before, array $with = []): void
    {
        $this->database->executeStatement(
            <<<'SQL'
            INSERT INTO puzzle_solving_time
            SELECT (jsonb_populate_record(t, jsonb_build_object(
                'id', gen_uuid_v7(),
                'seconds_to_solve', :seconds::int,
                'first_attempt', false,
                'tracked_at', t.tracked_at - :before::interval,
                'finished_at', COALESCE(t.finished_at, t.tracked_at) - :before::interval
            ) || :with::jsonb)).*
            FROM puzzle_solving_time t
            WHERE t.id = :id
            SQL,
            ['id' => PuzzleSolvingTimeFixture::TIME_42, 'seconds' => $seconds, 'before' => $before, 'with' => json_encode($with, flags: JSON_THROW_ON_ERROR | JSON_FORCE_OBJECT)],
        );
    }
}
