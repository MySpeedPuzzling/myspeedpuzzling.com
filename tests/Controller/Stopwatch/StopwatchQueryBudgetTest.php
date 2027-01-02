<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Stopwatch;

use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\StopwatchFixture;
use SpeedPuzzling\Web\Tests\OverridesFeatureFlagEnv;
use SpeedPuzzling\Web\Tests\QueryCountAssertions;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Most stopwatches are one person's alone, and a tap must never wait for a read about other people. What such a stopwatch cost
 * before anybody could join one (docs/features/stopwatch.md "Together") is pinned exactly: a higher number is a bug to explain
 */
final class StopwatchQueryBudgetTest extends WebTestCase
{
    use OverridesFeatureFlagEnv;
    use QueryCountAssertions;

    private const array STATEMENTS = [
        'empty page' => 14,
        'page of a stopped one' => 11,
        'page of a running one' => 8,
        'start' => 13,
        'stop' => 14,
        'continue' => 13,
        'name' => 13,
        'puzzle' => 14,
        'reset' => 13,
    ];

    protected function tearDown(): void
    {
        $this->restoreFeatureFlagEnv();
        parent::tearDown();
    }

    #[DataProvider('provideSwitch')]
    public function testAStopwatchWithoutPeopleCostsWhatItDid(string $switch, string $sameClock): void
    {
        $this->overrideFeatureFlagEnvValue('STOPWATCH_TOGETHER', $switch);
        $this->overrideFeatureFlagEnvValue('STOPWATCH_SAME_CLOCK', $sameClock);
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $paused = StopwatchFixture::STOPWATCH_PAUSED;
        $running = StopwatchFixture::STOPWATCH_RUNNING;

        $requests = [
            'empty page' => ['GET', '/en/stopwatch?new=1', []],
            'page of a stopped one' => ['GET', '/en/stopwatch/' . $paused, []],
            'page of a running one' => ['GET', '/en/stopwatch/' . $running, []],
            'start' => ['POST', '/api/stopwatch/start', ['stopwatchId' => Uuid::uuid7()->toString()]],
            'stop' => ['POST', '/api/stopwatch/' . $running . '/pause', []],
            'continue' => ['POST', '/api/stopwatch/' . $running . '/resume', []],
            'name' => ['POST', '/api/stopwatch/' . $running . '/rename', ['name' => 'Kitchen table']],
            'puzzle' => ['POST', '/api/stopwatch/' . $running . '/puzzle', ['puzzleId' => PuzzleFixture::PUZZLE_500_02]],
            'reset' => ['POST', '/api/stopwatch/' . $running . '/reset', []],
        ];
        $statements = [];

        foreach ($requests as $name => [$method, $address, $body]) {
            $this->startCountingQueries($browser);
            $browser->request($method, $address, server: ['CONTENT_TYPE' => 'application/json'], content: (string) json_encode((object) $body));
            self::assertResponseIsSuccessful($name);
            $statements[$name] = $this->queryCount($browser);
        }

        $expected = self::STATEMENTS;

        // Together is there: one statement for the row that leads back to the others who still puzzle, one for who invited the player
        if ($switch === 'everybody') {
            $expected['empty page'] += 2;
        }

        // Somebody else's clock on this phone stands in the list too
        if ($sameClock === 'everybody') {
            foreach (['empty page', 'page of a stopped one', 'page of a running one'] as $page) {
                $expected[$page]++;
            }
        }

        self::assertSame($expected, $statements);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideSwitch(): iterable
    {
        yield 'off' => ['nobody', 'nobody'];
        yield 'on' => ['everybody', 'nobody'];
        yield 'on, and one clock on several phones too' => ['everybody', 'everybody'];
    }
}
