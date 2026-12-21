<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\OnlineRounds;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\LiveVideoTesting;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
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
 *   A page opened during the countdown shows a hash of that state: its own cancel answers the hash of the round after
 *   it (the start then confirms that one), a cancel it only hears of keeps the tick off with "Reload the page".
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
        $waiting = $browser->request('GET', self::PAGE);
        self::assertResponseIsSuccessful();
        $reveal = (string) $browser->getResponse()->getContent();
        $waitingHash = $waiting->filter('#online-control-reveal')->attr('data-reveal-hash');
        self::assertIsString($waitingHash);

        // A ticked start, then the page opened (reloaded, another device) during its countdown: its hash is of that
        // state, so a start after the cancel would be refused with it (review of #1122) - the cancel's answer carries
        // the hash of the round after it, which a start then confirms
        self::stopwatch($browser, 'schedule', ['countdown' => '10', 'reveal' => '1', 'reveal_hash' => $waitingHash]);
        $scheduledPage = $browser->request('GET', self::PAGE);
        $scheduled = (string) $browser->getResponse()->getContent();
        self::assertNotSame($waitingHash, $scheduledPage->filter('#online-control-reveal')->attr('data-reveal-hash'));
        $cancelAnswer = self::stopwatch($browser, 'cancel', []);
        self::assertSame($waitingHash, $cancelAnswer['revealHash']);
        // The answered hash is the one the server takes now (and the round waits again for the harness's pages below)
        self::stopwatch($browser, 'schedule', ['countdown' => '10', 'reveal' => '1', 'reveal_hash' => $waitingHash]);
        self::stopwatch($browser, 'cancel', []);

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

        $results = self::harness([
            'reveal' => $reveal,
            'scheduled' => $scheduled,
            'cancelAnswer' => $cancelAnswer,
            'talk' => $talk,
            'ended' => (string) $browser->getResponse()->getContent(),
        ]);
        self::assertSame([], $results['errors']);

        // Opened during the countdown: its own cancel gives the tick back with the hash of the round after the cancel,
        // and the ticked start sends that one (the page's own would be refused - the puzzle kept secret by accident). A
        // cancel it only hears of keeps the tick off and says "Reload the page" - the start then is a test run, as said
        $hidden = ['shown' => false, 'checked' => false, 'disabled' => true, 'reload' => false];
        $kept = ['shown' => true, 'checked' => false, 'disabled' => true, 'reload' => true, 'screen' => 'waiting'];
        self::assertSame([
            'loaded' => [...$hidden, 'screen' => 'scheduled', 'hash' => $scheduledPage->filter('#online-control-reveal')->attr('data-reveal-hash')],
            'cancelled' => ['shown' => true, 'checked' => false, 'disabled' => false, 'reload' => false, 'screen' => 'waiting'],
            'tickedStart' => [...$hidden, 'screen' => 'countdown', 'sent' => ['route' => 'schedule', 'reveal' => '1', 'hash' => $waitingHash]],
            'cancelledElsewhere' => $kept,
            'startAfterwards' => [...$hidden, 'screen' => 'countdown', 'sent' => ['route' => 'schedule', 'reveal' => null, 'hash' => null]],
        ], $results['scheduled']);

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
     * One stopwatch action as the control room posts it (JSON)
     *
     * @param array<string, string> $fields
     *
     * @return array<string, mixed>
     */
    private static function stopwatch(KernelBrowser $browser, string $action, array $fields): array
    {
        $browser->request(
            'POST',
            '/en/round-stopwatch/' . OnlineRoundsFixture::ROUND_ONLINE_SOLO . '/' . $action,
            ['_token' => 'csrf-token', ...$fields],
            [],
            ['HTTP_ORIGIN' => 'http://localhost', 'HTTP_ACCEPT' => 'application/json'],
        );
        self::assertResponseIsSuccessful();
        $answer = json_decode((string) $browser->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($answer);
        self::assertIsArray($answer['stopwatch'] ?? null);

        /** @var array<string, mixed> $answer */
        return $answer;
    }

    /**
     * @param array<string, mixed> $pages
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
