<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Stopwatch;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\StopwatchFixture;
use SpeedPuzzling\Web\Tests\OverridesFeatureFlagEnv;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Every address of a stopwatch, asked by its owner, by somebody else and by nobody signed in: only the owner gets anything
 */
final class StopwatchAccessTest extends WebTestCase
{
    use OverridesFeatureFlagEnv;

    private const string RUNNING = StopwatchFixture::STOPWATCH_RUNNING;
    private const string PAUSED = StopwatchFixture::STOPWATCH_PAUSED;

    protected function setUp(): void
    {
        $this->overrideFeatureFlagEnvValue('STOPWATCH_TOGETHER', 'everybody');
    }

    protected function tearDown(): void
    {
        $this->restoreFeatureFlagEnv();
        parent::tearDown();
    }

    public function testTheOwner(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        self::assertSame([
            'start again' => '200',
            'pause' => '200',
            'resume' => '200',
            'rename' => '200',
            'puzzle' => '200',
            'page' => '200',
            'save form' => '200',
            'old reset link' => '302 /en/stopwatch/' . self::RUNNING,
            'people' => '200',
            'add people' => '200',
            'add people, sent' => '422',
            // Nobody is on it: the page of the stopwatch
            'remove somebody' => '303 /en/stopwatch/' . self::RUNNING,
            // Not onto itself
            'back to zero' => '404',
            'waiting for it' => '404',
            'somebody is done' => '404',
            // Theirs, and of one phone: nothing to join or leave, a tap only leads on
            'join' => '303 /en/stopwatch/' . self::RUNNING,
            'leave' => '303 /en/stopwatch',
            'reset' => '200',
            'old reset' => '302 /en/puzzle-stopwatch/' . PuzzleFixture::PUZZLE_500_01,
        ], $this->answers($browser));
        self::assertSame([], $this->stored());
    }

    public function testSomebodyElse(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_PRIVATE);
        $before = $this->stored();
        self::assertCount(2, $before);

        self::assertSame([
            'start again' => '409',
            'pause' => '404',
            'resume' => '404',
            'rename' => '404',
            'puzzle' => '404',
            'page' => '302 /en/stopwatch',
            'save form' => '404',
            'old reset link' => '302 /en/stopwatch/' . self::RUNNING,
            'people' => '404',
            'add people' => '404',
            'add people, sent' => '404',
            'remove somebody' => '404',
            'back to zero' => '404',
            'waiting for it' => '404',
            'somebody is done' => '404',
            // As one that never was: its address leads on to their own
            'join' => '303 /en/stopwatch/' . self::RUNNING,
            'leave' => '303 /en/stopwatch',
            'reset' => '404',
            'old reset' => '404',
        ], $this->answers($browser));
        self::assertSame($before, $this->stored());
    }

    /**
     * One clock on several phones, and somebody who joined it: they name it, say which puzzle it is and save it. Its list, back to 0:00 and
     * deleting it stay the owner's, and the buttons of one phone know only their own stopwatch (this one has taps)
     */
    public function testWhoJoinedTheSameClock(): void
    {
        $browser = self::createClient();
        $database = self::getContainer()->get(Connection::class);
        $database->executeStatement("UPDATE stopwatch SET kind = 'together' WHERE id = ?", [self::RUNNING]);
        $database->insert('stopwatch_person', ['id' => '018d0000-0000-7000-8000-00000000aaaa', 'stopwatch_id' => self::RUNNING, 'player_id' => PlayerFixture::PLAYER_WITH_STRIPE, 'added_by_id' => PlayerFixture::PLAYER_WITH_STRIPE, 'added_at' => '2026-10-14 10:00:00', 'joined_at' => '2026-10-14 10:00:00', 'position' => 0]);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_WITH_STRIPE);
        $laps = array_column($this->stored(), 'laps', 'id');

        $answers = $this->answers($browser);

        self::assertSame(['rename' => '200', 'puzzle' => '200', 'save form' => '200'], array_filter($answers, static fn (string $answer, string $asked): bool => $answer === '200' && $asked !== 'page', ARRAY_FILTER_USE_BOTH));
        self::assertSame(
            ['start again' => '409', 'pause' => '404', 'resume' => '404', 'people' => '404', 'add people' => '404', 'add people, sent' => '404', 'remove somebody' => '404', 'back to zero' => '404', 'waiting for it' => '404', 'somebody is done' => '404', 'reset' => '404', 'old reset' => '404'],
            array_intersect_key($answers, array_flip(['start again', 'pause', 'resume', 'people', 'add people', 'add people, sent', 'remove somebody', 'back to zero', 'waiting for it', 'somebody is done', 'reset', 'old reset'])),
        );
        self::assertSame($laps, array_column($this->stored(), 'laps', 'id'), 'it runs on');
    }

    public function testNobodySignedIn(): void
    {
        $browser = self::createClient();
        $before = $this->stored();

        foreach ($this->answers($browser) as $asked => $answer) {
            self::assertStringStartsWith('302 /login', $answer, $asked);
        }

        self::assertSame($before, $this->stored());
    }

    /**
     * One that never ran: no page breaks, there is no time of it to save, and Stop or Continue start nothing
     */
    public function testOneWithoutALap(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        self::getContainer()->get(Connection::class)->executeStatement("UPDATE stopwatch SET laps = '[]', status = 'not_started' WHERE id IN (?, ?)", [self::RUNNING, self::PAUSED]);
        $before = $this->stored();

        self::assertSame('200', $this->ask($browser, 'GET', '/en/stopwatch'));
        self::assertCount(2, $browser->getCrawler()->filter('[data-stopwatch-shelf-id]'));
        self::assertSame('200', $this->ask($browser, 'GET', '/en/stopwatch/' . self::PAUSED));
        self::assertSame('404', $this->ask($browser, 'GET', '/en/save-stopwatch/' . self::PAUSED));
        self::assertSame('404', $this->ask($browser, 'POST', '/en/save-stopwatch/' . self::PAUSED));
        self::assertSame('200', $this->ask($browser, 'POST', '/api/stopwatch/' . self::PAUSED . '/pause', '{}'));
        self::assertSame('200', $this->ask($browser, 'POST', '/api/stopwatch/' . self::PAUSED . '/resume', '{}'));
        self::assertSame($before, $this->stored());

        self::assertSame('302 /en/puzzle-stopwatch/' . PuzzleFixture::PUZZLE_500_01, $this->ask($browser, 'POST', '/en/stopwatch/' . self::PAUSED . '/reset'));
        self::assertCount(1, $this->stored());
    }

    /**
     * @return array<string, string> what was asked => the status, and where to
     */
    private function answers(KernelBrowser $browser): array
    {
        $api = '/api/stopwatch/';
        $page = '/en/stopwatch/';
        $people = '/en/stopwatch-people/' . self::RUNNING;

        return [
            'start again' => $this->ask($browser, 'POST', $api . 'start', '{"stopwatchId": "' . self::RUNNING . '"}'),
            'pause' => $this->ask($browser, 'POST', $api . self::RUNNING . '/pause', '{}'),
            'resume' => $this->ask($browser, 'POST', $api . self::RUNNING . '/resume', '{}'),
            'rename' => $this->ask($browser, 'POST', $api . self::RUNNING . '/rename', '{"name": "Kitchen table"}'),
            'puzzle' => $this->ask($browser, 'POST', $api . self::RUNNING . '/puzzle', '{"puzzleId": "' . PuzzleFixture::PUZZLE_500_02 . '"}'),
            'page' => $this->ask($browser, 'GET', $page . self::RUNNING),
            'save form' => $this->ask($browser, 'GET', '/en/save-stopwatch/' . self::RUNNING),
            'old reset link' => $this->ask($browser, 'GET', $page . self::RUNNING . '/reset'),
            'people' => $this->ask($browser, 'GET', $people),
            'add people' => $this->ask($browser, 'GET', $people . '/add'),
            'add people, sent' => $this->ask($browser, 'POST', $people . '/add'),
            'remove somebody' => $this->ask($browser, 'POST', $people . '/' . self::PAUSED . '/remove'),
            'back to zero' => $this->ask($browser, 'POST', $api . self::RUNNING . '/back-to-zero', '{"newStopwatchId": "' . self::RUNNING . '"}'),
            'waiting for it' => $this->ask($browser, 'GET', $api . self::RUNNING . '/party'),
            'somebody is done' => $this->ask($browser, 'POST', $api . self::RUNNING . '/people/' . self::PAUSED . '/done', '{"doneAfterMs": 1000}'),
            'join' => $this->ask($browser, 'POST', '/en/stopwatch-join/' . self::RUNNING, token: true),
            'leave' => $this->ask($browser, 'POST', '/en/stopwatch-leave/' . self::RUNNING, token: true),
            'reset' => $this->ask($browser, 'POST', $api . self::RUNNING . '/reset'),
            'old reset' => $this->ask($browser, 'POST', $page . self::PAUSED . '/reset'),
        ];
    }

    private function ask(KernelBrowser $browser, string $method, string $address, string $body = '', bool $token = false): string
    {
        if ($token) {
            $browser->request($method, $address, ['_token' => 'csrf-token'], server: ['HTTP_ORIGIN' => 'http://localhost']);
        } else {
            $browser->request($method, $address, server: ['CONTENT_TYPE' => 'application/json'], content: $body);
        }

        $response = $browser->getResponse();
        $target = $response->headers->get('Location');

        return trim($response->getStatusCode() . ' ' . ($target === null ? '' : parse_url($target, PHP_URL_PATH)));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function stored(): array
    {
        return self::getContainer()->get(Connection::class)->fetchAllAssociative(
            'SELECT id, player_id, puzzle_id, name, status, laps::text AS laps FROM stopwatch WHERE id IN (?, ?) ORDER BY id',
            [self::PAUSED, self::RUNNING],
        );
    }
}
