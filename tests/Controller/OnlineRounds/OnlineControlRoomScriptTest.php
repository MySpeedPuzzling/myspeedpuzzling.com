<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\OnlineRounds;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\LiveVideoTesting;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * The control room as the host uses it: the page the server renders, its real controller in jsdom
 * (tests/online-control-room-harness.mjs; the stopwatch's routes answered by the harness). One node process for every
 * scenario.
 *
 * - "Reveal … at GO" (docs/features/competitions-management/toolkit/A-round-formats.md §4.3): a cancelled start gives the
 *   tick back exactly as before the first start - unticked and usable, also when the cancel came from elsewhere, also
 *   after "Start at" (the tick is away while a start is scheduled). Before the fix it stayed greyed out until a reload,
 *   so the next start was a test run with the puzzle kept secret by accident. Only a refused list keeps it off.
 * - After End only the next step is solid: live video's "Hold to talk" turns outline (demo rehearsal r5-42).
 */
final class OnlineControlRoomScriptTest extends WebTestCase
{
    use LiveVideoTesting;

    private const string PAGE = '/en/online-rounds/' . OnlineRoundsFixture::ROUND_ONLINE_SOLO . '/control';

    protected function setUp(): void
    {
        self::resetLiveVideoDoubles();
    }

    public function testTheHostsWayThroughARound(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        self::getContainer()->get(Connection::class)->executeStatement(
            "UPDATE competition_round_puzzle SET hide_until_round_starts = true, hide_mode = 'entirely', reveal_mode = 'stopwatch' WHERE id = :id",
            ['id' => OnlineRoundsFixture::ROUND_PUZZLE_ONLINE_SOLO],
        );
        $browser->request('GET', self::PAGE);
        self::assertResponseIsSuccessful();
        $reveal = (string) $browser->getResponse()->getContent();

        // With live video, while the round runs and after its end
        $connection = self::getContainer()->get(Connection::class);
        self::turnRoundVideoOn($connection);
        $connection->executeStatement(
            "UPDATE competition_round SET stopwatch_status = 'running', stopwatch_started_at = :at, stopwatch_stopped_at = NULL WHERE id = :id",
            ['at' => TestClock::now()->modify('-5 minutes')->format('Y-m-d H:i:s'), 'id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO],
        );
        $running = $browser->request('GET', self::PAGE);
        self::assertSame('btn btn-danger online-talk-hold', $running->filter('[data-online-console="hold"]')->attr('class'));
        $talk = (string) $browser->getResponse()->getContent();
        $connection->executeStatement(
            "UPDATE competition_round SET stopwatch_status = 'stopped', stopwatch_stopped_at = :at WHERE id = :id",
            ['at' => TestClock::now()->modify('-1 minute')->format('Y-m-d H:i:s'), 'id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO],
        );
        $ended = $browser->request('GET', self::PAGE);
        self::assertSame('btn btn-outline-danger online-talk-hold', $ended->filter('[data-online-console="hold"]')->attr('class'));

        $results = self::harness(['reveal' => $reveal, 'talk' => $talk, 'ended' => (string) $browser->getResponse()->getContent()]);
        self::assertSame([], $results['errors']);

        // After End "Publish results" (or "Review") is the one solid button: "Hold to talk" turns outline, the same
        // button - at the moment it ends and on a page opened after it
        self::assertSame([
            'running' => ['solid' => true, 'outline' => false, 'screen' => 'running'],
            'ended' => ['solid' => false, 'outline' => true, 'screen' => 'ended'],
        ], $results['talk']);
        self::assertSame(['solid' => false, 'outline' => true, 'screen' => 'ended'], $results['ended']);

        $off = ['shown' => true, 'checked' => false, 'disabled' => false, 'screen' => 'waiting'];
        $counting = ['shown' => false, 'checked' => false, 'disabled' => true, 'screen' => 'countdown'];
        $revealed = ['route' => 'schedule', 'reveal' => '1', 'hashSent' => true];
        self::assertSame([
            'loaded' => $off,
            'tickedStart' => [...$counting, 'sent' => $revealed],
            'cancelled' => [...$off, 'sent' => ['route' => 'cancel', 'reveal' => null, 'hashSent' => false]],
            'untickedStart' => [...$counting, 'sent' => ['route' => 'schedule', 'reveal' => null, 'hashSent' => false]],
            'cancelledElsewhere' => $off,
            'scheduledAt' => [...$counting, 'screen' => 'scheduled', 'sent' => $revealed],
            'scheduleCancelled' => $off,
            'realStart' => [...$counting, 'sent' => $revealed],
            'refused' => [...$off, 'disabled' => true, 'sent' => $revealed],
            'refusedThenCancelled' => [...$off, 'disabled' => true],
        ], $results['reveal']);
    }

    /**
     * @param array<string, string> $pages
     *
     * @return array<string, mixed>
     */
    private static function harness(array $pages): array
    {
        $node = new ExecutableFinder()->find('node');
        self::assertIsString($node, 'node is required to execute the script - it is part of the base image');

        $process = new Process([$node, __DIR__ . '/../../online-control-room-harness.mjs'], input: json_encode($pages, JSON_THROW_ON_ERROR));
        $process->mustRun();

        $results = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($results);

        /** @var array<string, mixed> $results */
        return $results;
    }
}
