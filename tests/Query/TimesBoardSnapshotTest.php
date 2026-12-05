<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Query;

use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Query\GetFastestGroups;
use SpeedPuzzling\Web\Query\GetFastestPairs;
use SpeedPuzzling\Web\Query\GetFastestPlayers;
use SpeedPuzzling\Web\Results\LeaderboardSlice;
use SpeedPuzzling\Web\Services\HiddenPlayers;
use SpeedPuzzling\Web\Services\PrivateProfileAccess;
use SpeedPuzzling\Web\Services\TimesBoardGuestCache;
use SpeedPuzzling\Web\Services\TimesBoardSnapshot;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\LeaderboardSeeding;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\CountryCode;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

/**
 * The Times boards read from the shared TimesBoardSnapshot exactly what they read live, for every viewer: a new time,
 * a changed or deleted best, a player turning private or moving country count at once. Only an older time of somebody
 * else edited to faster than their stored best waits for the snapshot's next build.
 * (The snapshot is off in the test environment, so the other board tests read live; here it is switched on.)
 */
final class TimesBoardSnapshotTest extends KernelTestCase
{
    use LeaderboardSeeding;

    private Connection $database;
    private ArrayAdapter $snapshotCache;
    private GetFastestPlayers $soloLive;
    private GetFastestPlayers $soloShared;
    private GetFastestPairs $pairsLive;
    private GetFastestPairs $pairsShared;
    private GetFastestGroups $groupsLive;
    private GetFastestGroups $groupsShared;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $this->database = $container->get(Connection::class);
        $clock = $container->get(ClockInterface::class);
        $hiddenPlayers = $container->get(HiddenPlayers::class);
        $privateProfileAccess = $container->get(PrivateProfileAccess::class);
        $guestCache = new TimesBoardGuestCache(new ArrayAdapter(), enabled: false);
        $off = new TimesBoardSnapshot(new ArrayAdapter(), $clock, enabled: false);
        $this->snapshotCache = new ArrayAdapter();
        $on = new TimesBoardSnapshot($this->snapshotCache, $clock);

        $this->soloLive = new GetFastestPlayers($this->database, $clock, $hiddenPlayers, $guestCache, $off);
        $this->soloShared = new GetFastestPlayers($this->database, $clock, $hiddenPlayers, $guestCache, $on);
        $this->pairsLive = new GetFastestPairs($this->database, $privateProfileAccess, $clock, $hiddenPlayers, $guestCache, $off);
        $this->pairsShared = new GetFastestPairs($this->database, $privateProfileAccess, $clock, $hiddenPlayers, $guestCache, $on);
        $this->groupsLive = new GetFastestGroups($this->database, $privateProfileAccess, $clock, $hiddenPlayers, $guestCache, $off);
        $this->groupsShared = new GetFastestGroups($this->database, $privateProfileAccess, $clock, $hiddenPlayers, $guestCache, $on);
    }

    public function testEveryBoardReadsTheSameFromTheSnapshotAsLiveForEveryViewer(): void
    {
        // Faster than every fixture time, so the fixture viewers stand further down with rows around them
        $this->seedSoloSolvers(PuzzleFixture::PUZZLE_500_05, 12, firstSeconds: 10);

        $viewers = [null, PlayerFixture::PLAYER_REGULAR, PlayerFixture::PLAYER_PRIVATE, PlayerFixture::PLAYER_WITH_STRIPE];
        $boards = [
            'solo' => [$this->soloLive, $this->soloShared, [500, 1000]],
            'pairs' => [$this->pairsLive, $this->pairsShared, [500, 1000]],
            'groups' => [$this->groupsLive, $this->groupsShared, [500, 1000]],
        ];

        foreach ($boards as $type => [$live, $shared, $piecesCounts]) {
            foreach ($piecesCounts as $pieces) {
                foreach ([null, CountryCode::cz] as $country) {
                    foreach ($viewers as $viewer) {
                        $expected = self::describe($live->window($pieces, $country, 5, 2, 2, $viewer));
                        $label = sprintf('%s %d %s viewer %s', $type, $pieces, $country->name ?? 'world', $viewer ?? 'guest');

                        // The first read builds the snapshot, the second reads it
                        self::assertSame($expected, self::describe($shared->window($pieces, $country, 5, 2, 2, $viewer)), $label . ' (build)');
                        self::assertSame($expected, self::describe($shared->window($pieces, $country, 5, 2, 2, $viewer)), $label . ' (cached)');
                    }
                }
            }
        }
    }

    public function testANewTimeCountsAtOnceForEverybody(): void
    {
        $before = $this->soloShared->window(500, null, 3);

        // Saved now (TestClock), after the snapshot was taken - somebody else's, read by a guest
        $seeded = $this->seedSoloSolvers(PuzzleFixture::PUZZLE_500_05, 1, firstSeconds: 1);
        $this->trackNow('player_id = :entry', $seeded[0]);
        $after = $this->soloShared->window(500, null, 3);

        self::assertNotSame($seeded[0], $before->rows[0]->playerId);
        self::assertSame($seeded[0], $after->rows[0]->playerId);
        self::assertSame($before->total + 1, $after->total);
        self::assertSame(self::describe($this->soloLive->window(500, null, 3)), self::describe($after));
    }

    /**
     * An entry with two times saved since the snapshot counts once - for a guest too (no viewer row to fold it into)
     */
    public function testAnEntryWithSeveralNewTimesCountsOnceOnEveryBoard(): void
    {
        // [live, shared, the board's type, the entry column, the type of the fixture time copied]: the fixtures have no
        // team times, so a pair's time is copied as a team's
        $boards = [
            'solo' => [$this->soloLive, $this->soloShared, 'solo', 'player_id', 'solo'],
            'pairs' => [$this->pairsLive, $this->pairsShared, 'duo', 'puzzling_team_id', 'duo'],
            'groups' => [$this->groupsLive, $this->groupsShared, 'team', 'puzzling_team_id', 'duo'],
        ];

        foreach ($boards as $type => [$live, $shared, $boardType, $column, $sourceType]) {
            $source = $this->database->fetchAssociative(
                "SELECT pst.id, p.pieces_count FROM puzzle_solving_time pst INNER JOIN puzzle p ON p.id = pst.puzzle_id
                WHERE pst.puzzling_type = :sourceType AND pst.seconds_to_solve > 0 AND pst.suspicious = false AND pst.{$column} IS NOT NULL
                ORDER BY pst.id LIMIT 1",
                ['sourceType' => $sourceType],
            );
            self::assertIsArray($source, $type . ': fixtures need a time to copy');
            self::assertIsNumeric($source['pieces_count']);
            $pieces = (int) $source['pieces_count'];
            $shared->window($pieces, null, 10);

            // Two new times of one entry, saved after the snapshot was built
            foreach ([5, 6] as $slower) {
                $this->database->executeStatement(
                    'INSERT INTO puzzle_solving_time (id, player_id, puzzle_id, seconds_to_solve, tracked_at, finished_at, verified, first_attempt, puzzling_type, team, puzzling_team_id)
                    SELECT gen_random_uuid(), player_id, puzzle_id, seconds_to_solve + :slower, ' . TestClock::SQL_NOW . ', finished_at, true, false, :boardType, team, puzzling_team_id
                    FROM puzzle_solving_time WHERE id = :id',
                    ['slower' => $slower, 'boardType' => $boardType, 'id' => $source['id']],
                );
            }

            foreach ([null, PlayerFixture::PLAYER_REGULAR] as $viewer) {
                self::assertSame(
                    self::describe($live->window($pieces, null, 10, 2, 2, $viewer)),
                    self::describe($shared->window($pieces, null, 10, 2, 2, $viewer)),
                    $type . ' viewer ' . ($viewer ?? 'guest'),
                );
            }
        }
    }

    public function testAChangedBestTimeCountsAtOnceButAFasterOlderTimeOfSomebodyElseWaitsForTheNextBuild(): void
    {
        // Solvers with bests of 2, 3 and 4 seconds; the third also has a slow time
        $seeded = $this->seedSoloSolvers(PuzzleFixture::PUZZLE_500_05, 3, firstSeconds: 1);
        $this->seedSoloTime(PuzzleFixture::PUZZLE_500_05, $seeded[2], 900);
        $this->soloShared->window(500, null, 3);

        // A best edited to worse, and a best marked for verification: both read at once
        $this->database->executeStatement('UPDATE puzzle_solving_time SET seconds_to_solve = 800 WHERE player_id = :entry AND seconds_to_solve = 2', ['entry' => $seeded[0]]);
        self::assertSame(self::describe($this->soloLive->window(500, null, 3)), self::describe($this->soloShared->window(500, null, 3)));

        $this->database->executeStatement('UPDATE puzzle_solving_time SET suspicious = true WHERE player_id = :entry AND seconds_to_solve = 3', ['entry' => $seeded[1]]);
        self::assertSame(self::describe($this->soloLive->window(500, null, 3)), self::describe($this->soloShared->window(500, null, 3)));

        // A time that is not the stored best, edited to the fastest of all: the stored best still checks out
        $this->database->executeStatement('UPDATE puzzle_solving_time SET seconds_to_solve = 1 WHERE player_id = :entry AND seconds_to_solve = 900', ['entry' => $seeded[2]]);
        self::assertSame(4, $this->soloShared->window(500, null, 3)->rows[0]->time);
        self::assertSame(1, $this->soloLive->window(500, null, 3)->rows[0]->time);

        // ... unless it is the viewer's own
        self::assertSame(1, $this->soloShared->window(500, null, 3, viewerPlayerId: $seeded[2])->rows[0]->time);

        $this->snapshotCache->clear();
        self::assertSame(self::describe($this->soloLive->window(500, null, 3)), self::describe($this->soloShared->window(500, null, 3)));
    }

    public function testAPlayerTurningPrivateLeavesTheBoardAtOnce(): void
    {
        $seeded = $this->seedSoloSolvers(PuzzleFixture::PUZZLE_500_05, 1, firstSeconds: 1);
        self::assertSame($seeded[0], $this->soloShared->window(500, null, 3)->rows[0]->playerId);

        $this->database->executeStatement('UPDATE player SET is_private = true WHERE id = :playerId', ['playerId' => $seeded[0]]);

        self::assertSame(self::describe($this->soloLive->window(500, null, 3)), self::describe($this->soloShared->window(500, null, 3)));
        self::assertNotContains($seeded[0], array_map(static fn ($row): string => $row->playerId, $this->soloShared->window(500, null, 3)->rows));
    }

    public function testADeletedBestTimeCountsAtOnce(): void
    {
        $seeded = $this->seedSoloSolvers(PuzzleFixture::PUZZLE_500_05, 1, firstSeconds: 1);
        $before = $this->soloShared->window(500, null, 3);
        self::assertSame($seeded[0], $before->rows[0]->playerId);

        $this->database->executeStatement('DELETE FROM puzzle_solving_time WHERE player_id = :playerId', ['playerId' => $seeded[0]]);

        $after = $this->soloShared->window(500, null, 3);
        self::assertSame(self::describe($this->soloLive->window(500, null, 3)), self::describe($after));
        self::assertSame($before->total - 1, $after->total);
    }

    public function testACountryBoardReadsTheCountryNow(): void
    {
        $seeded = $this->seedSoloSolvers(PuzzleFixture::PUZZLE_500_05, 1, firstSeconds: 1);
        $this->soloShared->window(500, CountryCode::cz, 3);

        $this->database->executeStatement("UPDATE player SET country = 'cz' WHERE id = :playerId", ['playerId' => $seeded[0]]);

        self::assertSame($seeded[0], $this->soloShared->window(500, CountryCode::cz, 3)->rows[0]->playerId);
        self::assertSame(self::describe($this->soloLive->window(500, CountryCode::cz, 3)), self::describe($this->soloShared->window(500, CountryCode::cz, 3)));
    }

    public function testAViewerWhoHidesSomebodyReadsTheBoardLive(): void
    {
        $snapshot = new TimesBoardSnapshot(new ArrayAdapter(), self::getContainer()->get(ClockInterface::class));
        $calls = 0;

        self::assertNull($snapshot->bestTimes(false, 'solo|500', static function () use (&$calls): array {
            $calls++;

            return [];
        }));
        self::assertSame(0, $calls);
    }

    public function testTheSnapshotHoldsArrayLiteralsOfWellFormedRowsOnly(): void
    {
        self::assertSame(
            [
                'entries' => '{018d0000-0000-0000-0000-000000000001}',
                'seconds' => '{42}',
                'times' => '{018d0006-0000-0000-0000-000000000012}',
            ],
            TimesBoardSnapshot::arrays([
                ['entry_id' => '018d0000-0000-0000-0000-000000000001', 'best' => '000000042018d0006-0000-0000-0000-000000000012'],
                ['entry_id' => "x'}", 'best' => '000000001018d0006-0000-0000-0000-000000000012'],
                ['entry_id' => '018d0000-0000-0000-0000-000000000002', 'best' => null],
                ['entry_id' => '018d0000-0000-0000-0000-000000000003', 'best' => "000000001x'}"],
            ]),
        );
        self::assertSame(['entries' => '{}', 'seconds' => '{}', 'times' => '{}'], TimesBoardSnapshot::arrays([]));
    }

    private function trackNow(string $condition, string $entry): void
    {
        $this->database->executeStatement(
            'UPDATE puzzle_solving_time SET tracked_at = ' . TestClock::SQL_NOW . ' WHERE ' . $condition,
            ['entry' => $entry],
        );
    }

    /**
     * @param LeaderboardSlice<\SpeedPuzzling\Web\Results\SolvedPuzzle> $slice
     * @return array<string, mixed>
     */
    private static function describe(LeaderboardSlice $slice): array
    {
        return [
            'times' => array_map(static fn ($row): string => $row->timeId, $slice->rows),
            'ranks' => $slice->ranks,
            'positions' => $slice->positions,
            'total' => $slice->total,
            'own' => $slice->ownPosition,
            'line' => $slice->viewerPosition === null ? null : get_object_vars($slice->viewerPosition),
            'closest' => $slice->closestBetter,
        ];
    }
}
