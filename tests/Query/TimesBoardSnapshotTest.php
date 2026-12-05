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
 * The Times boards read from the shared TimesBoardSnapshot exactly what they read live, for every viewer - and a new
 * time counts at once; only a change of an older time of somebody else waits for the snapshot's next build.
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
        $this->database->executeStatement(
            'UPDATE puzzle_solving_time SET tracked_at = ' . TestClock::SQL_NOW . ' WHERE player_id = :playerId',
            ['playerId' => $seeded[0]],
        );
        $after = $this->soloShared->window(500, null, 3);

        self::assertNotSame($seeded[0], $before->rows[0]->playerId);
        self::assertSame($seeded[0], $after->rows[0]->playerId);
        self::assertSame($before->total + 1, $after->total);
        self::assertSame(self::describe($this->soloLive->window(500, null, 3)), self::describe($after));
    }

    public function testAChangeOfSomebodyElsesOlderTimeWaitsForTheNextBuildButTheViewersOwnDoesNot(): void
    {
        $this->soloShared->window(500, null, 3, viewerPlayerId: PlayerFixture::PLAYER_WITH_STRIPE);

        // An older time of the viewer (PLAYER_REGULAR) and of somebody else (PLAYER_WITH_STRIPE) become the fastest
        foreach ([PlayerFixture::PLAYER_REGULAR => 3, PlayerFixture::PLAYER_WITH_STRIPE => 2] as $playerId => $seconds) {
            $this->database->executeStatement(
                "UPDATE puzzle_solving_time SET seconds_to_solve = :seconds WHERE id = (
                    SELECT pst.id FROM puzzle_solving_time pst INNER JOIN puzzle p ON p.id = pst.puzzle_id
                    WHERE pst.player_id = :playerId AND pst.puzzling_type = 'solo' AND p.pieces_count = 500 AND pst.suspicious = false AND pst.seconds_to_solve > 0
                    ORDER BY pst.id LIMIT 1
                )",
                ['seconds' => $seconds, 'playerId' => $playerId],
            );
        }

        $shared = $this->soloShared->window(500, null, 3, viewerPlayerId: PlayerFixture::PLAYER_REGULAR);
        self::assertSame(PlayerFixture::PLAYER_REGULAR, $shared->rows[0]->playerId, 'The viewer\'s own change is read live');
        self::assertSame(0, $shared->ownPosition);

        $live = $this->soloLive->window(500, null, 3, viewerPlayerId: PlayerFixture::PLAYER_REGULAR);
        self::assertSame(PlayerFixture::PLAYER_WITH_STRIPE, $live->rows[0]->playerId);

        // The next build has it
        $this->snapshotCache->clear();
        self::assertSame(self::describe($live), self::describe($this->soloShared->window(500, null, 3, viewerPlayerId: PlayerFixture::PLAYER_REGULAR)));
    }

    public function testAPlayerTurningPrivateAfterTheBuildIsMaskedUntilTheNextBuild(): void
    {
        $seeded = $this->seedSoloSolvers(PuzzleFixture::PUZZLE_500_05, 1, firstSeconds: 1);
        self::assertSame($seeded[0], $this->soloShared->window(500, null, 3)->rows[0]->playerId);

        $this->database->executeStatement('UPDATE player SET is_private = true WHERE id = :playerId', ['playerId' => $seeded[0]]);

        // Still in the snapshot's pool, but the row's details are read now: masked like any private player
        $stale = $this->soloShared->window(500, null, 3);
        self::assertSame($seeded[0], $stale->rows[0]->playerId);
        self::assertTrue($stale->rows[0]->isPrivate);

        $this->snapshotCache->clear();
        self::assertNotContains($seeded[0], array_map(static fn ($row): string => $row->playerId, $this->soloShared->window(500, null, 3)->rows));
    }

    public function testADeletedBestTimeLeavesItsRowOutUntilTheNextBuild(): void
    {
        $seeded = $this->seedSoloSolvers(PuzzleFixture::PUZZLE_500_05, 1, firstSeconds: 1);
        $before = $this->soloShared->window(500, null, 3);
        self::assertSame($seeded[0], $before->rows[0]->playerId);

        $this->database->executeStatement('DELETE FROM puzzle_solving_time WHERE player_id = :playerId', ['playerId' => $seeded[0]]);

        // The snapshot still counts the entry (its place and the total stay), its row has no time left to show
        $stale = $this->soloShared->window(500, null, 3);
        self::assertNotContains($seeded[0], array_map(static fn ($row): string => $row->playerId, $stale->rows));
        self::assertSame($before->total, $stale->total);

        $this->snapshotCache->clear();
        self::assertSame(self::describe($this->soloLive->window(500, null, 3)), self::describe($this->soloShared->window(500, null, 3)));
    }

    public function testAViewerWhoHidesSomebodyReadsTheBoardLive(): void
    {
        $snapshot = new TimesBoardSnapshot(new ArrayAdapter(), self::getContainer()->get(ClockInterface::class));
        $calls = 0;

        self::assertNull($snapshot->bestTimes(false, 'solo|500|', static function () use (&$calls): array {
            $calls++;

            return [];
        }));
        self::assertSame(0, $calls);
    }

    public function testTheSnapshotHoldsArrayLiteralsOfWellFormedRowsOnly(): void
    {
        self::assertSame(
            ['entries' => '{018d0000-0000-0000-0000-000000000001}', 'seconds' => '{42}'],
            TimesBoardSnapshot::arrays([
                ['entry_id' => '018d0000-0000-0000-0000-000000000001', 'best_seconds' => '42'],
                ['entry_id' => "x'}", 'best_seconds' => 1],
                ['entry_id' => '018d0000-0000-0000-0000-000000000002', 'best_seconds' => null],
            ]),
        );
        self::assertSame(['entries' => '{}', 'seconds' => '{}'], TimesBoardSnapshot::arrays([]));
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
