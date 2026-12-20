<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Services\LiveVideo;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Repository\LiveVideoRoomRepository;
use SpeedPuzzling\Web\Services\LiveVideo\RealtimeKitApi;
use SpeedPuzzling\Web\Services\LiveVideo\RealtimeKitSettings;
use SpeedPuzzling\Web\Services\LiveVideo\StudioSpectators;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\TestDouble\FlakyLockStore;
use SpeedPuzzling\Web\Tests\TestDouble\InMemoryLogger;
use SpeedPuzzling\Web\Tests\TestDouble\RealtimeKitHttpMock;
use SpeedPuzzling\Web\Value\LiveVideoScope;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Lock\Exception\LockConflictedException;
use Symfony\Component\Lock\Exception\LockStorageException;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

/**
 * The spectators of a round's studio and a place for one more (StudioSpectators, contract phase-1b.md §5
 * `online_watch_token`): RealtimeKit's own count of the studio's meeting, asked at most once per COUNT_TTL_SECONDS, every
 * place handed out counted on top until the next count, one admission at a time under the lock - and watching never depends on the
 * cache's lock or on RealtimeKit answering.
 */
final class StudioSpectatorsTest extends KernelTestCase
{
    private const string ROUND = OnlineRoundsFixture::ROUND_ONLINE_SOLO;
    private const string MEETING = 'studio-meeting';
    private const string COUNT_URL = '/meetings/' . self::MEETING . '/active-session';

    private int $counted = 0;

    /** @var list<MockResponse> */
    private array $answers = [];

    /**
     * The service as configured (config/packages/*), with RealtimeKit answering from RealtimeKitHttpMock
     */
    public function testTheStudioIsCountedOncePerWindowAndEveryPlaceHandedOutCounts(): void
    {
        RealtimeKitHttpMock::reset();
        $spectators = self::getContainer()->get(StudioSpectators::class);
        $this->openTheStudio();
        RealtimeKitHttpMock::queue(RealtimeKitHttpMock::answer(['live_participants' => 1]));

        self::assertTrue($spectators->admit(self::ROUND, 3));
        // RealtimeKit has not seen these two join yet - the places handed out hold them
        self::assertTrue($spectators->admit(self::ROUND, 3));
        self::assertFalse($spectators->admit(self::ROUND, 3));
        self::assertFalse($spectators->admit(self::ROUND, 3));

        self::assertCount(1, RealtimeKitHttpMock::requests(), 'one question for the whole window');
        self::assertStringEndsWith(self::COUNT_URL, RealtimeKitHttpMock::requests()[0]['url']);
    }

    public function testAfterTheWindowRealtimeKitsCountIsTheTruthAgain(): void
    {
        [$spectators, $clock] = $this->spectators([
            ['live_participants' => 0],
            // Only one of the two given a place really joined
            ['live_participants' => 1],
        ]);

        self::assertTrue($spectators->admit(self::ROUND, 2));
        self::assertTrue($spectators->admit(self::ROUND, 2));
        self::assertFalse($spectators->admit(self::ROUND, 2));
        self::assertSame(1, $this->counted());

        $clock->sleep(StudioSpectators::COUNT_TTL_SECONDS - 0.001);
        self::assertFalse($spectators->admit(self::ROUND, 2), 'still the same window');
        self::assertSame(1, $this->counted());

        $clock->sleep(0.001);
        self::assertTrue($spectators->admit(self::ROUND, 2), 'the place of the one who never joined is free again');
        self::assertSame(2, $this->counted());
    }

    public function testAStudioNobodyOpenedYetHoldsNobody(): void
    {
        [$spectators, , $logger] = $this->spectators([], isOpen: false);

        self::assertTrue($spectators->admit(self::ROUND, 1));
        self::assertFalse($spectators->admit(self::ROUND, 1));
        self::assertSame(0, $this->counted(), 'no meeting, nothing to ask about');
        self::assertSame([], $logger->records, 'nothing wrong with a studio nobody opened yet');
    }

    public function testWithoutRealtimeKitsAnswerSpectatorsAreLetInAndItIsAskedOncePerWindow(): void
    {
        [$spectators, $clock, $logger] = $this->spectators([
            new MockResponse('', ['http_code' => 503]),
            ['live_participants' => 1],
        ]);

        self::assertTrue($spectators->admit(self::ROUND, 5));
        self::assertTrue($spectators->admit(self::ROUND, 5));
        self::assertSame(1, $this->counted(), 'a failing server is asked once per window, not once per spectator');
        self::assertSame(['warning'], array_column($logger->records, 'level'));

        $clock->sleep(StudioSpectators::COUNT_TTL_SECONDS);
        self::assertTrue($spectators->admit(self::ROUND, 2));
        self::assertFalse($spectators->admit(self::ROUND, 2));
        self::assertSame(2, $this->counted());
    }

    public function testWithoutItsLockTheCountStillHappens(): void
    {
        // The cache Redis is not there
        $store = new FlakyLockStore([new LockStorageException('Connection refused'), new LockStorageException('Connection refused')]);
        [$spectators, , $logger] = $this->spectators([['live_participants' => 0]], new LockFactory($store));

        self::assertTrue($spectators->admit(self::ROUND, 1));
        self::assertFalse($spectators->admit(self::ROUND, 1));
        self::assertSame(['warning', 'warning'], array_column($logger->records, 'level'));
    }

    public function testATakenLockIsWaitedFor(): void
    {
        // Another admission holds the studio's lock for the first three tries
        $store = new FlakyLockStore([new LockConflictedException(), new LockConflictedException(), new LockConflictedException()]);
        [$spectators, , $logger] = $this->spectators([['live_participants' => 0]], new LockFactory($store));
        // Real time on purpose: measures how long the call takes, not a moment of the app
        $started = microtime(true);

        self::assertTrue($spectators->admit(self::ROUND, 1));

        self::assertSame(4, $store->saveAttempts, 'tried again until it was free');
        self::assertSame([], $logger->records);
        // A few milliseconds per try - not the lock's own 100 ms sleeps
        self::assertLessThan(0.3, microtime(true) - $started);
    }

    /**
     * @param list<array<string, mixed>|MockResponse> $answers what RealtimeKit answers about the studio's meeting, in turn
     * @return array{StudioSpectators, MockClock, InMemoryLogger}
     */
    private function spectators(array $answers, null|LockFactory $lockFactory = null, bool $isOpen = true): array
    {
        $this->counted = 0;
        $this->answers = array_map(
            static fn (array|MockResponse $answer): MockResponse => $answer instanceof MockResponse ? $answer : RealtimeKitHttpMock::answer($answer),
            $answers,
        );

        $client = new MockHttpClient(function (string $method, string $url): MockResponse {
            self::assertStringEndsWith(self::COUNT_URL, $url);
            $this->counted++;

            return array_shift($this->answers) ?? RealtimeKitHttpMock::answer([]);
        });

        $clock = new MockClock('2026-11-10 18:00:00');
        $logger = new InMemoryLogger();

        if ($isOpen) {
            $this->openTheStudio();
        }

        $spectators = new StudioSpectators(
            new ArrayAdapter(),
            $lockFactory ?? new LockFactory(new InMemoryStore()),
            $clock,
            $logger,
            self::getContainer()->get(LiveVideoRoomRepository::class),
            new RealtimeKitApi($client, new RealtimeKitSettings('account', 'app', 'token')),
        );

        return [$spectators, $clock, $logger];
    }

    /**
     * How many times RealtimeKit was asked how many are in the studio so far
     */
    private function counted(): int
    {
        return $this->counted;
    }

    /**
     * The studio's meeting, as the host's first key makes it
     */
    private function openTheStudio(): void
    {
        self::getContainer()->get(Connection::class)->insert('live_video_room', [
            'id' => Uuid::uuid7()->toString(),
            'competition_id' => OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP,
            'scope' => LiveVideoScope::studio(self::ROUND)->value,
            'kind' => LiveVideoScope::STUDIO,
            'provider_meeting_id' => self::MEETING,
            'provider_app_id' => 'test-app',
            'created_at' => '2026-11-10 17:00:00',
        ]);
    }
}
