<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests;

use Doctrine\Bundle\DoctrineBundle\DataCollector\DoctrineDataCollector;
use PHPUnit\Framework\Attributes\After;
use Symfony\Bridge\Doctrine\Middleware\Debug\DebugDataHolder;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\Cache\Adapter\TraceableAdapter;
use Symfony\Component\HttpKernel\Profiler\Profile;

/**
 * The shared Times board snapshot (TimesBoardSnapshot) is off in the test environment (.env.test), so the canaries
 * read the boards live. A canary's board pages run once more with it on - the path production takes - through this
 * switch: the environment variable is read when a kernel builds the service, so it is set before the first request
 * (each request of a KernelBrowser boots a new kernel) and put back as it was after the test.
 *
 * The test pool is in memory and a rebooted kernel starts with an empty one, so every request would build the snapshot
 * itself and read it as just built (TimesLeaderboardSql::bestTimesFromNewSnapshot()) - never the path most production
 * requests take, a snapshot an earlier request built and this one checks (bestTimesFromSnapshot()).
 * keepTheBoardSnapshotBetweenRequests() keeps one kernel and gives it a pool on disk that a reset does not empty: the
 * first request builds, every later one reads and checks.
 */
trait TimesBoardSnapshotSwitch
{
    /** The value before the switch, put back after the test (a whole run may have it on) - null when not switched */
    private null|string $boardSnapshotBefore = null;

    /** The pool keepTheBoardSnapshotBetweenRequests() gave the kernel, emptied after the test */
    private null|FilesystemAdapter $boardSnapshotPool = null;

    private function useTheSharedBoardSnapshot(): void
    {
        $before = $_ENV['TIMES_BOARD_SNAPSHOT'] ?? $_SERVER['TIMES_BOARD_SNAPSHOT'] ?? '0';
        $this->boardSnapshotBefore = is_string($before) ? $before : '0';
        $_ENV['TIMES_BOARD_SNAPSHOT'] = '1';
        $_SERVER['TIMES_BOARD_SNAPSHOT'] = '1';
    }

    /**
     * Call right after createClient(), before the first request: one kernel (services reset between requests, like a
     * FrankenPHP worker) and a snapshot pool of this test alone
     */
    private function keepTheBoardSnapshotBetweenRequests(KernelBrowser $browser): void
    {
        $browser->disableReboot();
        $this->boardSnapshotPool = new FilesystemAdapter('tbs_' . bin2hex(random_bytes(6)), 0, sys_get_temp_dir() . '/times-board-snapshot-canary');
        // A debug container holds every pool as a TraceableAdapter - the profiler's cache collector takes nothing else
        self::getContainer()->set('times_board_snapshot_cache', new TraceableAdapter($this->boardSnapshotPool));
    }

    // Before a request whose board statements assertTheBoardWasReadFromTheSnapshot() checks
    private function profileTheNextRequest(KernelBrowser $browser): void
    {
        $browser->enableProfiler();
        /** @var DebugDataHolder $debugDataHolder */
        $debugDataHolder = $browser->getContainer()->get('doctrine.debug_data_holder'); // @phpstan-ignore symfonyContainer.privateService
        $debugDataHolder->reset();
    }

    /**
     * The profiled request read a Times board from a snapshot an earlier request built - the checks of
     * TimesLeaderboardSql::bestTimesFromSnapshot() ran (production's usual path), not a live or a just-built board
     */
    private function assertTheBoardWasReadFromTheSnapshot(KernelBrowser $browser): void
    {
        self::assertGreaterThan(0, $this->statementsContaining($browser, 'checked AS MATERIALIZED'), 'The board was not read from a snapshot built earlier - the canary does not take production\'s path.');
    }

    // A viewer who hides somebody gets a board without them, never the shared snapshot
    private function assertTheBoardWasReadLive(KernelBrowser $browser): void
    {
        // Both snapshot bodies unnest its arrays (TimesLeaderboardSql::bestTimesFromSnapshot() / ...FromNewSnapshot())
        self::assertSame(0, $this->statementsContaining($browser, 'unnest(CAST('), 'A viewer who hides somebody was given the shared snapshot.');
    }

    private function statementsContaining(KernelBrowser $browser, string $needle): int
    {
        $profile = $browser->getProfile();
        self::assertInstanceOf(Profile::class, $profile, 'Call profileTheNextRequest() before the request.');
        $collector = $profile->getCollector('db');
        self::assertInstanceOf(DoctrineDataCollector::class, $collector);
        $statements = 0;

        foreach ($collector->getQueries() as $connectionQueries) {
            foreach (is_array($connectionQueries) ? $connectionQueries : [] as $query) {
                if (is_array($query) && is_string($query['sql'] ?? null) && str_contains($query['sql'], $needle)) {
                    $statements++;
                }
            }
        }

        return $statements;
    }

    #[After]
    protected function restoreTheSharedBoardSnapshotSwitch(): void
    {
        $this->boardSnapshotPool?->clear();
        $this->boardSnapshotPool = null;

        if ($this->boardSnapshotBefore === null) {
            return;
        }

        $_ENV['TIMES_BOARD_SNAPSHOT'] = $this->boardSnapshotBefore;
        $_SERVER['TIMES_BOARD_SNAPSHOT'] = $this->boardSnapshotBefore;
        $this->boardSnapshotBefore = null;
    }
}
