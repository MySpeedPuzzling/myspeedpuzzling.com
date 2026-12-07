<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Doctrine\DBAL\Connection;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Message\RefreshPopularPuzzles;
use SpeedPuzzling\Web\MessageHandler\RefreshPopularPuzzlesHandler;
use SpeedPuzzling\Web\Results\PopularPuzzle;
use SpeedPuzzling\Web\Results\PopularRankingPayload;
use SpeedPuzzling\Web\Services\PopularPuzzles;
use SpeedPuzzling\Web\Tests\PopularPuzzlesSeeding;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\PopularWindow;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * `myspeedpuzzling:refresh-popular-puzzles` -> RefreshPopularPuzzles -> the handler recomputes every entry and writes it
 * over the old one (docs/features/puzzle-overview/popular-puzzles.md "Caching and performance") - and the command writes
 * exactly the entries the page reads: same pool, same keys, from another container.
 */
final class RefreshPopularPuzzlesHandlerTest extends KernelTestCase
{
    use PopularPuzzlesSeeding;

    /** @var list<string> */
    private array $players;

    protected function setUp(): void
    {
        self::bootKernel();
        self::quietFixtures();
        self::clearPopularCache();
        $this->players = self::seedPopularPlayers(5);
    }

    protected function tearDown(): void
    {
        self::clearPopularCache();
        parent::tearDown();
    }

    public function testTheRefreshOverwritesTheEntriesWithoutDeletingThem(): void
    {
        $first = self::seedPopularPuzzle('Before The Refresh');
        self::seedPopularResults($first, $this->players);

        $popular = self::getContainer()->get(PopularPuzzles::class);
        self::assertSame([$first], $this->weekIds($popular));

        // New results: the entry read from the cache still holds the old ranking until the refresh
        $second = self::seedPopularPuzzle('After The Refresh');
        self::seedPopularResults($second, [...$this->players, ...self::seedPopularPlayers(1)]);
        self::assertSame([$first], $this->weekIds($popular));

        $result = (self::getContainer()->get(RefreshPopularPuzzlesHandler::class))(new RefreshPopularPuzzles());

        self::assertTrue($result['saved']);
        self::assertSame([PopularPuzzles::KEY_WEEK, PopularPuzzles::KEY_MONTH, PopularPuzzles::KEY_STRIPS, PopularPuzzles::KEY_ALL_TIME, PopularPuzzles::KEY_STARTING_COUNT], array_keys($result['payloads']));
        self::assertArrayHasKey('all time: puzzles', $result['statements']);
        self::assertArrayHasKey('week: ranking', $result['statements']);
        self::assertArrayHasKey('trending', $result['statements']);
        self::assertArrayHasKey('strips: events this week', $result['statements']);
        self::assertSame([$second, $first], $this->weekIds($popular));
    }

    public function testEveryEntryIsComputedAtTheClocksNow(): void
    {
        self::getContainer()->set(ClockInterface::class, new MockClock(TestClock::now()->modify('+1 hour')));

        (self::getContainer()->get(RefreshPopularPuzzlesHandler::class))(new RefreshPopularPuzzles());

        /** @var CacheItemPoolInterface $pool */
        $pool = self::getContainer()->get('popular_puzzles_cache');
        $week = $pool->getItem(PopularPuzzles::KEY_WEEK)->get();
        self::assertInstanceOf(PopularRankingPayload::class, $week);
        self::assertEquals(TestClock::now()->modify('+1 hour'), $week->computedAt);
    }

    /**
     * The console and the web run in separate processes (containers of the same image): the entry the command writes
     * must be the one the page reads. The command runs in one kernel, the page's read in a fresh one; the results are
     * changed in between, so a read that missed the entry would compute something else.
     */
    public function testTheCommandWritesTheEntriesThePageReads(): void
    {
        $puzzleId = self::seedPopularPuzzle('Written By The Command');
        self::seedPopularResults($puzzleId, $this->players);

        $kernel = self::$kernel;
        self::assertNotNull($kernel);
        $tester = new CommandTester((new Application($kernel))->find('myspeedpuzzling:refresh-popular-puzzles'));
        $tester->execute([]);
        $tester->assertCommandIsSuccessful();
        $output = $tester->getDisplay();

        foreach ([PopularPuzzles::KEY_WEEK, PopularPuzzles::KEY_MONTH, PopularPuzzles::KEY_STRIPS, 'week: ranking', 'default view, warm'] as $line) {
            self::assertStringContainsString($line, $output);
        }

        // Computed now, the week would be empty
        self::getContainer()->get(Connection::class)->executeStatement(
            'UPDATE puzzle_solving_time SET suspicious = true WHERE puzzle_id = :id',
            ['id' => $puzzleId],
        );

        // Another container, as the web's would be (DAMA keeps the test's transaction across the reboot)
        self::ensureKernelShutdown();
        self::bootKernel();

        $list = self::getContainer()->get(PopularPuzzles::class)->list(PopularWindow::Week);
        self::assertSame([$puzzleId], array_map(static fn (PopularPuzzle $entry): string => $entry->puzzle->puzzleId, $list->entries), 'The page did not read the entry the command wrote.');
    }

    /**
     * @return list<string>
     */
    private function weekIds(PopularPuzzles $popular): array
    {
        return array_map(static fn (PopularPuzzle $entry): string => $entry->puzzle->puzzleId, $popular->list(PopularWindow::Week)->entries);
    }
}
