<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Message\ComputePlayerYearRecap;
use SpeedPuzzling\Web\Message\ComputeYearRecapCommunity;
use SpeedPuzzling\Web\Query\GetYearRecapState;
use SpeedPuzzling\Web\Repository\PlayerYearRecapRepository;
use SpeedPuzzling\Web\Services\Puzzled\EnsureYearRecap;
use SpeedPuzzling\Web\Services\Puzzled\RecapFacts;
use SpeedPuzzling\Web\Services\Puzzled\YearRecapLocks;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\Puzzled\BusyYearRecapLocks;
use SpeedPuzzling\Web\Tests\Puzzled\YearRecapSeeding;
use SpeedPuzzling\Web\Tests\TestClock;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * ComputePlayerYearRecap / ComputeYearRecapCommunity (docs/features/puzzled-2026.md): computed once, recomputed only
 * while stale (RecapFreshness: 24 hours, a new RecapFacts::VERSION, frozen from January 16 of the next year - Puzzled runs through 15 January).
 *
 * Concurrency itself is the advisory lock's (YearRecapLocks): within one test connection (DAMA) an advisory lock is
 * re-entrant, so two requests at once can not be played here - the handlers ask the freshness again after taking the
 * lock, and the "another request holds the community lock" branch is played with a stand-in lock.
 */
final class ComputeYearRecapHandlersTest extends KernelTestCase
{
    private Connection $database;
    private MessageBusInterface $bus;
    private MockClock $clock;
    private GetYearRecapState $state;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $this->clock = new MockClock(TestClock::now());
        $container->set(ClockInterface::class, $this->clock);
        $this->database = $container->get(Connection::class);
        $this->bus = $container->get(MessageBusInterface::class);
        $this->state = $container->get(GetYearRecapState::class);
    }

    public function testComputedOnceThenKeptForADay(): void
    {
        $playerId = YearRecapSeeding::player($this->database, 'recaponce');
        YearRecapSeeding::result($this->database, $playerId, PuzzleFixture::PUZZLE_500_01, '2026-03-01 10:00:00');

        $this->bus->dispatch(new ComputePlayerYearRecap($playerId, 2026));
        $first = $this->state->ofPlayer($playerId, 2026);
        self::assertNotNull($first);
        self::assertSame(RecapFacts::VERSION, $first->factsVersion);
        self::assertSame(1, $this->solves($playerId, 2026));

        // A new result within the day: the stored recap stays as it is
        YearRecapSeeding::result($this->database, $playerId, PuzzleFixture::PUZZLE_500_02, '2026-03-02 10:00:00');
        $this->clock->modify('+23 hours');
        $this->bus->dispatch(new ComputePlayerYearRecap($playerId, 2026));

        self::assertEquals($first->computedAt, $this->state->ofPlayer($playerId, 2026)?->computedAt);
        self::assertSame(1, $this->solves($playerId, 2026));
        self::assertSame(1, $this->storedRecaps($playerId));

        // 24 hours on: recomputed, still one row
        $this->clock->modify('+1 hour');
        $this->bus->dispatch(new ComputePlayerYearRecap($playerId, 2026));

        self::assertSame(2, $this->solves($playerId, 2026));
        self::assertEquals($this->clock->now(), $this->state->ofPlayer($playerId, 2026)?->computedAt);
        self::assertSame(1, $this->storedRecaps($playerId));
    }

    public function testTheYearFreezesOnJanuarySixteenth(): void
    {
        $playerId = YearRecapSeeding::player($this->database, 'recapfreeze');
        YearRecapSeeding::result($this->database, $playerId, PuzzleFixture::PUZZLE_500_01, '2026-03-01 10:00:00');
        $this->bus->dispatch(new ComputePlayerYearRecap($playerId, 2026));

        // Still open on 15 January (Jan 2026-12-19: Puzzled runs through the 15th): a day-old recap is computed again
        YearRecapSeeding::result($this->database, $playerId, PuzzleFixture::PUZZLE_500_04, '2026-12-29 10:00:00');
        $this->clock->modify('2027-01-15 20:00:00');
        $this->bus->dispatch(new ComputePlayerYearRecap($playerId, 2026));
        self::assertSame(2, $this->solves($playerId, 2026));

        // A result back-dated into December, then the freeze: the recap computed before it is completed once
        YearRecapSeeding::result($this->database, $playerId, PuzzleFixture::PUZZLE_500_02, '2026-12-30 10:00:00');
        $this->clock->modify('2027-01-16 08:00:00');
        $this->bus->dispatch(new ComputePlayerYearRecap($playerId, 2026));
        self::assertSame(3, $this->solves($playerId, 2026));

        // ... and never again, however old it gets
        YearRecapSeeding::result($this->database, $playerId, PuzzleFixture::PUZZLE_500_03, '2026-12-31 10:00:00');
        $this->clock->modify('2027-03-01 08:00:00');
        $this->bus->dispatch(new ComputePlayerYearRecap($playerId, 2026));
        self::assertSame(3, $this->solves($playerId, 2026));

        // Unless the calculation changed
        $this->database->executeStatement('UPDATE player_year_recap SET facts_version = :old WHERE player_id = :id', ['old' => RecapFacts::VERSION - 1, 'id' => $playerId]);
        // A request starts with an empty entity manager - the row was rewritten behind this one's back
        self::getContainer()->get('doctrine')->getManager()->clear();
        $this->bus->dispatch(new ComputePlayerYearRecap($playerId, 2026));
        self::assertSame(4, $this->solves($playerId, 2026));
        self::assertSame(RecapFacts::VERSION, $this->state->ofPlayer($playerId, 2026)?->factsVersion);
    }

    public function testAYearWithoutARecapIsComputedAfterTheFreezeToo(): void
    {
        $playerId = YearRecapSeeding::player($this->database, 'recaplate');
        YearRecapSeeding::result($this->database, $playerId, PuzzleFixture::PUZZLE_500_01, '2025-05-01 10:00:00');

        // TestClock: October 2026 - 2025 froze in January
        $this->bus->dispatch(new ComputePlayerYearRecap($playerId, 2025));

        self::assertSame(1, $this->solves($playerId, 2025));
    }

    public function testEnsureComputesTheCommunityAndThePlayerOnlyWhileStale(): void
    {
        $playerId = YearRecapSeeding::player($this->database, 'recapensure');
        YearRecapSeeding::result($this->database, $playerId, PuzzleFixture::PUZZLE_500_01, '2026-03-01 10:00:00');
        $ensure = self::getContainer()->get(EnsureYearRecap::class);

        $ensure->ensure($playerId, 2026);
        $community = $this->state->ofCommunity(2026);
        $player = $this->state->ofPlayer($playerId, 2026);
        self::assertNotNull($community);
        self::assertNotNull($player);

        $this->clock->modify('+1 hour');
        $ensure->ensure($playerId, 2026);
        self::assertEquals($community->computedAt, $this->state->ofCommunity(2026)?->computedAt);
        self::assertEquals($player->computedAt, $this->state->ofPlayer($playerId, 2026)?->computedAt);
    }

    public function testAReaderDoesNotWaitForTheCommunityWhileAnOlderSnapshotExists(): void
    {
        $locks = new BusyYearRecapLocks($this->database);
        self::getContainer()->set(YearRecapLocks::class, $locks);

        // No snapshot yet: the first one is waited for, then computed
        $this->bus->dispatch(new ComputeYearRecapCommunity(2026));
        self::assertSame(1, $locks->waited);
        $snapshot = $this->state->ofCommunity(2026);
        self::assertNotNull($snapshot);

        // A stale snapshot while somebody else computes: read as it is, no waiting
        $this->clock->modify('+2 days');
        $this->bus->dispatch(new ComputeYearRecapCommunity(2026));
        self::assertSame(1, $locks->waited);
        self::assertEquals($snapshot->computedAt, $this->state->ofCommunity(2026)?->computedAt);
    }

    public function testTheCommunitySnapshotIsRecomputedAfterADay(): void
    {
        $this->bus->dispatch(new ComputeYearRecapCommunity(2026));
        $snapshot = $this->state->ofCommunity(2026);
        self::assertNotNull($snapshot);

        $this->clock->modify('+25 hours');
        $this->bus->dispatch(new ComputeYearRecapCommunity(2026));

        self::assertEquals(new DateTimeImmutable($this->clock->now()->format('Y-m-d H:i:s')), $this->state->ofCommunity(2026)?->computedAt);
        self::assertSame(1, $this->storedSnapshots(2026));
    }

    private function solves(string $playerId, int $year): int
    {
        self::getContainer()->get('doctrine')->getManager()->clear();
        $recap = self::getContainer()->get(PlayerYearRecapRepository::class)->getFor($playerId, $year);
        $counts = $recap->payload['counts'] ?? null;

        return is_array($counts) && is_int($counts['solves'] ?? null) ? $counts['solves'] : -1;
    }

    private function storedRecaps(string $playerId): int
    {
        $count = $this->database->fetchOne('SELECT COUNT(*) FROM player_year_recap WHERE player_id = :id', ['id' => $playerId]);
        assert(is_int($count));

        return $count;
    }

    private function storedSnapshots(int $year): int
    {
        $count = $this->database->fetchOne('SELECT COUNT(*) FROM year_recap_community WHERE year = :year', ['year' => $year]);
        assert(is_int($count));

        return $count;
    }
}
