<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\OnlineRounds;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\CompetitionRoundPuzzle;
use SpeedPuzzling\Web\Entity\Puzzle;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\LiveVideoTesting;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\PuzzleHideMode;
use SpeedPuzzling\Web\Value\RoundPuzzleReveal;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * The control room as the host uses it: the page the server renders, its real controller in jsdom
 * (tests/online-control-room-harness.mjs; the stopwatch's routes answered by the harness). One node process for every
 * scenario.
 *
 * - "Reveal … at GO" (docs/features/competitions-management/toolkit/A-round-formats.md §4.3): ticked on a page drawn in
 *   `waiting` (B3 of the February plan), "Test start" a quiet button that never sends the reveal and asks first, a
 *   manual untick says "(test run)" on both start buttons. A cancelled start, a failed one and a Reset after a run give
 *   the tick back ticked - also when the cancel came from elsewhere, also after "Start at" (the tick is away while a
 *   start is scheduled). Only a refused list keeps it off. The same round's Round Stopwatch keeps the same rule.
 *   A page opened during the countdown shows a hash of that state: its own cancel answers the hash of the round after
 *   it (the start then confirms that one), a cancel it only hears of keeps the tick off with "Reload the page".
 * - After End only the next step is solid: live video's "Hold to talk" turns outline (demo rehearsal r5-42).
 */
final class OnlineControlRoomScriptTest extends WebTestCase
{
    use LiveVideoTesting;

    private const string PAGE = '/en/online-rounds/' . OnlineRoundsFixture::ROUND_ONLINE_SOLO . '/control';
    private const string STAGE_PAGE = '/en/online-competitions/' . OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP . '/stage?round=' . OnlineRoundsFixture::ROUND_ONLINE_SOLO;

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
        // The same start on the hosts' Stage page (online_stage/_clock.html.twig)
        $stage = $browser->request('GET', self::STAGE_PAGE);
        self::assertResponseIsSuccessful();
        self::assertSame($waitingHash, $stage->filter('turbo-frame#online-stage-clock #online-control-reveal')->attr('data-reveal-hash'));
        $stagePage = (string) $browser->getResponse()->getContent();
        // The same round's Round Stopwatch, drawn before the start
        $browser->request('GET', '/en/manage-round-stopwatch/' . OnlineRoundsFixture::ROUND_ONLINE_SOLO);
        self::assertResponseIsSuccessful();
        $stopwatchPage = (string) $browser->getResponse()->getContent();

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
            'stopwatch' => $stopwatchPage,
            'stage' => $stagePage,
            'scheduled' => $scheduled,
            'cancelAnswer' => $cancelAnswer,
            'talk' => $talk,
            'ended' => (string) $browser->getResponse()->getContent(),
        ]);
        self::assertSame([], $results['errors']);

        // A double tap never undoes itself: "Start in 10 s" and "Cancel the start" take each other's place, so the new one
        // rests - one request a double tap, and after the rest it works. The same for a start another host made
        $doubleTaps = [[['schedule'], true, false], [['cancel'], true, false], true];

        // The Stage page's card runs the control room's own start: the reveal goes with it, "Cancel the start" stands in
        // its place, "Test start" keeps the puzzle secret; "End now" is not here, and no phase breaks without the list
        $waits = ['screen' => 'waiting', 'buttons' => ['startInTen', 'testStart'], 'ticked' => true, 'errors' => 0];
        $counts = ['screen' => 'countdown', 'buttons' => ['cancelStart'], 'ticked' => false, 'errors' => 0];
        // Pushed from `waiting` (another page's start): the tick keeps its mark, hidden with its line
        $quiet = ['buttons' => [], 'ticked' => true, 'errors' => 0];
        self::assertSame([
            'loaded' => $waits,
            'reach' => true,
            'started' => [...$counts, 'sent' => ['schedule', '10', '1', true]],
            'cancelled' => [...$waits, 'sent' => ['cancel', null, null, null]],
            'testStarted' => [...$counts, 'sent' => ['schedule', '10', null, null]],
            'testCancelled' => [...$waits, 'sent' => ['cancel', null, null, null]],
            'running' => ['screen' => 'running', ...$quiet],
            'extra' => ['screen' => 'extra', ...$quiet],
            'ended' => ['screen' => 'ended', ...$quiet],
            'reset' => 'waiting',
            'refused' => true,
            'accepted' => null,
            'doubleTaps' => $doubleTaps,
            'phones' => '12 of 14 phones reporting back have the start',
            'errorsAfterRemoval' => 0,
        ], $results['stage']);

        // The secret puzzle around GO: counting down from ten at the tap, one line in the place that keeps its height until
        // ten seconds after GO, and a test start says that it is one for as long as its clock runs
        [$atGo, $stays] = ['The secret puzzle is revealed at GO.', 'The secret puzzle stays secret.'];
        $waitsForGo = ['00:00:00', 'Not started', '', '', ''];
        self::assertSame([
            'waiting' => $waitsForGo,
            'real' => [
                ['00:00:10', 'Counting down', '', '151px', $atGo],
                ['00:00:10', 'Counting down', '', '151px', $atGo],
                ['00:00:00', 'Running', '', '151px', 'The secret puzzle is revealed.'],
                ['00:00:09', 'Running', '', '151px', 'The secret puzzle is revealed.'],
                ['00:00:10', 'Running', '', null, ''],
            ],
            'back' => $waitsForGo,
            'test' => [
                ['00:00:10', 'Counting down', 'Test start', '151px', $stays],
                ['00:00:09', 'Running', 'Test start', '151px', $stays],
                ['00:00:10', 'Running', 'Test start', null, ''],
            ],
            'planned' => [
                ['00:15:00', 'Start scheduled', '', '151px', 'The 2 secret puzzles are revealed 5 min after GO.'],
                ['00:00:05', 'Running', '', '151px', 'The 2 secret puzzles are revealed 5 min after GO.'],
            ],
            'plannedLine' => 'Starts at TIME (Central European Time)',
            'unknown' => ['00:15:00', 'Start scheduled', '', '151px', ''],
            'reads' => true,
        ], $results['stageSecret']);

        // Opened during the countdown: its own cancel gives the tick back with the hash of the round after the cancel,
        // and the ticked start sends that one (the page's own would be refused - the puzzle kept secret by accident). A
        // cancel it only hears of keeps the tick off and says "Reload the page" - the start then is a test run, as said
        $hidden = ['shown' => false, 'checked' => false, 'disabled' => true, 'reload' => false];
        $kept = ['shown' => true, 'checked' => false, 'disabled' => true, 'reload' => true, 'screen' => 'waiting'];
        // Drawn during the countdown, the tick is never ticked by the server either
        self::assertNull($scheduledPage->filter('#online-control-reveal')->attr('checked'));
        self::assertSame([
            'loaded' => [...$hidden, 'screen' => 'scheduled', 'hash' => $scheduledPage->filter('#online-control-reveal')->attr('data-reveal-hash')],
            'cancelled' => ['shown' => true, 'checked' => true, 'disabled' => false, 'reload' => false, 'screen' => 'waiting'],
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

        // The puzzle card (live video) reads on the stream's first open too: a reveal pushed between the render and the
        // first stream is never lost
        self::assertSame(['card' => true, 'stream' => true, 'before' => 0, 'afterFirstOpen' => 1], $results['firstOpen']);

        // "Reveal … at GO" starts ticked on a page drawn in `waiting` (B3 of the February plan): the solid button is the
        // real start and asks what the tick says, "Test start" a quiet button of its own that sends no reveal
        // and asks first; a manual untick makes both start buttons say "(test run)"; a cancel, a failed start and a
        // Reset after a run give the tick back ticked; only a refused list keeps it off
        // The help line under the tick follows it both ways (`helpSays`: the real start's words or the test run's; neither
        // while the tick is kept off - counting down, or "Reload the page" under it)
        $ticked = ['shown' => true, 'checked' => true, 'disabled' => false, 'mainSaysTestRun' => false, 'scheduleSaysTestRun' => false, 'helpSays' => 'real', 'screen' => 'waiting'];
        $unticked = [...$ticked, 'checked' => false, 'mainSaysTestRun' => true, 'scheduleSaysTestRun' => true, 'helpSays' => 'test'];
        $counting = ['shown' => false, 'checked' => false, 'disabled' => true, 'mainSaysTestRun' => true, 'scheduleSaysTestRun' => true, 'helpSays' => '', 'screen' => 'countdown'];
        $revealed = ['route' => 'schedule', 'reveal' => '1', 'hashSent' => true, 'countdown' => '10'];
        $secret = ['route' => 'schedule', 'reveal' => null, 'hashSent' => false, 'countdown' => '10'];
        self::assertNotNull($waiting->filter('#online-control-reveal')->attr('checked'), 'ticked from the first paint - no "test run" before the script');
        self::assertSame([
            'loaded' => $ticked,
            'testButton' => ['label' => 'Test start (the puzzle stays secret)', 'solid' => false],
            'mainStart' => [...$counting, 'sent' => $revealed, 'asked' => ['saysWhatTheTickSays' => true, 'isTestRun' => false]],
            'cancelled' => [...$ticked, 'sent' => ['route' => 'cancel', 'reveal' => null, 'hashSent' => false, 'countdown' => null]],
            'testStart' => [...$counting, 'sent' => $secret, 'asked' => ['saysWhatTheTickSays' => false, 'isTestRun' => true]],
            'cancelledElsewhere' => $ticked,
            'testDeclined' => [...$ticked, 'posted' => 0],
            'unticked' => $unticked,
            'untickedStart' => [...$counting, 'sent' => $secret, 'asked' => 0],
            'untickedCancelled' => $ticked,
            'scheduledAt' => [...$counting, 'screen' => 'scheduled', 'sent' => [...$revealed, 'countdown' => null]],
            'scheduleCancelled' => $ticked,
            // Lost on the way: the tick as it was, the retry is the same real start
            'offline' => [...$ticked, 'sent' => $revealed],
            'offlineRetry' => [...$counting, 'sent' => $revealed],
            'failedStart' => $ticked,
            'resetAfterRun' => $ticked,
            'refused' => [...$unticked, 'disabled' => true, 'helpSays' => '', 'sent' => $revealed],
            'refusedThenCancelled' => [...$unticked, 'disabled' => true, 'helpSays' => ''],
            'doubleTaps' => $doubleTaps,
        ], $results['reveal']);
        self::assertStringContainsString('Reset', (string) $waiting->filter('[data-action="online-control#testStart"]')->attr('data-confirm'));

        // A ticked start that revealed (its clock passed start + the delay), then Reset: nothing is left to reveal - no
        // tick, no "Test start", no "(test run)", as the server draws it after a reload (below); the next start sends
        // no reveal and asks nothing. Ended within a delay the reveal was taken back: ticked again. A start another page
        // made shows only as `reveal_not_allowed` - then the same
        $out = ['shown' => false, 'testStart' => false, 'checked' => false, 'disabled' => true, 'mainSaysTestRun' => false];
        $goneCounting = [...$out, 'mainSaysTestRun' => true, 'screen' => 'countdown'];
        $tickedAgain = ['shown' => true, 'testStart' => true, 'checked' => true, 'disabled' => false, 'mainSaysTestRun' => false, 'screen' => 'waiting'];
        self::assertSame([
            'tickedStart' => [...$goneCounting, 'testStart' => false, 'sent' => ['route' => 'schedule', 'reveal' => '1']],
            'running' => [...$goneCounting, 'screen' => 'running'],
            'ended' => [...$goneCounting, 'screen' => 'ended'],
            'reset' => [...$out, 'screen' => 'waiting'],
            'nextStart' => [...$goneCounting, 'mainSaysTestRun' => false, 'sent' => ['route' => 'schedule', 'reveal' => null], 'asked' => 0],
            'resetWithinDelay' => $tickedAgain,
            'resetWithinDelayStart' => [...$goneCounting, 'sent' => ['route' => 'schedule', 'reveal' => '1']],
            'elsewhereReset' => $tickedAgain,
            'elsewhereRefused' => [...$out, 'screen' => 'waiting', 'sent' => ['route' => 'schedule', 'reveal' => '1']],
            'elsewhereNextStart' => ['sent' => ['route' => 'schedule', 'reveal' => null], 'asked' => 0],
        ], $results['revealedRun']);

        // The Round Stopwatch keeps the same rule: ticked on a page drawn before the start by its script (never drawn
        // ticked: before the lazy script connects a start carries no reveal), "Start in 10 s + reveal 1 puzzle" sends
        // the reveal, "Test start" never does
        self::assertSame([
            'beforeConnect' => ['checked' => false],
            'loaded' => ['checked' => true, 'suffix' => true, 'button' => ["Start in 10\u{a0}s + reveal 1 puzzle"]],
            'startInTen' => ['countdown' => '10', 'reveal' => '1', 'hash' => true],
            'testStart' => ['countdown' => '10', 'reveal' => null, 'hash' => false],
            'unticked' => ['checked' => false, 'suffix' => false, 'sent' => ['countdown' => '10', 'reveal' => null, 'hash' => false]],
        ], $results['stopwatch']);

        // What a reload draws once the ticked start revealed and the stopwatch was Reset: no tick, no "Test start", no
        // "(test run)" - what the page above turned into by itself
        $connection->executeStatement(
            'UPDATE competition_round SET stopwatch_status = NULL, stopwatch_started_at = NULL, stopwatch_first_started_at = NULL, stopwatch_stopped_at = NULL WHERE id = :id',
            ['id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO],
        );
        $connection->executeStatement(
            'UPDATE competition_round_puzzle SET reveal_at = :at WHERE id = :id',
            ['at' => TestClock::now()->modify('-10 minutes')->format('Y-m-d H:i:s'), 'id' => OnlineRoundsFixture::ROUND_PUZZLE_ONLINE_SOLO],
        );
        $afterReveal = $browser->request('GET', self::PAGE);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $afterReveal->filter('#online-control-reveal'));
        self::assertCount(0, $afterReveal->filter('[data-online-control-test-start]'));
        self::assertCount(0, $afterReveal->filter('[data-online-control-test-run]'));
        self::assertCount(1, $afterReveal->filter('[data-action="online-control#startInTen"]'));
    }

    /**
     * "Reveal now" of the secret puzzles above the start, with the server's own answers
     */
    public function testRevealNowDrawsTheAnswerAndLeavesTheTickAlone(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $atGo = $entityManager->find(CompetitionRoundPuzzle::class, OnlineRoundsFixture::ROUND_PUZZLE_ONLINE_SOLO);
        $other = $entityManager->find(Puzzle::class, PuzzleFixture::PUZZLE_1000_02);
        self::assertNotNull($atGo);
        self::assertNotNull($other);
        $atGo->changeReveal(PuzzleHideMode::Entirely, RoundPuzzleReveal::Stopwatch, null);
        $atGo->placeAt(2, null);
        $byHand = new CompetitionRoundPuzzle(Uuid::uuid7(), $atGo->round, $other, hideUntilRoundStarts: true, hideMode: PuzzleHideMode::Entirely, revealMode: RoundPuzzleReveal::Manual);
        $byHand->placeAt(1, null);
        $entityManager->persist($byHand);
        $entityManager->flush();
        [$byHandId, $byHandName, $atGoName] = [$byHand->id->toString(), $other->name, $atGo->puzzle->name];
        $entityManager->clear();

        $page = $browser->request('GET', self::PAGE);
        self::assertResponseIsSuccessful();
        $html = (string) $browser->getResponse()->getContent();
        $tokens = [];

        foreach ([$byHandId, OnlineRoundsFixture::ROUND_PUZZLE_ONLINE_SOLO] as $id) {
            $tokens[$id] = (string) $page->filter('[data-secret-puzzle="' . $id . '"] button')->attr('data-reveal-token');
        }

        $before = self::json($browser, 'GET', '/en/online-rounds/' . OnlineRoundsFixture::ROUND_ONLINE_SOLO . '/secret-puzzles');
        $first = self::json($browser, 'POST', '/en/reveal-round-puzzle/' . $byHandId, $tokens[$byHandId]);
        $both = self::json($browser, 'POST', '/en/reveal-round-puzzle/' . OnlineRoundsFixture::ROUND_PUZZLE_ONLINE_SOLO, $tokens[OnlineRoundsFixture::ROUND_PUZZLE_ONLINE_SOLO]);

        $results = self::harness(['secrets' => ['page' => $html, 'before' => $before, 'first' => $first, 'both' => $both]]);
        self::assertSame([], $results['errors']);
        $label = 'Reveal secret puzzle 2 at GO';
        $loaded = ['rows' => ['Secret puzzle 1', 'Secret puzzle 2'], 'buttons' => 2, 'tick' => ['label' => $label, 'checked' => true], 'testStart' => true];
        $revealed = ['rows' => [$byHandName, 'Secret puzzle 2'], 'buttons' => 1, 'tick' => ['label' => $label, 'checked' => false], 'testStart' => true];
        self::assertSame([
            'loaded' => $loaded,
            'declined' => [...$loaded, 'sent' => 0],
            'refused' => [...$loaded, 'notice' => true],
            'revealed' => [...$revealed, 'sentRight' => true, 'asked' => 1, 'notice' => false, 'focus' => true, 'hash' => true],
            'olderRead' => $revealed,
            'sameRows' => true,
            'duringQuestion' => $revealed,
            'afterQuestion' => ['rows' => [$byHandName, $atGoName], 'buttons' => 0, 'tick' => null, 'testStart' => false],
            'signals' => 2,
            'waitsAgain' => $loaded,
        ], $results['secrets']);
    }

    /**
     * @return array<string, mixed>
     */
    private static function json(KernelBrowser $browser, string $method, string $url, string $token = ''): array
    {
        $browser->request($method, $url, $token === '' ? [] : ['_token' => $token], [], ['HTTP_ORIGIN' => 'http://localhost', 'HTTP_ACCEPT' => 'application/json']);
        self::assertResponseIsSuccessful();
        $answer = json_decode((string) $browser->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($answer);

        /** @var array<string, mixed> $answer */
        return $answer;
    }

    /**
     * A round without a secret puzzle for the stopwatch start: no tick, no "Test start", no "(test run)" - the start row
     * as before
     */
    public function testARoundWithoutASecretPuzzleHasNoTickAndNoTestStart(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $page = $browser->request('GET', self::PAGE);

        self::assertResponseIsSuccessful();
        self::assertCount(1, $page->filter('[data-action="online-control#startInTen"]'));
        self::assertCount(0, $page->filter('#online-control-reveal'));
        self::assertCount(0, $page->filter('[data-action="online-control#testStart"]'));
        self::assertCount(0, $page->filter('[data-online-control-test-run]'));
        self::assertSame('Start in 10 s', trim($page->filter('[data-action="online-control#startInTen"]')->text()));
    }

    /**
     * The extra time after the limit (docs/features/online-competitions/extra-time.md): a 60-minute round with 2 more,
     * a minute past the limit - "Extra time" and how long it still runs, End now and Review as while it runs, never
     * "Publish results"; End now says it ends the extra time, and after it the page is the ended one
     */
    public function testTheExtraTimeIsNoEnd(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $connection = self::getContainer()->get(Connection::class);
        $connection->executeStatement('UPDATE online_round SET extra_minutes = 2 WHERE round_id = :id', ['id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO]);
        $connection->executeStatement(
            "UPDATE competition_round SET stopwatch_status = 'running', stopwatch_started_at = :at, stopwatch_stopped_at = NULL WHERE id = :id",
            ['at' => TestClock::now()->modify('-61 minutes')->format('Y-m-d H:i:s'), 'id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO],
        );

        $page = $browser->request('GET', self::PAGE);
        self::assertResponseIsSuccessful();
        self::assertSame('End the extra time?', $page->filter('#online-control-end-title')->attr('data-extra-text'));

        $results = self::harness(['extra' => (string) $browser->getResponse()->getContent()]);
        self::assertSame([], $results['errors']);
        self::assertSame([
            'during' => [
                'screen' => 'extra',
                'status' => 'Extra time',
                'line' => 'Time is up · extra time: # left',
                'shown' => ['running extra', 'running extra'],
                'endButton' => true,
                'summary' => ['finished', 'still_going'],
                'leftShort' => true,
            ],
            'dialog' => ['title' => 'End the extra time?', 'confirm' => 'End the extra time'],
            'ended' => [
                'screen' => 'ended',
                'status' => 'Ended',
                'line' => 'Time is up - the extra time ended after #',
                'shown' => ['ended'],
                'endButton' => false,
                'summary' => ['finished'],
                'sent' => ['stop'],
            ],
        ], $results['extra']);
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
