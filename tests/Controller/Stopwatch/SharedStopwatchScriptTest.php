<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Stopwatch;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\TestWith;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\TapSharedStopwatch;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\OverridesFeatureFlagEnv;
use SpeedPuzzling\Web\Tests\StopwatchesToJoin;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\StopwatchTapAction;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * The real pages of one clock on several phones with the real script in jsdom (tests/stopwatch-shared-page-harness.mjs): what is on the
 * screen after a tap of this phone, of another one, a late one and without a signal
 */
final class SharedStopwatchScriptTest extends WebTestCase
{
    use OverridesFeatureFlagEnv;
    use StopwatchesToJoin;

    private const string OWNER = PlayerFixture::PLAYER_REGULAR;
    private const string EVA = PlayerFixture::PLAYER_WITH_STRIPE;

    protected function tearDown(): void
    {
        $this->restoreFeatureFlagEnv();
        parent::tearDown();
    }

    /**
     * Also as it is while only admins have it: theirs, and somebody who is none on the other phone
     */
    #[TestWith(['everybody', self::OWNER])]
    #[TestWith(['admins', PlayerFixture::PLAYER_ADMIN])]
    public function testWhatThePhoneShows(string $audience, string $owner): void
    {
        $this->overrideFeatureFlagEnvValue('STOPWATCH_TOGETHER', 'everybody');
        $this->overrideFeatureFlagEnvValue('STOPWATCH_SAME_CLOCK', 'everybody');
        $browser = self::createClient();

        $draw = static function (string $player, string $address) use ($browser): array {
            TestingLogin::asPlayer($browser, $player);
            $page = $browser->request('GET', $address);
            self::assertResponseIsSuccessful();

            return ['html' => $page->filter('.stopwatch-page')->outerHtml(), 'address' => $address];
        };
        $pages = ['admin' => $draw(PlayerFixture::PLAYER_ADMIN, '/en/stopwatch/' . $this->stopwatchOnPhones(self::OWNER, [PlayerFixture::PLAYER_ADMIN]))];

        $this->overrideFeatureFlagEnvValue('STOPWATCH_SAME_CLOCK', $audience);
        $id = $this->stopwatchOnPhones($owner, [self::EVA], ['Aunt Zoe'], PuzzleFixture::PUZZLE_500_02);
        // Nothing of their own runs, that would be asked about
        $database = self::getContainer()->get(Connection::class);
        $database->executeStatement('DELETE FROM stopwatch WHERE player_id IN (?, ?) AND id <> ?', [$owner, self::EVA, $id]);
        $pages['owner'] = $draw($owner, '/en/stopwatch/' . $id);
        $pages['joined'] = $draw(self::EVA, '/en/stopwatch/' . $id);

        $ownersUser = $database->fetchOne('SELECT user_id FROM player WHERE id = ?', [$owner]);
        self::assertIsString($ownersUser);
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new TapSharedStopwatch(Uuid::fromString($id), $ownersUser, Uuid::uuid7(), null, StopwatchTapAction::Start, null, 60_000));
        $pages['running'] = $draw($owner, '/en/stopwatch/' . $id);
        $pages['list'] = $draw(self::EVA, '/en/stopwatch?new=1');
        $pages['names'] = [
            'owner' => $database->fetchOne('SELECT name FROM player WHERE id = ?', [$owner]),
            'eva' => $database->fetchOne('SELECT name FROM player WHERE id = ?', [self::EVA]),
        ];

        $node = new ExecutableFinder()->find('node');
        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');
        $process = new Process([$node, '--no-warnings', __DIR__ . '/../../stopwatch-shared-page-harness.mjs'], input: json_encode(['pages' => $pages, 'phoneMs' => TestClock::milliseconds()], JSON_THROW_ON_ERROR), timeout: 60);
        $process->mustRun();

        /** @var array<string, string> $results */
        $results = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        self::assertNotSame([], $results);
        self::assertSame([], array_filter($results, static fn (string $result): bool => $result !== 'ok'));
    }
}
