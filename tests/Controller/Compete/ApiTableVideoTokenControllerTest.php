<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Compete;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\JoinOnlineTable;
use SpeedPuzzling\Web\Message\OpenOnlineTable;
use SpeedPuzzling\Web\Repository\CompetitionRoundRepository;
use SpeedPuzzling\Web\Services\Lounge\LoungeVenue;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineAccessLight;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlinePeopleDirectory;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\LiveVideoTesting;
use SpeedPuzzling\Web\Value\LiveVideoScope;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * `POST /api/compete/{token}/lounge/table/video-token` (F3, venue-parts.md §4 "As built: F3"): the key of a lounge
 * table's room - only for whom the read rule seats there, and only for whom the hall lets into the video at all
 * (`LiveVideoKeys::mayBeInTheHall()`, the hall's `me.video`): a table is never more open than the hall.
 */
final class ApiTableVideoTokenControllerTest extends WebTestCase
{
    use CompeteApiRequests;
    use LiveVideoTesting;

    private const string ROUND = OnlineRoundsFixture::ROUND_ONLINE_SOLO;

    private KernelBrowser $browser;
    private string $tableId;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        self::resetLiveVideoDoubles();
        $connection = $this->connection();
        self::turnRoundVideoOn($connection);
        // The round began half an hour ago, its clock not running: the lounge is open; no other round calls the tables back
        $connection->executeStatement(
            "UPDATE competition_round SET starts_at = '2026-10-14 11:30:00', stopwatch_status = 'stopped', stopwatch_started_at = '2026-10-14 11:30:00', stopwatch_stopped_at = '2026-10-14 11:40:00' WHERE id = :id",
            ['id' => self::ROUND],
        );
        $connection->executeStatement("UPDATE competition_round SET starts_at = '2026-10-01 10:00:00' WHERE competition_id = :competition AND id <> :id", ['competition' => OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP, 'id' => self::ROUND]);
        $this->tableId = Uuid::uuid7()->toString();
        $bus = self::getContainer()->get(MessageBusInterface::class);
        $bus->dispatch(new OpenOnlineTable($this->tableId, OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP, $this->scope(), self::ROUND, OnlineRoundsFixture::PARTICIPANT_ANONYMOUS, 'Keys', false));
    }

    protected function tearDown(): void
    {
        $this->restoreLiveVideo();

        parent::tearDown();
    }

    public function testOnlyWhoSitsThereGetsTheTablesKey(): void
    {
        $this->ask();
        self::assertRefused($this->browser, 409, 'not_at_table');

        self::getContainer()->get(MessageBusInterface::class)->dispatch(new JoinOnlineTable(OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP, $this->scope(), self::ROUND, OnlineRoundsFixture::PARTICIPANT_CONNECTED, $this->tableId));
        $this->ask();
        self::assertResponseIsSuccessful();
        $answer = self::json($this->browser);
        self::assertSame(['h:*'], $answer['voices'] ?? null, 'the hosts only, until the page reads whom of the table it hears');
        self::assertIsString($answer['room'] ?? null);
        self::assertStringContainsString(LiveVideoScope::table($this->tableId)->value, $answer['room'], 'the table\'s own room');

        $this->ask(Uuid::uuid7()->toString());
        self::assertRefused($this->browser, 409, 'not_at_table');
    }

    /**
     * The lazy tidy runs inside whichever phone's venue read comes first: it only queues the RealtimeKit calls
     * (RemoveFromLoungeTables on `async`) - none is made in the read, however many people leave
     */
    /**
     * Solving again (an undo, "Keep puzzling" - the events POST, LoungeSolvingAgain) takes the person off their table,
     * and its room's removal is queued: the solve's own request never waits on RealtimeKit. Meanwhile the read rule
     * already leaves somebody solving out of the table's voices and key
     */
    public function testSolvingAgainTakesThemOffTheTableWithoutACallInTheSolvesRequest(): void
    {
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new JoinOnlineTable(OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP, $this->scope(), self::ROUND, OnlineRoundsFixture::PARTICIPANT_CONNECTED, $this->tableId));
        $this->ask();
        self::assertResponseIsSuccessful();
        // The round's clock runs and Olivia has no Done that stands: she is solving
        $this->connection()->executeStatement(
            "UPDATE competition_round SET stopwatch_status = 'running', stopwatch_started_at = :started WHERE id = :id",
            ['started' => \SpeedPuzzling\Web\Tests\TestClock::now()->modify('-5 minutes')->format('Y-m-d H:i:s'), 'id' => self::ROUND],
        );
        $this->forgetEverything();
        $async = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(\Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport::class, $async);
        $async->reset();
        $requestsBefore = count(\SpeedPuzzling\Web\Tests\TestDouble\RealtimeKitHttpMock::requests());

        $access = self::getContainer()->get(\SpeedPuzzling\Web\Services\OnlineRounds\OnlineAccess::class)->forToken(OnlineRoundsFixture::TOKEN_CONNECTED);
        self::getContainer()->get(\SpeedPuzzling\Web\Services\Lounge\LoungeSolvingAgain::class)->check($access);

        self::assertSame(0, $this->connection()->fetchOne(
            'SELECT COUNT(*) FROM online_table_seat WHERE table_id = :table AND participant_id = :participant',
            ['table' => $this->tableId, 'participant' => OnlineRoundsFixture::PARTICIPANT_CONNECTED],
        ), 'off the table');
        self::assertCount($requestsBefore, \SpeedPuzzling\Web\Tests\TestDouble\RealtimeKitHttpMock::requests(), 'a RealtimeKit call in the solve\'s request');
        $queued = array_values(array_filter(
            array_map(static fn (\Symfony\Component\Messenger\Envelope $envelope): object => $envelope->getMessage(), $async->getSent()),
            static fn (object $message): bool => $message instanceof \SpeedPuzzling\Web\Message\RemoveFromLoungeTables,
        ));
        self::assertCount(1, $queued, 'the room\'s removal is queued');
    }

    /**
     * A queued removal is made later: who sits at that table again by then (sat down anew, let in) keeps their place in
     * its room - the worker takes out only who does not sit there now
     */
    public function testTheWorkerLeavesInWhoSitsAtTheTableAgain(): void
    {
        $bus = self::getContainer()->get(MessageBusInterface::class);
        $bus->dispatch(new JoinOnlineTable(OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP, $this->scope(), self::ROUND, OnlineRoundsFixture::PARTICIPANT_CONNECTED, $this->tableId));
        $this->ask();
        self::assertResponseIsSuccessful();
        $queued = new \SpeedPuzzling\Web\Message\RemoveFromLoungeTables(OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP, [$this->tableId => [OnlineRoundsFixture::PARTICIPANT_CONNECTED]]);
        $deletes = static fn (int $from): int => count(array_filter(
            array_slice(\SpeedPuzzling\Web\Tests\TestDouble\RealtimeKitHttpMock::requests(), $from),
            static fn (array $request): bool => $request['method'] === 'DELETE',
        ));
        $handler = self::getContainer()->get(\SpeedPuzzling\Web\MessageHandler\RemoveFromLoungeTablesHandler::class);

        // Queued when she left; she sat down again before the worker came to it
        $bus->dispatch(new \SpeedPuzzling\Web\Message\LeaveOnlineTable(OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP, $this->scope(), OnlineRoundsFixture::PARTICIPANT_CONNECTED));
        $bus->dispatch(new JoinOnlineTable(OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP, $this->scope(), self::ROUND, OnlineRoundsFixture::PARTICIPANT_CONNECTED, $this->tableId));
        self::getContainer()->get(\Doctrine\ORM\EntityManagerInterface::class)->clear();
        $before = count(\SpeedPuzzling\Web\Tests\TestDouble\RealtimeKitHttpMock::requests());
        $handler($queued);
        self::assertSame(0, $deletes($before), 'who sits at the table again is taken out of its room');

        // Not sitting there any more: the same removal takes her out
        $this->connection()->executeStatement('DELETE FROM online_table_seat WHERE table_id = :table AND participant_id = :participant', ['table' => $this->tableId, 'participant' => OnlineRoundsFixture::PARTICIPANT_CONNECTED]);
        self::getContainer()->get(\Doctrine\ORM\EntityManagerInterface::class)->clear();
        $before = count(\SpeedPuzzling\Web\Tests\TestDouble\RealtimeKitHttpMock::requests());
        $handler($queued);
        self::assertGreaterThan(0, $deletes($before), 'who left is not taken out - no test otherwise');
    }

    public function testATidyInAVenueReadOnlyQueuesTheRoomRemovals(): void
    {
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new JoinOnlineTable(OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP, $this->scope(), self::ROUND, OnlineRoundsFixture::PARTICIPANT_CONNECTED, $this->tableId));
        $this->ask();
        self::assertResponseIsSuccessful();
        // Nobody's page beats any more: both seats are stale, the tidy is due
        $clock = $this->clock();
        self::assertInstanceOf(\Symfony\Component\Clock\MockClock::class, $clock);
        $clock->modify('+70 seconds');
        $async = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(\Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport::class, $async);
        $async->reset();
        $requestsBefore = count(\SpeedPuzzling\Web\Tests\TestDouble\RealtimeKitHttpMock::requests());

        $this->forgetEverything();
        $this->browser->request('GET', self::api(OnlineRoundsFixture::TOKEN_CONNECTED, 'venue'));
        self::assertResponseIsSuccessful();

        self::assertCount($requestsBefore, \SpeedPuzzling\Web\Tests\TestDouble\RealtimeKitHttpMock::requests(), 'no RealtimeKit call in a phone\'s read');
        $queued = [];

        foreach ($async->getSent() as $envelope) {
            if ($envelope->getMessage() instanceof \SpeedPuzzling\Web\Message\RemoveFromLoungeTables) {
                $queued[] = $envelope->getMessage();
            }
        }

        self::assertCount(1, $queued, 'the removals are queued');
        self::assertSame([$this->tableId], array_keys($queued[0]->participantsByTable + array_flip($queued[0]->closedTables)));

        // ... and the worker makes them: the member of the table's room is deleted at RealtimeKit
        self::getContainer()->get(\SpeedPuzzling\Web\MessageHandler\RemoveFromLoungeTablesHandler::class)($queued[0]);
        $deletes = array_filter(
            array_slice(\SpeedPuzzling\Web\Tests\TestDouble\RealtimeKitHttpMock::requests(), $requestsBefore),
            static fn (array $request): bool => $request['method'] === 'DELETE',
        );
        self::assertNotEmpty($deletes, 'the worker deletes the table\'s member');

        // A closed table (here a host's Close) leaves no room behind: emptied and its row forgotten - no meeting nobody
        // ends and no `live_video_room` for a table nobody can sit at. After a person's own act (a host's Close or
        // Leave, somebody leaving) at once, never queued: an old key must not keep hearing the table (no silent listening)
        $roomsOfTheTable = fn (): mixed => $this->connection()->fetchOne('SELECT COUNT(*) FROM live_video_room WHERE scope = :scope', ['scope' => 'table:' . $this->tableId]);
        self::assertSame(1, $roomsOfTheTable(), 'the table has its room - no test otherwise');
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new \SpeedPuzzling\Web\Message\CloseOnlineTable(OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP, $this->scope(), $this->tableId, PlayerFixture::PLAYER_ADMIN));
        $async->reset();
        self::getContainer()->get(\SpeedPuzzling\Web\Services\Lounge\LoungeRemoval::class)->fromTables(OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP, [], [$this->tableId]);
        self::assertSame([], $async->getSent(), 'a person\'s own act is not queued');
        self::assertSame(0, $roomsOfTheTable(), 'the closed table\'s room is forgotten');
    }

    /**
     * Who solved the running round in advance may be in the lounge but not in its video (the hall's `me.video` false,
     * a voice refused) - nor at a table's; whoever solves it now does not sit there at all
     */
    public function testATableIsNeverMoreOpenThanTheHall(): void
    {
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new JoinOnlineTable(OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP, $this->scope(), self::ROUND, OnlineRoundsFixture::PARTICIPANT_CONNECTED, $this->tableId));
        $connection = $this->connection();
        $connection->executeStatement(
            "UPDATE competition_round SET stopwatch_status = 'running', stopwatch_started_at = '2026-10-14 11:50:00' WHERE id = :id",
            ['id' => self::ROUND],
        );
        $connection->executeStatement("UPDATE online_round SET camera_mode = 'required', advance_ever_allowed = true WHERE round_id = :id", ['id' => self::ROUND]);
        // As a start does after its commit: every cached answer about the round's clock is forgotten
        self::getContainer()->get(OnlineAccessLight::class)->roundClockChanged(self::ROUND, OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP);
        $this->ask();
        self::assertRefused($this->browser, 409, 'not_at_table');

        $connection->executeStatement(
            "INSERT INTO online_advance_run (id, online_entry_id, status, code, code_made_at, created_at, started_at_ms, ends_at_ms)
             VALUES (gen_uuid_v7(), :entry, 'accepted', 'ABCD', '2026-10-01 10:00:00', '2026-10-01 10:00:00', 1790848800000, 1790852400000)",
            ['entry' => OnlineRoundsFixture::ONLINE_ENTRY_CONNECTED],
        );
        $this->forgetEverything();
        $this->browser->request('GET', self::api(OnlineRoundsFixture::TOKEN_CONNECTED, 'venue'));
        self::assertResponseIsSuccessful();
        $me = self::json($this->browser)['me'] ?? null;
        self::assertIsArray($me);
        self::assertSame([null, false], [$me['refused'] ?? null, $me['video'] ?? null], 'in the lounge, without its video - no test otherwise');

        $this->ask();
        self::assertResponseStatusCodeSame(409);
        self::assertContains(self::json($this->browser)['error'] ?? null, ['not_entered', 'video_unavailable'], 'refused as the hall refuses them');
    }

    private function ask(null|string $tableId = null): void
    {
        $this->forgetEverything();
        self::postJson($this->browser, self::api(OnlineRoundsFixture::TOKEN_CONNECTED, 'lounge/table/video-token'), [
            'deviceId' => OnlineRoundsFixture::DEVICE_CONNECTED,
            'tableId' => $tableId ?? $this->tableId,
            'role' => 'camera',
        ]);
    }

    /**
     * What a request in production starts without: rows read by an earlier request of the kept kernel (the raw UPDATEs
     * here bypass them), the cached access and the lounge's shared answer
     */
    private function forgetEverything(): void
    {
        self::forgetCachedAccess($this->browser, OnlineRoundsFixture::TOKEN_CONNECTED);
        self::getContainer()->get(LoungeVenue::class)->forget($this->scope());
        self::getContainer()->get(OnlinePeopleDirectory::class)->forget(OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP);
        self::getContainer()->get(EntityManagerInterface::class)->clear();
    }

    private function clock(): \Psr\Clock\ClockInterface
    {
        return self::getContainer()->get(\Psr\Clock\ClockInterface::class);
    }

    private function scope(): string
    {
        return LiveVideoScope::hall(self::getContainer()->get(CompetitionRoundRepository::class)->get(self::ROUND))->value;
    }

    private function connection(): Connection
    {
        return $this->browser->getContainer()->get(Connection::class);
    }
}
