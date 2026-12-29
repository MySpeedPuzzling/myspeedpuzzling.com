<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\Lounge;

use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Entity\OnlineRound;
use SpeedPuzzling\Web\Repository\CompetitionRoundRepository;
use SpeedPuzzling\Web\Repository\LiveVideoVoiceRepository;
use SpeedPuzzling\Web\Services\LiveVideo\LiveVideoVoices;
use SpeedPuzzling\Web\Services\OnlineRounds\InMemoryOnlinePresence;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineAccessLight;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlinePresence;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\OnlineStage\OnlineStageScene;
use SpeedPuzzling\Web\Value\LiveVideoScope;
use SpeedPuzzling\Web\Value\OnlinePeopleSeen;
use SpeedPuzzling\Web\Value\OnlineVideoConnection;
use SpeedPuzzling\Web\Value\RoundClock;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\TraceableAdapter;

/**
 * A viewer's venue read costs the same whatever the number of lounge cameras (venue-parts.md §4 "As built: F2", 150
 * people on one day): the shared answer reads the camera rows once and keeps what the viewers' filters need (stopped
 * cameras, video ids), and the presence of the cameras' pages is asked once per round, never once per camera.
 */
final class LoungeVenueQueryCountTest extends WebTestCase
{
    private KernelBrowser $browser;
    private Connection $connection;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        // The site's cache on the test's clock. The answers counted here live 1-3 s (SharedAnswers: the venue 1 s, the boards
        // 2 s, the people's directory 3 s; OnlineAccessLight's round hashes 2 s). SharedAnswers checks an answer's age on the
        // frozen clock, but the test's filesystem pool dropped the item by real time - one stored for N s is a miss from the
        // wall clock's next second + N - 1 on, a millisecond later perhaps - so a read slower than that (a busy machine)
        // built an answer again in its middle and came out with statements more. In memory on the clock nothing runs out
        // unless the test moves the clock; the numbers stay exact. Never emptied between two requests of the kept kernel
        // (reset() of the pool on the site forgets nothing either). Traced, as the test's pools are (the profiler asks)
        self::getContainer()->set('cache.app', new TraceableAdapter(new class (0, true, 0, 0, self::getContainer()->get(ClockInterface::class)) extends ArrayAdapter {
            public function reset(): void
            {
            }
        }));
        $this->connection = self::getContainer()->get(Connection::class);
        // The round began half an hour ago (TestClock 12:00 UTC), and is over: the lounge is open
        $this->connection->executeStatement(
            "UPDATE competition_round SET starts_at = '2026-10-14 11:30:00', stopwatch_status = 'stopped', stopwatch_started_at = '2026-10-14 11:30:00', stopwatch_stopped_at = '2026-10-14 11:40:00' WHERE id = :id",
            ['id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO],
        );
        $this->connection->executeStatement(
            "UPDATE online_round SET camera_mode = 'required', video_enabled = true WHERE round_id = :id",
            ['id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO],
        );
    }

    public function testAVenueReadCostsTheSameWithOneCameraAndWithTwenty(): void
    {
        // Her own camera is on
        $this->camera(OnlineRoundsFixture::PARTICIPANT_CONNECTED, OnlineRoundsFixture::ROUND_ONLINE_SOLO);
        $this->camera(OnlineRoundsFixture::PARTICIPANT_ANONYMOUS, OnlineRoundsFixture::ROUND_ONLINE_SOLO);
        [$one, $presenceOfOne, $cameraReadsOfOne] = $this->costOfAVenueRead();
        // Exactly: a statement more is a decision, not an accident
        // 18 since the tables (F3): one statement for the open tables of the day (none here - their seats are a second one
        // only when a table is open); 17 since who blocked the viewer comes with their other relations (one statement
        // for blocks both ways - a block counts both ways at a table) instead of a read of its own for the cameras
        self::assertSame(17, $one, 'a venue read that builds the shared answer');
        self::assertSame(1, $cameraReadsOfOne, 'the camera rows: one statement for the shared answer - stopped ids and video ids come with it');
        self::assertSame(2, $presenceOfOne, 'presence: are the cameras\' pages there (one round), and which connection each of them is');

        for ($index = 0; $index < 19; $index++) {
            $id = sprintf('018d0050-0000-0000-0000-0000000a%04d', $index);
            $this->connection->executeStatement(
                "INSERT INTO competition_participant (id, name, country, competition_id, source) VALUES (:id, :name, 'cz', :competition, 'imported')",
                ['id' => $id, 'name' => 'Guest ' . $index, 'competition' => OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP],
            );
            $this->connection->executeStatement('INSERT INTO competition_participant_round (id, participant_id, round_id) VALUES (gen_uuid_v7(), :participant, :round)', ['participant' => $id, 'round' => OnlineRoundsFixture::ROUND_ONLINE_SOLO]);
            $this->camera($id, OnlineRoundsFixture::ROUND_ONLINE_SOLO);
        }

        $answer = null;
        [$twenty, $presenceOfTwenty, $cameraReadsOfTwenty] = $this->costOfAVenueRead($answer);
        self::assertIsArray($answer);
        self::assertIsArray($answer['lounge'] ?? null);
        self::assertIsArray($answer['lounge']['cameras'] ?? null);
        self::assertCount(21, $answer['lounge']['cameras'], 'every camera is there - no test otherwise');
        self::assertSame($one, $twenty, 'twenty cameras cost no statement more than one');
        self::assertSame($presenceOfOne, $presenceOfTwenty, 'nor a presence read more - never one per camera');
        self::assertSame(1, $cameraReadsOfTwenty);

        // The next viewer of the day reads the shared answer: not one statement on the cameras (`me.camera`'s stopped ids,
        // the viewer's filters all come from it)
        [, , $cameraReadsWarm] = $this->costOfAVenueRead(cold: false);
        self::assertSame(0, $cameraReadsWarm, 'a viewer of a warm day reads the camera rows again');
    }

    /**
     * Without a live stream every page reads `venue` and `people` every 7-8 s (assets/online/paced_reader.js) - 150 phones
     * in a Mercure outage are some 20 reads a second of each. The shared answers are warm then: what a read still costs the
     * database is pinned here (statements, the link's own ones included)
     */
    public function testAWarmReadOfVenueAndPeopleCostsAFewStatements(): void
    {
        $this->camera(OnlineRoundsFixture::PARTICIPANT_ANONYMOUS, OnlineRoundsFixture::ROUND_ONLINE_SOLO);
        $statements = $this->statementsOfReads();

        // One less each since who blocked the viewer is read with their other relations (GetOnlinePeople::relationsOf())
        self::assertSame(['venue' => 9, 'people' => 13], ['venue' => count($statements['venue warm']), 'people' => count($statements['people warm'])], (string) json_encode($statements, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }

    /**
     * F3: with a table open the viewer sits at, the shared answer reads the tables and their seats (two statements, once a
     * second for the whole day), the viewer's own table comes from it (nothing more for a warm read), and a read of the
     * table's chat (`?table=`) checks the seat on the shared tables read before its chat statement
     */
    public function testTablesCostTheVenueTwoStatementsAndTheTablesChatAFew(): void
    {
        $this->connection->executeStatement("UPDATE competition_round SET starts_at = '2026-10-01 10:00:00' WHERE competition_id = :competition AND id <> :id", ['competition' => OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP, 'id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO]);
        $statementsWithout = $this->statementsOfReads(['venue', 'people']);
        $round = self::getContainer()->get(CompetitionRoundRepository::class)->get(OnlineRoundsFixture::ROUND_ONLINE_SOLO);
        $scope = LiveVideoScope::hall($round)->value;
        $bus = self::getContainer()->get(\Symfony\Component\Messenger\MessageBusInterface::class);
        $tableId = Uuid::uuid7()->toString();
        $bus->dispatch(new \SpeedPuzzling\Web\Message\OpenOnlineTable($tableId, OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP, $scope, OnlineRoundsFixture::ROUND_ONLINE_SOLO, OnlineRoundsFixture::PARTICIPANT_CONNECTED, 'Tea', false));
        $bus->dispatch(new \SpeedPuzzling\Web\Message\JoinOnlineTable(OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP, $scope, OnlineRoundsFixture::ROUND_ONLINE_SOLO, OnlineRoundsFixture::PARTICIPANT_ANONYMOUS, $tableId));
        $statements = $this->statementsOfReads(['venue', 'lounge?table=' . $tableId, 'lounge', 'people']);
        // `people` of a seated viewer names the others at their table (OnlinePeople::loungeMetBy()) from the shared answer the
        // cameras of the lounge already read: a warm read costs nothing more, a cold one only the shared answer's tables read
        self::assertSame(
            ['people cold' => count($statementsWithout['people cold']) + 1, 'people warm' => count($statementsWithout['people warm'])],
            ['people cold' => count($statements['people cold']), 'people warm' => count($statements['people warm'])],
            (string) json_encode([$statementsWithout['people cold'], $statements['people cold']], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
        );
        unset($statements['people cold'], $statements['people warm']);
        $counts = array_map(count(...), $statements);
        // Exactly: the venue +1 cold (the seats of the open tables), +0 warm (the viewer's table comes from the shared answer);
        // the table's chat = the hall's chat + 2 (the day's tables and their seats, for "does this person sit there")

        self::assertSame(
            ['venue cold' => count($statementsWithout['venue cold']) + 1, 'venue warm' => count($statementsWithout['venue warm']), 'lounge?table=' . $tableId . ' cold' => 14, 'lounge?table=' . $tableId . ' warm' => 12, 'lounge cold' => 12, 'lounge warm' => 10],
            $counts,
            (string) json_encode($statements, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
        );
    }

    /**
     * A block counts both ways for a lounge camera, the Puzzle wall and the round's strip: who blocked the viewer is one
     * statement per read, however many of those parts show somebody (a running round - Arthur solving, on the wall and
     * the strip - and a lounge camera)
     */
    public function testWhoBlockedTheViewerIsAskedOncePerRead(): void
    {
        OnlineStageScene::seed(self::getContainer(), PlayerFixture::PLAYER_ADMIN);
        OnlineStageScene::live(self::getContainer(), PlayerFixture::PLAYER_ADMIN, PlayerFixture::PLAYER_WITH_FAVORITES);
        $this->camera(OnlineRoundsFixture::PARTICIPANT_CONNECTED, OnlineRoundsFixture::ROUND_ONLINE_SOLO);
        $statements = $this->statementsOfReads();

        self::getContainer()->get(OnlineAccessLight::class)->forget(OnlineRoundsFixture::TOKEN_CONNECTED);
        $this->browser->request('GET', '/api/compete/' . OnlineRoundsFixture::TOKEN_CONNECTED . '/venue');
        $venue = (string) $this->browser->getResponse()->getContent();
        self::assertStringContainsString('"cameras":[{', $venue, 'No lounge camera - no test.');
        self::assertStringContainsString('"wall":[{"kind":"participant","id":"' . OnlineRoundsFixture::PARTICIPANT_ANONYMOUS . '"}]', $venue, 'Nobody on the wall - no test.');
        $this->browser->request('GET', '/api/compete/' . OnlineRoundsFixture::TOKEN_CONNECTED . '/people');
        self::assertStringContainsString('"strip":true', (string) $this->browser->getResponse()->getContent(), 'Nobody on the strip - no test.');

        // Who blocked the viewer comes with their other relations (GetOnlinePeople::relationsOf(), since the tables - F3);
        // a read of its own (blockersOf()) would be a second one
        $blockersOf = static fn (array $sql): int => count(array_filter($sql, static fn (mixed $statement): bool => is_string($statement) && (str_contains($statement, 'FROM user_block WHERE blocked_id') || str_contains($statement, 'user_block.blocked_id = viewer.id'))));
        self::assertSame(
            ['venue cold' => 1, 'venue warm' => 1, 'people cold' => 1, 'people warm' => 1],
            array_map($blockersOf, $statements),
        );
    }

    /**
     * ... and as many for an event of eight online rounds over three days, warm or cold: the lounge's days, their rounds'
     * puzzles and settings are read at once, never round by round
     */
    public function testAnEventOfManyRoundsCostsNoMoreStatements(): void
    {
        // Their own round runs and they are done: whose round is over is looked for in each of the next ones
        // (OnlineAccess::nextOfTheirs()), which is not what is counted here
        $this->connection->executeStatement("UPDATE competition_round SET stopwatch_status = 'running', stopwatch_stopped_at = NULL WHERE id = :id", ['id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO]);
        $this->connection->executeStatement('UPDATE competition_participant_round SET result_seconds = 1500 WHERE round_id = :id', ['id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO]);
        $this->camera(OnlineRoundsFixture::PARTICIPANT_ANONYMOUS, OnlineRoundsFixture::ROUND_ONLINE_SOLO);
        $few = $this->statementsOfReads();
        $entityManager = self::getContainer()->get(\Doctrine\ORM\EntityManagerInterface::class);
        $before = self::getContainer()->get(CompetitionRoundRepository::class)->withOnlineTimingOf(OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP);

        for ($index = count($before); $index < 8; $index++) {
            $first = self::getContainer()->get(CompetitionRoundRepository::class)->get(OnlineRoundsFixture::ROUND_ONLINE_SOLO);
            $round = new CompetitionRound(id: Uuid::uuid7(), competition: $first->competition, name: 'More ' . $index, minutesLimit: 60, startsAt: $first->startsAt->modify('+' . ($index * 8) . ' hours'));
            $entityManager->persist($round);
            $entityManager->persist(new OnlineRound(Uuid::uuid7(), $round, $first->startsAt->modify('-7 days'), null));
        }

        $entityManager->flush();
        self::assertCount(8, self::getContainer()->get(CompetitionRoundRepository::class)->withOnlineTimingOf(OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP));
        $many = $this->statementsOfReads();

        self::assertSame(array_map(count(...), $few), array_map(count(...), $many), (string) json_encode($many, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }

    /**
     * @param list<string> $paths
     * @return array<string, list<mixed>> "path cold|warm" => its statements
     */
    private function statementsOfReads(array $paths = ['venue', 'people']): array
    {
        $statements = [];

        foreach ($paths as $path) {
            // Cold: from nothing cached; warm: right after another read built the shared answers. One read each - never
            // the cheapest of several, that would hide a statement only some reads need
            self::getContainer()->get('cache.app')->clear();
            $statements[$path . ' cold'] = $this->statementsOfOneRead($path);
            $statements[$path . ' warm'] = $this->statementsOfOneRead($path);
        }

        return $statements;
    }

    /**
     * @return list<mixed>
     */
    private function statementsOfOneRead(string $path): array
    {
        self::getContainer()->get(\Doctrine\ORM\EntityManagerInterface::class)->clear();
        self::getContainer()->get('doctrine.debug_data_holder')->reset();
        $this->browser->request('GET', '/api/compete/' . OnlineRoundsFixture::TOKEN_CONNECTED . '/' . $path);
        self::assertResponseIsSuccessful();

        return array_column(self::getContainer()->get('doctrine.debug_data_holder')->getData()['default'] ?? [], 'sql');
    }

    /**
     * The presence of the cameras' people: one read per event, whatever the number of cameras and of rounds
     */
    public function testThePagesOfManyCamerasAreAskedForOncePerEvent(): void
    {
        $presence = new class implements OnlinePresence {
            public int $single = 0;
            public int $many = 0;

            public function beat(string $roundId, string $participantId, array $data, int $nowMs, bool $holdsEntry = true): void
            {
            }

            public function forRound(string $roundId): array
            {
                return [];
            }

            public function lastSeenOfDevices(string $roundId, string $participantId): array
            {
                $this->single++;

                return [];
            }

            public function seen(string $competitionId, string $participantId, string $deviceId, int $nowMs, null|OnlineVideoConnection $connection = null, bool $cameraOff = false): void
            {
            }

            public function lastSeenOfPeople(string $competitionId, array $participantIds): OnlinePeopleSeen
            {
                return new OnlinePeopleSeen();
            }

            public function hostsLooked(string $competitionId, int $nowMs): void
            {
            }

            public function devicesOfPeople(string $competitionId, array $participantIds): array
            {
                $this->many++;

                $now = RoundClock::milliseconds(new \DateTimeImmutable('2026-10-14 12:00:00'));

                return ['alive' => ['phone' => ['sinceMs' => $now - 7_200_000, 'lastMs' => $now, 'connection' => null, 'connectionAtMs' => null]]];
            }
        };
        $clock = self::getContainer()->get(ClockInterface::class);
        $voices = new LiveVideoVoices(self::getContainer()->get(LiveVideoVoiceRepository::class), $presence, $clock);
        $long = new \DateTimeImmutable('2026-10-14 11:00:00');
        $holders = [];

        for ($index = 0; $index < 20; $index++) {
            $holders[] = ['competition' => 'event', 'participant' => 'gone-' . $index, 'device' => null, 'since' => $long];
        }

        $holders[] = ['competition' => 'Event', 'participant' => 'Alive', 'device' => null, 'since' => $long];
        $holders[] = ['competition' => 'event', 'participant' => null, 'device' => null, 'since' => $long];
        $holders[] = ['competition' => 'event', 'participant' => 'alive', 'device' => 'phone', 'since' => $long];
        $holders[] = ['competition' => 'event', 'participant' => 'alive', 'device' => 'laptop', 'since' => $long];
        $gone = $voices->pagesAreGone($holders, RoundClock::milliseconds($clock->now()));

        self::assertSame(1, $presence->many, 'one read per event');
        self::assertSame(0, $presence->single);
        self::assertSame(array_fill(0, 20, true), array_slice($gone, 0, 20));
        self::assertFalse($gone[20], 'its page beats');
        self::assertFalse($gone[21], 'nobody known: never gone');
        self::assertFalse($gone[22], 'that device beats');
        self::assertTrue($gone[23], 'another device of theirs does, this one never did');
    }

    private function camera(string $participantId, string $roundId): void
    {
        // Every one of them set up on that phone: whose device holds their camera is asked too, for all at once
        $this->connection->executeStatement(
            "INSERT INTO online_entry (id, entry_id, first_seen_at, active_device_id, review_status, flags)
             SELECT gen_uuid_v7(), id, '2026-10-14 11:00:00', 'phone', 'pending', '[]' FROM competition_participant_round WHERE participant_id = :participant AND round_id = :round
             ON CONFLICT (entry_id) DO UPDATE SET active_device_id = 'phone'",
            ['participant' => $participantId, 'round' => $roundId],
        );
        $round = self::getContainer()->get(CompetitionRoundRepository::class)->get($roundId);
        // Shown two minutes ago: its page's presence is asked (LiveVideoVoices::GONE_AFTER_MS)
        $this->connection->executeStatement(
            "INSERT INTO online_lounge_camera (id, competition_id, scope, participant_id, custom_participant_id, shown_at, presence_round_id, presence_key)
             VALUES (gen_uuid_v7(), :competition, :scope, :participant, :identity, '2026-10-14 11:58:00', :round, 'phone')",
            [
                'competition' => OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP,
                'scope' => LiveVideoScope::hall($round)->value,
                'participant' => $participantId,
                'identity' => 'p:' . $participantId,
                'round' => $roundId,
            ],
        );
        // Their devices beat since then
        foreach (['11:58:00', '11:58:30', '11:59:00', '11:59:30', '12:00:00'] as $at) {
            self::getContainer()->get(OnlinePresence::class)->seen(OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP, $participantId, 'phone', RoundClock::milliseconds(new \DateTimeImmutable('2026-10-14 ' . $at)));
        }
    }

    /**
     * The statements, the presence reads and the statements on the camera rows of one venue read - with a cold shared
     * answer, or a warm one (another viewer of the same day a moment later)
     *
     * @param-out mixed $answer
     * @return array{int, int, int}
     */
    private function costOfAVenueRead(mixed &$answer = null, bool $cold = true): array
    {
        // One read - never the cheapest of several, that would hide a statement only some reads need
        if ($cold) {
            // Nothing is cached, of the shared answer or of what it is worked out from
            self::getContainer()->get('cache.app')->clear();
        }

        // The light access is computed again either way - not the people: the shared answer is made of them, a change there
        // builds it again (SharedAnswers)
        self::getContainer()->get(OnlineAccessLight::class)->forget(OnlineRoundsFixture::TOKEN_CONNECTED);
        self::getContainer()->get(\Doctrine\ORM\EntityManagerInterface::class)->clear();
        $holder = self::getContainer()->get('doctrine.debug_data_holder');
        $holder->reset();
        $presence = self::getContainer()->get(InMemoryOnlinePresence::class);
        $presence->peopleReads = 0;

        $this->browser->request('GET', '/api/compete/' . OnlineRoundsFixture::TOKEN_CONNECTED . '/venue');
        self::assertResponseIsSuccessful();
        $answer = json_decode((string) $this->browser->getResponse()->getContent(), true);
        $holder = self::getContainer()->get('doctrine.debug_data_holder');
        $queries = $holder->getData()['default'] ?? [];
        $presence = self::getContainer()->get(InMemoryOnlinePresence::class);

        $cameraReads = 0;

        foreach ($queries as $query) {
            // The camera rows themselves - the people's one statement asks only who has a camera on (GetOnlinePeople::directory())
            if (is_string($query['sql'] ?? null) && str_contains($query['sql'], 'online_lounge_camera') && str_contains($query['sql'], 'AS lounge_camera') === false) {
                $cameraReads++;
            }
        }

        return [count($queries), $presence->peopleReads, $cameraReads];
    }
}
