<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Nette\Utils\Json;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\CompetitionRoundPuzzle;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Exceptions\PuzzleNotRevealedYet;
use SpeedPuzzling\Web\Exceptions\TooManyPuzzlesToMarkSolved;
use SpeedPuzzling\Web\Message\AddPuzzleToCompetitionRound;
use SpeedPuzzling\Web\Message\AddPuzzleTracking;
use SpeedPuzzling\Web\Message\MarkPuzzlesSolved;
use SpeedPuzzling\Web\Query\GetCommunityPulse;
use SpeedPuzzling\Web\Query\GetPlayerActivityCalendar;
use SpeedPuzzling\Web\Query\GetPlayerStatsSnapshot;
use SpeedPuzzling\Web\Tests\DataFixtures\CompetitionApiFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\ManufacturerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\ReadsRoundAutomaticReveal;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Value\BrandCodeList;
use SpeedPuzzling\Web\Value\EanList;
use SpeedPuzzling\Web\Value\PuzzleHideMode;
use SpeedPuzzling\Web\Value\SelectedPuzzlesOutcome;
use SpeedPuzzling\Web\Value\SolveDate;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * "Mark as solved" for several puzzles at once (docs/features/collections/bulk-actions.md "Mark as solved"): relax
 * results with `created_via = bulk`, one shared date at its precision, solved ones skipped, followers never told,
 * all-or-nothing.
 */
final class MarkPuzzlesSolvedHandlerTest extends KernelTestCase
{
    use ReadsRoundAutomaticReveal;

    private const string PLAYER = PlayerFixture::PLAYER_REGULAR;

    private MessageBusInterface $messageBus;
    private Connection $database;
    private EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();

        /** @var MessageBusInterface $messageBus */
        $messageBus = $container->get(MessageBusInterface::class);
        $this->messageBus = $messageBus;

        /** @var Connection $database */
        $database = $container->get(Connection::class);
        $this->database = $database;

        /** @var EntityManagerInterface $entityManager */
        $entityManager = $container->get(EntityManagerInterface::class);
        $this->entityManager = $entityManager;
    }

    public function testEachPuzzleBecomesARelaxResultWithoutADate(): void
    {
        $puzzleIds = $this->newPuzzles(2);

        $outcome = $this->mark($puzzleIds);

        self::assertSame(2, $outcome->changed);
        self::assertSame(0, $outcome->alreadyThere);

        foreach ($puzzleIds as $puzzleId) {
            $rows = $this->resultsOf($puzzleId);
            self::assertCount(1, $rows);
            self::assertNull($rows[0]['seconds_to_solve'], 'A relax result has no time');
            self::assertSame('bulk', $rows[0]['created_via']);
            self::assertNull($rows[0]['finished_at'], 'No date given = no date stored');
            self::assertNull($rows[0]['finished_at_precision']);
            self::assertNull($rows[0]['team']);
            self::assertSame(self::PLAYER, $rows[0]['player_id']);
        }
    }

    /**
     * @return iterable<string, array{string, string, string, string, null|string}>
     */
    public static function dates(): iterable
    {
        yield 'a day' => ['2024', '3', '15', '2024-03-15 00:00:00', null];
        yield 'only a month' => ['2024', '3', '', '2024-03-01 00:00:00', 'month'];
        yield 'only a year' => ['2019', '', '', '2019-01-01 00:00:00', 'year'];
    }

    #[DataProvider('dates')]
    public function testTheSharedDateIsStoredAtItsPrecision(string $year, string $month, string $day, string $finishedAt, null|string $precision): void
    {
        $puzzleIds = $this->newPuzzles(2);
        $when = SolveDate::fromParts($year, $month, $day, TestClock::now());

        $this->mark($puzzleIds, $when);

        foreach ($puzzleIds as $puzzleId) {
            $rows = $this->resultsOf($puzzleId);
            self::assertCount(1, $rows);
            self::assertSame($finishedAt, $rows[0]['finished_at']);
            self::assertSame($precision, $rows[0]['finished_at_precision']);
        }
    }

    public function testPuzzlesAlreadySolvedAreSkippedAndCounted(): void
    {
        [$solved, $new] = $this->newPuzzles(2);
        $this->mark([$solved]);

        $outcome = $this->mark([$solved, $new]);

        self::assertSame(1, $outcome->changed);
        self::assertSame(1, $outcome->alreadyThere);
        self::assertCount(1, $this->resultsOf($solved), 'Never a second result of a puzzle already solved');
        self::assertCount(1, $this->resultsOf($new));
    }

    public function testFollowersAreNeverToldWhileARelaxResultTypedInIsTold(): void
    {
        $followerIds = $this->createFollowersOf(self::PLAYER, 3);
        [$marked, $typed] = $this->newPuzzles(2);

        $this->mark([$marked]);
        $markedTimeId = $this->resultsOf($marked)[0]['id'];
        self::assertSame([], $this->notifiedAbout($markedTimeId), 'A backlog marked as solved is no news');

        $typedTimeId = Uuid::uuid7();
        $this->messageBus->dispatch(new AddPuzzleTracking(
            trackingId: $typedTimeId,
            userId: PlayerFixture::PLAYER_REGULAR_USER_ID,
            puzzleId: $typed,
            comment: null,
            finishedPuzzlesPhoto: null,
            groupPlayers: [],
            finishedAt: null,
        ));

        $notified = $this->notifiedAbout($typedTimeId->toString());

        foreach ($followerIds as $followerId) {
            self::assertContains($followerId, $notified);
        }
    }

    public function testABacklogIsNoHomeFeedNews(): void
    {
        [$puzzleId] = $this->newPuzzles(1);
        $this->mark([$puzzleId]);

        $transport = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(\Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport::class, $transport);
        $queued = array_filter(
            $transport->getSent(),
            static fn ($envelope): bool => $envelope->getMessage() instanceof \SpeedPuzzling\Web\Message\RecordResultInFeed,
        );
        self::assertSame([], $queued, 'A bulk backlog queues no Home feed row (docs/features/home-feed/phase-2-feed.md)');
    }

    public function testItStillCountsAsASolveElsewhereTheWishlistLetsItGo(): void
    {
        [$puzzleId] = $this->newPuzzles(1);
        $this->database->executeStatement(
            'INSERT INTO wish_list_item (id, player_id, puzzle_id, remove_on_collection_add, added_at) VALUES (:id, :player, :puzzle, true, ' . TestClock::SQL_NOW . ')',
            ['id' => Uuid::uuid7()->toString(), 'player' => self::PLAYER, 'puzzle' => $puzzleId],
        );

        $this->mark([$puzzleId]);

        self::assertSame(0, self::number($this->database->fetchOne(
            'SELECT COUNT(*) FROM wish_list_item WHERE player_id = :player AND puzzle_id = :puzzle',
            ['player' => self::PLAYER, 'puzzle' => $puzzleId],
        )));
    }

    public function testABacklogIsNoNightOwlNoHourOfTheDayAndNotTodaysCommunityPuzzling(): void
    {
        $this->database->executeStatement("UPDATE player SET timezone = 'UTC' WHERE id = :id", ['id' => self::PLAYER]);
        $nightOwls = self::getContainer()->get(GetPlayerStatsSnapshot::class)->forPlayer(self::PLAYER)->nightOwlSolves;
        $hours = array_sum(self::getContainer()->get(GetPlayerActivityCalendar::class)->hourOfDayBucketsInMonth(self::PLAYER, 2026, 10, new \DateTimeZone('UTC')));
        $pulse = self::getContainer()->get(GetCommunityPulse::class)->lastDay()->solved;

        // Marked today without a date, and one marked as solved today at 23:30 - logged when marked, not when solved
        [$undated, $today] = $this->newPuzzles(2);
        $this->mark([$undated]);
        $this->mark([$today], SolveDate::fromParts('2026', '10', '14', TestClock::now()));
        $this->database->executeStatement(
            "UPDATE puzzle_solving_time SET tracked_at = '2026-10-14 23:30:00' WHERE puzzle_id IN (:a, :b)",
            ['a' => $undated, 'b' => $today],
        );

        self::assertSame($nightOwls, self::getContainer()->get(GetPlayerStatsSnapshot::class)->forPlayer(self::PLAYER)->nightOwlSolves);
        self::assertSame($hours, array_sum(self::getContainer()->get(GetPlayerActivityCalendar::class)->hourOfDayBucketsInMonth(self::PLAYER, 2026, 10, new \DateTimeZone('UTC'))));

        $this->database->executeStatement(
            'UPDATE puzzle_solving_time SET tracked_at = :now WHERE puzzle_id IN (:a, :b)',
            ['now' => TestClock::now()->modify('-1 minute')->format('Y-m-d H:i:s'), 'a' => $undated, 'b' => $today],
        );
        self::assertSame($pulse, self::getContainer()->get(GetCommunityPulse::class)->lastDay()->solved, 'A backlog is history, not today\'s puzzling');
    }

    public function testASecretPuzzleRefusesTheWholeBatchBeforeAnythingIsWritten(): void
    {
        [$ordinary] = $this->newPuzzles(1);
        $secret = $this->secretPuzzle();

        try {
            // PLAYER_REGULAR added the secret puzzle - its organiser is told when it opens
            $this->mark([$ordinary, $secret]);
            self::fail('A secret puzzle must refuse the batch.');
        } catch (PuzzleNotRevealedYet) {
        }

        self::assertSame([], $this->resultsOf($ordinary), 'Nothing of the batch was written');
        self::assertSame([], $this->resultsOf($secret));
    }

    public function testOneSubmissionIsCappedBeforeAnythingIsWritten(): void
    {
        $puzzleIds = $this->newPuzzles(MarkPuzzlesSolved::MAX_PUZZLES + 1);

        try {
            $this->mark($puzzleIds);
            self::fail('More than the cap must be refused.');
        } catch (HandlerFailedException $failed) {
            $refused = $failed->getPrevious();
            self::assertInstanceOf(TooManyPuzzlesToMarkSolved::class, $refused);
            self::assertSame(MarkPuzzlesSolved::MAX_PUZZLES + 1, $refused->count);
        }

        self::assertSame(0, $this->countResultsOf($puzzleIds));
    }

    public function testTheCapCountsOnlyWhatWouldBeWritten(): void
    {
        $puzzleIds = $this->newPuzzles(MarkPuzzlesSolved::MAX_PUZZLES + 1);
        $this->mark([$puzzleIds[0]]);

        $outcome = $this->mark($puzzleIds);

        self::assertSame(MarkPuzzlesSolved::MAX_PUZZLES, $outcome->changed);
        self::assertSame(1, $outcome->alreadyThere);
    }

    /**
     * A full batch: 100 results in one transaction. Measured on the worktree runner (4 CPUs, 2026-12-09) - see
     * docs/features/collections/bulk-actions.md "Mark as solved"; the bound only catches a regression by an order.
     */
    public function testAFullBatchOfAHundred(): void
    {
        $puzzleIds = $this->newPuzzles(MarkPuzzlesSolved::MAX_PUZZLES);
        $when = SolveDate::fromParts('2021', '6', '', TestClock::now());

        $started = hrtime(true);
        $outcome = $this->mark($puzzleIds, $when);
        $seconds = (hrtime(true) - $started) / 1e9;

        self::assertSame(MarkPuzzlesSolved::MAX_PUZZLES, $outcome->changed);
        self::assertSame(MarkPuzzlesSolved::MAX_PUZZLES, $this->countResultsOf($puzzleIds));
        self::assertSame(MarkPuzzlesSolved::MAX_PUZZLES, self::number($this->database->fetchOne(
            "SELECT COUNT(*) FROM puzzle_solving_time WHERE puzzle_id IN (:ids) AND finished_at_precision = 'month' AND created_via = 'bulk'",
            ['ids' => $puzzleIds],
            ['ids' => \Doctrine\DBAL\ArrayParameterType::STRING],
        )));
        self::assertLessThan(30.0, $seconds, sprintf('100 puzzles took %.2f s', $seconds));
    }

    /**
     * @param list<string> $puzzleIds
     */
    private function mark(array $puzzleIds, null|SolveDate $when = null): SelectedPuzzlesOutcome
    {
        $outcome = $this->messageBus
            ->dispatch(new MarkPuzzlesSolved(self::PLAYER, $puzzleIds, $when))
            ->last(HandledStamp::class)
            ?->getResult();
        self::assertInstanceOf(SelectedPuzzlesOutcome::class, $outcome);

        return $outcome;
    }

    /**
     * @return list<string>
     */
    private function newPuzzles(int $count): array
    {
        $ids = [];

        for ($i = 0; $i < $count; $i++) {
            $ids[] = Uuid::uuid7()->toString();
        }

        foreach ($ids as $i => $id) {
            $this->database->executeStatement(
                'INSERT INTO puzzle (id, pieces_count, name, approved, manufacturer_id, is_available) VALUES (:id, 500, :name, true, :manufacturer, true)',
                ['id' => $id, 'name' => 'Backlog ' . $i . ' ' . $id, 'manufacturer' => ManufacturerFixture::MANUFACTURER_RAVENSBURGER],
            );
        }

        return $ids;
    }

    /**
     * @return list<array{id: string, player_id: null|string, seconds_to_solve: null|int, created_via: null|string, finished_at: null|string, finished_at_precision: null|string, team: null|string}>
     */
    private function resultsOf(string $puzzleId): array
    {
        /** @var list<array{id: string, player_id: null|string, seconds_to_solve: null|int, created_via: null|string, finished_at: null|string, finished_at_precision: null|string, team: null|string}> $rows */
        $rows = $this->database->fetchAllAssociative(
            'SELECT id, player_id, seconds_to_solve, created_via, finished_at, finished_at_precision, team FROM puzzle_solving_time WHERE puzzle_id = :puzzle',
            ['puzzle' => $puzzleId],
        );

        return $rows;
    }

    /**
     * @param list<string> $puzzleIds
     */
    private function countResultsOf(array $puzzleIds): int
    {
        return self::number($this->database->fetchOne(
            'SELECT COUNT(*) FROM puzzle_solving_time WHERE puzzle_id IN (:ids)',
            ['ids' => $puzzleIds],
            ['ids' => \Doctrine\DBAL\ArrayParameterType::STRING],
        ));
    }

    /**
     * @return list<string> the players notified about the result
     */
    private function notifiedAbout(string $timeId): array
    {
        /** @var list<string> $playerIds */
        $playerIds = $this->database->fetchFirstColumn(
            'SELECT player_id FROM notification WHERE target_solving_time_id = :timeId',
            ['timeId' => $timeId],
        );

        return $playerIds;
    }

    /**
     * @return list<string>
     */
    private function createFollowersOf(string $followedPlayerId, int $count): array
    {
        $followerIds = [];

        for ($i = 0; $i < $count; $i++) {
            $id = Uuid::uuid7();
            $this->entityManager->persist(new Player(
                id: $id,
                code: 'bulkfan' . substr(str_replace('-', '', $id->toString()), -12),
                userId: null,
                name: 'Follower ' . $i,
                registeredAt: TestClock::now(),
            ));
            $followerIds[] = $id->toString();
        }

        $this->entityManager->flush();
        $this->entityManager->clear();

        foreach ($followerIds as $followerId) {
            $this->database->executeStatement(
                'UPDATE player SET favorite_players = CAST(:favorites AS json) WHERE id = :id',
                ['favorites' => Json::encode([$followedPlayerId]), 'id' => $followerId],
            );
        }

        return $followerIds;
    }

    private function secretPuzzle(): string
    {
        $roundPuzzleId = Uuid::uuid7();

        $this->messageBus->dispatch(new AddPuzzleToCompetitionRound(
            roundPuzzleId: $roundPuzzleId,
            roundId: CompetitionApiFixture::ROUND_FUTURE,
            userId: PlayerFixture::PLAYER_REGULAR_USER_ID,
            brand: ManufacturerFixture::MANUFACTURER_RAVENSBURGER,
            puzzle: 'Bulk Secret ' . $roundPuzzleId->toString(),
            piecesCount: 1000,
            puzzlePhoto: null,
            eans: EanList::fromStored(null),
            brandCodes: BrandCodeList::fromStored(null),
            hideUntilRoundStarts: true,
            hideMode: PuzzleHideMode::Entirely,
            shownAutomaticRevealAt: self::automaticRevealOf(CompetitionApiFixture::ROUND_FUTURE),
        ));
        $this->entityManager->clear();

        $roundPuzzle = $this->entityManager->find(CompetitionRoundPuzzle::class, $roundPuzzleId->toString());
        self::assertNotNull($roundPuzzle);

        return $roundPuzzle->puzzle->id->toString();
    }

    private static function number(mixed $value): int
    {
        assert(is_numeric($value));

        return (int) $value;
    }
}
