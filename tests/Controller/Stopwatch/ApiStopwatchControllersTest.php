<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Stopwatch;

use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\StopwatchFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class ApiStopwatchControllersTest extends WebTestCase
{
    public function testStartRequiresAuthentication(): void
    {
        $browser = self::createClient();
        $browser->request('POST', '/api/stopwatch/start', server: ['CONTENT_TYPE' => 'application/json']);
        self::assertResponseStatusCodeSame(302);
    }

    public function testStartCreatesNewStopwatch(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_PRIVATE);

        $browser->request('POST', '/api/stopwatch/start', server: ['CONTENT_TYPE' => 'application/json'], content: '{}');
        self::assertResponseIsSuccessful();

        /** @var array{stopwatchId: string} $data */
        $data = json_decode((string) $browser->getResponse()->getContent(), true);
        self::assertNotEmpty($data['stopwatchId']);
    }

    public function testStartWithPuzzleId(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        $browser->request('POST', '/api/stopwatch/start', server: ['CONTENT_TYPE' => 'application/json'], content: (string) json_encode([
            'puzzleId' => PuzzleFixture::PUZZLE_500_02,
        ]));
        self::assertResponseIsSuccessful();

        /** @var array{stopwatchId: string} $data */
        $data = json_decode((string) $browser->getResponse()->getContent(), true);
        self::assertNotEmpty($data['stopwatchId']);
    }

    public function testPauseStopwatch(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $browser->request('POST', '/api/stopwatch/' . StopwatchFixture::STOPWATCH_RUNNING . '/pause', server: ['CONTENT_TYPE' => 'application/json']);
        self::assertResponseIsSuccessful();

        /** @var array{ok: bool} $data */
        $data = json_decode((string) $browser->getResponse()->getContent(), true);
        self::assertTrue($data['ok']);
    }

    public function testPauseSavesTheTimeTheStopwatchShowed(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        // The fixture stopwatch runs for 10 minutes; the phone showed 2:03.987 at Stop
        $browser->request('POST', '/api/stopwatch/' . StopwatchFixture::STOPWATCH_RUNNING . '/pause', server: ['CONTENT_TYPE' => 'application/json'], content: (string) json_encode([
            'shownTotalMs' => 123_987,
        ]));
        self::assertResponseIsSuccessful();

        /** @var array{totalSeconds: int} $data */
        $data = json_decode((string) $browser->getResponse()->getContent(), true);
        self::assertSame(123, $data['totalSeconds']);
    }

    public function testResumeStopwatch(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $browser->request('POST', '/api/stopwatch/' . StopwatchFixture::STOPWATCH_PAUSED . '/resume', server: ['CONTENT_TYPE' => 'application/json']);
        self::assertResponseIsSuccessful();

        /** @var array{ok: bool} $data */
        $data = json_decode((string) $browser->getResponse()->getContent(), true);
        self::assertTrue($data['ok']);
    }

    public function testResetStopwatch(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $browser->request('POST', '/api/stopwatch/' . StopwatchFixture::STOPWATCH_PAUSED . '/reset', server: ['CONTENT_TYPE' => 'application/json']);
        self::assertResponseIsSuccessful();

        /** @var array{ok: bool} $data */
        $data = json_decode((string) $browser->getResponse()->getContent(), true);
        self::assertTrue($data['ok']);
    }

    public function testRenameStopwatch(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $browser->request('POST', '/api/stopwatch/' . StopwatchFixture::STOPWATCH_PAUSED . '/rename', server: ['CONTENT_TYPE' => 'application/json'], content: (string) json_encode([
            'name' => 'Test session',
        ]));
        self::assertResponseIsSuccessful();

        /** @var array{ok: bool} $data */
        $data = json_decode((string) $browser->getResponse()->getContent(), true);
        self::assertTrue($data['ok']);
    }

    public function testRenameToNullClears(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $browser->request('POST', '/api/stopwatch/' . StopwatchFixture::STOPWATCH_PAUSED . '/rename', server: ['CONTENT_TYPE' => 'application/json'], content: (string) json_encode([
            'name' => null,
        ]));
        self::assertResponseIsSuccessful();
    }

    public function testPauseRequiresAuthentication(): void
    {
        $browser = self::createClient();
        $browser->request('POST', '/api/stopwatch/' . StopwatchFixture::STOPWATCH_RUNNING . '/pause', server: ['CONTENT_TYPE' => 'application/json']);
        self::assertResponseStatusCodeSame(302);
    }

    public function testAssignPuzzleToARunningStopwatchAndTakeItOff(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $browser->request('POST', '/api/stopwatch/' . StopwatchFixture::STOPWATCH_RUNNING . '/puzzle', server: ['CONTENT_TYPE' => 'application/json'], content: (string) json_encode([
            'puzzleId' => PuzzleFixture::PUZZLE_500_02,
        ]));
        self::assertResponseIsSuccessful();
        self::assertSame(PuzzleFixture::PUZZLE_500_02, $this->storedPuzzleId(StopwatchFixture::STOPWATCH_RUNNING));

        $browser->request('POST', '/api/stopwatch/' . StopwatchFixture::STOPWATCH_RUNNING . '/puzzle', server: ['CONTENT_TYPE' => 'application/json'], content: (string) json_encode([
            'puzzleId' => null,
        ]));
        self::assertResponseIsSuccessful();
        self::assertNull($this->storedPuzzleId(StopwatchFixture::STOPWATCH_RUNNING));
    }

    public function testAssignPuzzleToSomebodyElsesStopwatchIsNotFound(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_PRIVATE);

        $browser->request('POST', '/api/stopwatch/' . StopwatchFixture::STOPWATCH_PAUSED . '/puzzle', server: ['CONTENT_TYPE' => 'application/json'], content: (string) json_encode([
            'puzzleId' => PuzzleFixture::PUZZLE_500_02,
        ]));
        self::assertResponseStatusCodeSame(404);
        self::assertSame(PuzzleFixture::PUZZLE_500_01, $this->storedPuzzleId(StopwatchFixture::STOPWATCH_PAUSED));
    }

    public function testAssignPuzzleRefusesAnInvalidPuzzleId(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $browser->request('POST', '/api/stopwatch/' . StopwatchFixture::STOPWATCH_PAUSED . '/puzzle', server: ['CONTENT_TYPE' => 'application/json'], content: (string) json_encode([
            'puzzleId' => 'not-a-puzzle',
        ]));
        self::assertResponseStatusCodeSame(400);
    }

    public function testStartWithTheIdThePageMadeIsSafeToSendAgain(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_PRIVATE);
        $stopwatchId = '019b2a00-0000-7000-8000-00000000c0de';

        for ($sent = 1; $sent <= 2; $sent++) {
            $browser->request('POST', '/api/stopwatch/start', server: ['CONTENT_TYPE' => 'application/json'], content: (string) json_encode([
                'stopwatchId' => $stopwatchId,
                'tappedMsAgo' => 90_000,
            ]));
            self::assertResponseIsSuccessful();
        }

        /** @var \Doctrine\DBAL\Connection $connection */
        $connection = self::getContainer()->get(\Doctrine\DBAL\Connection::class);
        /** @var array{laps: int, started_at: string} $row */
        $row = $connection->fetchAssociative(
            "SELECT jsonb_array_length(laps::jsonb) AS laps, (laps->0->>'start')::timestamp AS started_at FROM stopwatch WHERE id = :id",
            ['id' => $stopwatchId],
        );
        self::assertSame(1, $row['laps'], 'sent twice, started once');
        // Counted from the tap, not from when the request arrived
        self::assertSame(TestClock::now()->modify('-90 seconds')->format('Y-m-d H:i:s'), substr($row['started_at'], 0, 19));

        // Somebody else cannot start (or take) a stopwatch with that id
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $browser->request('POST', '/api/stopwatch/start', server: ['CONTENT_TYPE' => 'application/json'], content: (string) json_encode([
            'stopwatchId' => $stopwatchId,
        ]));
        self::assertResponseStatusCodeSame(409);

        $browser->request('POST', '/api/stopwatch/start', server: ['CONTENT_TYPE' => 'application/json'], content: (string) json_encode([
            'stopwatchId' => 'not-an-id',
        ]));
        self::assertResponseStatusCodeSame(400);
    }

    public function testAStopOrContinueSentAgainChangesNothing(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $url = '/api/stopwatch/' . StopwatchFixture::STOPWATCH_RUNNING;

        // Lap 1 stopped at 2:00, continued (lap 2), then the lost Stop of lap 1 arrives again: skipped
        $browser->request('POST', $url . '/pause', server: ['CONTENT_TYPE' => 'application/json'], content: (string) json_encode(['shownTotalMs' => 120_000, 'lap' => 1]));
        self::assertResponseIsSuccessful();
        $browser->request('POST', $url . '/resume', server: ['CONTENT_TYPE' => 'application/json'], content: (string) json_encode(['tappedMsAgo' => 0, 'lap' => 1]));
        self::assertResponseIsSuccessful();
        $browser->request('POST', $url . '/pause', server: ['CONTENT_TYPE' => 'application/json'], content: (string) json_encode(['shownTotalMs' => 120_000, 'lap' => 1]));
        self::assertResponseIsSuccessful();
        $browser->request('POST', $url . '/resume', server: ['CONTENT_TYPE' => 'application/json'], content: (string) json_encode(['tappedMsAgo' => 0, 'lap' => 1]));
        self::assertResponseIsSuccessful();

        /** @var \Doctrine\DBAL\Connection $connection */
        $connection = self::getContainer()->get(\Doctrine\DBAL\Connection::class);
        self::assertSame(
            ['laps' => 2, 'status' => 'running'],
            $connection->fetchAssociative('SELECT jsonb_array_length(laps::jsonb) AS laps, status FROM stopwatch WHERE id = :id', ['id' => StopwatchFixture::STOPWATCH_RUNNING]),
        );
    }

    public function testSomebodyElsesStopwatchCannotBeStoppedContinuedOrRenamed(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_PRIVATE);

        foreach (['pause' => StopwatchFixture::STOPWATCH_RUNNING, 'resume' => StopwatchFixture::STOPWATCH_PAUSED, 'rename' => StopwatchFixture::STOPWATCH_PAUSED] as $action => $stopwatchId) {
            $browser->request('POST', '/api/stopwatch/' . $stopwatchId . '/' . $action, server: ['CONTENT_TYPE' => 'application/json'], content: '{"name": "Mine now"}');
            self::assertResponseStatusCodeSame(404, $action);
        }
    }

    private function storedPuzzleId(string $stopwatchId): null|string
    {
        /** @var \Doctrine\DBAL\Connection $connection */
        $connection = self::getContainer()->get(\Doctrine\DBAL\Connection::class);
        /** @var false|null|string $puzzleId */
        $puzzleId = $connection->fetchOne('SELECT puzzle_id FROM stopwatch WHERE id = :id', ['id' => $stopwatchId]);

        return is_string($puzzleId) ? $puzzleId : null;
    }
}
