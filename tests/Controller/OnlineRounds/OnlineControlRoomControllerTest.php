<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\OnlineRounds;

use SpeedPuzzling\Web\Tests\TestClock;
use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Message\CreateOnlinePairingCode;
use SpeedPuzzling\Web\Message\RedeemOnlinePairingCode;
use SpeedPuzzling\Web\Results\OnlinePairingCodeIssued;
use SpeedPuzzling\Web\Services\OnlineRounds\FakeOnlineMediaStorage;
use SpeedPuzzling\Web\Services\OnlineRounds\InMemoryOnlinePresence;
use SpeedPuzzling\Web\Tests\DataFixtures\OfficialResultsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\OnlineReviewSeeding;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Tests\TestingViewer;
use SpeedPuzzling\Web\Value\OnlineDetectionMode;
use SpeedPuzzling\Web\Value\OnlineMediaKind;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Twig\Environment;

/**
 * The control room of an online round (online_control_room + online_live, docs/features/online-competitions/,
 * stream C2): who may open it (COMPETITION_EDIT + ONLINE_ROUNDS_MANAGE), the page and its state, the JSON every poll
 * reads - the round's clock, the participants with presence, readiness, finish and the latest photo - and the round
 * tools that lead to it.
 */
final class OnlineControlRoomControllerTest extends WebTestCase
{
    use OnlineReviewSeeding;

    private const string COMPETITION = OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP;
    private const string ROUND = OnlineRoundsFixture::ROUND_ONLINE_SOLO;
    private const string ROUND_WITHOUT = '018d0050-0000-0000-0000-0000000001c2';
    private const string PAGE = '/en/online-rounds/' . self::ROUND . '/control';
    private const string LIVE = '/en/online-rounds/' . self::ROUND . '/live.json';
    private const string ORGANISER = PlayerFixture::PLAYER_WITH_STRIPE;

    public function testGuestsAreSentToSignInAndTheJsonSaysSo(): void
    {
        $browser = self::createClient();

        $browser->request('GET', self::PAGE);
        self::assertResponseRedirects();
        self::assertStringContainsString('/login', (string) $browser->getResponse()->headers->get('Location'));

        $browser->request('GET', self::LIVE, server: ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseStatusCodeSame(401);
        self::assertSame(['error' => 'sign_in_required'], $this->json($browser));
    }

    public function testAdminsOpenIt(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        $crawler = $browser->request('GET', self::PAGE);

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('no-store', (string) $browser->getResponse()->headers->get('Cache-Control'));
        self::assertSame('strict-origin-when-cross-origin', $browser->getResponse()->headers->get('Referrer-Policy'));
        // In the event's frame: the event is the headline, the page's name its second line
        self::assertStringStartsWith('Online Test Cup', trim($crawler->filter('h1')->text()));
        self::assertSame('Control room', $crawler->filter('#online-control-title')->text());

        // The page's first state is what online_live answers
        $state = json_decode($crawler->filter('[data-online-control-target="initialState"]')->text(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($state);
        self::assertIsArray($state['round'] ?? null);
        self::assertIsArray($state['participants'] ?? null);
        self::assertSame(self::ROUND, $state['round']['id'] ?? null);
        self::assertSame('waiting', $state['round']['status'] ?? null);
        self::assertSame(['Arthur Anonymous', 'Olivia Online'], array_column($state['participants'], 'name'));

        // Every action is the round stopwatch's own route
        $urls = json_decode((string) $crawler->filter('[data-controller="online-control"]')->attr('data-online-control-urls-value'), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($urls);
        self::assertSame('/en/round-stopwatch/' . self::ROUND . '/schedule', $urls['schedule'] ?? null);
        self::assertSame('/en/round-stopwatch/' . self::ROUND . '/cancel', $urls['cancel'] ?? null);
        self::assertSame('/en/stop-round-stopwatch/' . self::ROUND, $urls['stop'] ?? null);
        self::assertSame(self::LIVE, $urls['live'] ?? null);
        self::assertSame('/-/time', $urls['time'] ?? null);
        self::assertCount(1, $crawler->filter('[data-online-control-target="endDialog"]'), '"End now" asks in the page');

        // No intro under the title: "Start in 10 s" stands on the first screen (host quick wins, 2026-12-21)
        self::assertCount(0, $crawler->filter('[data-online-control-intro]'));

        // The quiet ways: the toolkit's "Message on the screens" as before; the day's Stage by its own name in the top bar
        // (design/stage-and-broadcast.md §4.1) - also without live video or a venue (the Stage page opens for the same
        // hosts as this page), there once
        $message = $crawler->filter('.online-control-ways [data-online-tool="message"]');
        self::assertSame('Message on the screens', trim($message->text()));
        self::assertStringStartsWith('/en/display-control/' . self::COMPETITION . '?return=', (string) $message->attr('href'));
        self::assertCount(1, $crawler->filter('[data-online-tool="stage"]'));
        $stage = $crawler->filter('.online-control-bar [data-online-tool="stage"]');
        self::assertSame('/en/online-competitions/' . self::COMPETITION . '/stage?round=' . self::ROUND, $stage->attr('href'));
        self::assertSame('Stage', trim($stage->text()));
        $browser->request('GET', (string) $stage->attr('href'));
        self::assertResponseIsSuccessful('The Stage link never leads to a page that refuses');
    }

    /**
     * After the end: "Publish results" (the Results desk) stands first, ready to be the solid button - the page's script
     * shows it once nothing waits for a review (control_rows.js endedLeadsTo()); until then Review is the solid one.
     * Published already: the same place says "Results desk".
     */
    public function testAfterTheEndPublishResultsLeadsToTheResultsDesk(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $connection = self::getContainer()->get(Connection::class);
        $connection->executeStatement(
            "UPDATE competition_round SET stopwatch_status = 'stopped', stopwatch_started_at = '2026-10-14 11:30:00', stopwatch_stopped_at = '2026-10-14 11:55:00' WHERE id = :id",
            ['id' => self::ROUND],
        );

        $crawler = $browser->request('GET', self::PAGE);

        self::assertResponseIsSuccessful();
        $ways = $crawler->filter('[data-online-control-when="ended"] .online-control-ended-ways a');
        self::assertSame(['publish-ended', 'review-ended'], $ways->each(static fn (Crawler $link): string => (string) $link->attr('data-online-tool')));
        $publish = $ways->eq(0);
        self::assertSame('/en/manage-round-results/' . self::ROUND, $publish->attr('href'));
        self::assertSame('Publish results', trim($publish->text()));
        self::assertSame('endedPublish', $publish->attr('data-online-control-target'));
        // Drawn as before until the script counts the reviews: Review solid, Publish results hidden
        self::assertNotNull($publish->attr('hidden'));
        self::assertStringContainsString('btn-primary', (string) $ways->eq(1)->attr('class'));
        self::assertSame('endedReview', $ways->eq(1)->attr('data-online-control-target'));

        $connection->executeStatement('UPDATE competition_round SET results_published_at = :at WHERE id = :id', ['at' => '2026-10-14 12:00:00', 'id' => self::ROUND]);
        $crawler = $browser->request('GET', self::PAGE);
        self::assertSame('Results desk', trim($crawler->filter('[data-online-tool="publish-ended"]')->text()));
    }

    /**
     * A secret puzzle revealed at the stopwatch start: the tick is the start row's first part, directly before
     * "Start in 10 s" and starts ticked (B3 of the February plan); "Test start" is a quiet button of
     * its own right after "Start in 10 s"; both start buttons carry "(test run)", hidden while the tick is on.
     */
    public function testTheRevealTickStandsBesideStartAndStartsTicked(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        self::getContainer()->get(Connection::class)->executeStatement(
            "UPDATE competition_round_puzzle SET hide_until_round_starts = true, hide_mode = 'entirely', reveal_mode = 'stopwatch' WHERE id = :id",
            ['id' => OnlineRoundsFixture::ROUND_PUZZLE_ONLINE_SOLO],
        );

        $crawler = $browser->request('GET', self::PAGE);

        self::assertResponseIsSuccessful();
        $actions = $crawler->filter('.online-control-actions')->children();
        self::assertSame('online-control-reveal', $actions->eq(0)->attr('class'));
        self::assertCount(1, $actions->eq(1)->filter('[data-action="online-control#startInTen"]'));
        $test = $actions->eq(2)->filter('[data-action="online-control#testStart"]');
        self::assertCount(1, $test);
        self::assertSame('Test start (the puzzle stays secret)', trim($test->text()));
        self::assertStringContainsString('btn-outline-secondary', (string) $test->attr('class'));
        self::assertSame('actionButton', $test->attr('data-online-control-target'));
        self::assertStringContainsString('The puzzle stays secret', (string) $test->attr('data-confirm'));
        $tick = $crawler->filter('#online-control-reveal');
        self::assertNotNull($tick->attr('checked'));
        self::assertSame('revealCheckbox', $tick->attr('data-online-control-target'));
        self::assertNotEmpty($tick->attr('data-reveal-hash'));
        $label = trim($crawler->filter('label[for="online-control-reveal"]')->text());
        // Never by its name: a host shares or films this page (ControlRoomSecretPuzzleCanaryTest)
        self::assertSame('Reveal the puzzle at GO', $label);
        self::assertSame('Reveal the puzzle at GO? Once out, it can never be hidden again.', $tick->attr('data-reveal-confirm'));
        self::assertCount(0, $crawler->filter('.online-control-reveal-test'), 'the "(test run)" on the buttons replaces the amber line');
        // "(test run)" on both start buttons, hidden while the tick is on
        foreach (['[data-action="online-control#startInTen"]', 'form.online-control-start-at button[type="submit"]'] as $button) {
            $mark = $crawler->filter($button . ' [data-online-control-test-run]');
            self::assertCount(1, $mark, $button);
            self::assertSame('(test run)', trim($mark->text()));
            self::assertNotNull($mark->attr('hidden'), $button);
        }
        // The help line follows the tick both ways: drawn ticked, the real start's words show and the test run's wait
        $real = $crawler->filter('#online-control-reveal-help [data-online-control-reveal-help="real"]');
        $test = $crawler->filter('#online-control-reveal-help [data-online-control-reveal-help="test"]');
        self::assertStringContainsString('can never be hidden again', $real->text());
        self::assertStringContainsString('Test start', $real->text());
        self::assertNull($real->attr('hidden'));
        self::assertSame('Unticked, this start is a test run - the puzzle stays secret. Tick it for the real start.', trim($test->text()));
        self::assertNotNull($test->attr('hidden'));
    }

    public function testAnOrganiserWithoutCompetitionEditIsRefusedAndOneWithItOpensIt(): void
    {
        $browser = self::createClient();
        // The Results Cup's organiser - not (yet) an organiser of the Online Test Cup
        TestingLogin::asPlayer($browser, self::ORGANISER);

        $browser->request('GET', self::PAGE);
        self::assertResponseStatusCodeSame(403);
        $browser->request('GET', self::LIVE, server: ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseStatusCodeSame(403);
        self::assertSame(['error' => 'forbidden'], $this->json($browser));

        $this->connection($browser)->insert('competition_maintainer', ['competition_id' => self::COMPETITION, 'player_id' => self::ORGANISER]);
        self::ensureKernelShutdown();
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, self::ORGANISER);

        $browser->request('GET', self::PAGE);
        self::assertResponseIsSuccessful();
        $browser->request('GET', self::LIVE, server: ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseIsSuccessful();
    }

    public function testOtherPlayersAreRefused(): void
    {
        $browser = self::createClient();
        // Olivia's player - a participant, no organiser
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);

        $browser->request('GET', self::PAGE);
        self::assertResponseStatusCodeSame(403);
        $browser->request('GET', self::LIVE, server: ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseStatusCodeSame(403);
    }

    public function testARoundWithoutOnlineTimingHasNoControlRoom(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        $browser->request('GET', '/en/online-rounds/' . OfficialResultsFixture::ROUND_GROUP_A . '/control');
        self::assertResponseStatusCodeSame(404);

        $browser->request('GET', '/en/online-rounds/' . OfficialResultsFixture::ROUND_GROUP_A . '/live.json', server: ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseStatusCodeSame(404);
        self::assertSame(['error' => 'round_not_online'], $this->json($browser));

        $browser->request('GET', '/en/online-rounds/018d0050-0000-0000-0000-00000000dead/live.json', server: ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseStatusCodeSame(404);
        self::assertSame(['error' => 'round_not_found'], $this->json($browser));
    }

    public function testTheLiveStateHasTheClockAndEveryParticipant(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $browser->disableReboot();

        $startMs = $this->startOnlineRound(1200);
        $onlineEntry = $this->onlineEntryOf(OnlineRoundsFixture::ENTRY_CONNECTED);
        $tapId = $this->finishTap($onlineEntry, $startMs + 1_100_000);
        $this->finishTap($onlineEntry, $startMs + 1_150_000);
        $undoneId = $this->finishTap($onlineEntry, $startMs + 1_160_000);
        $this->undoTap($onlineEntry, $undoneId, $startMs + 1_165_000);
        $older = $this->evidence($onlineEntry, OnlineMediaKind::Periodic, $startMs + 30_000);
        $latest = $this->evidence($onlineEntry, OnlineMediaKind::Periodic, $startMs + 60_000);
        // Registered, never reported uploaded - not shown
        $this->evidence($onlineEntry, OnlineMediaKind::Periodic, $startMs + 90_000, uploaded: false);
        $nowMs = TestClock::milliseconds();
        $this->presence()->beat(self::ROUND, OnlineRoundsFixture::PARTICIPANT_CONNECTED, [
            'deviceId' => OnlineRoundsFixture::DEVICE_CONNECTED,
            'visible' => true,
            'camera' => ['ok' => true, 'w' => 1920, 'h' => 1080, 'fps' => 30.0],
            'clock' => ['offsetMs' => -12.5, 'rttMs' => 38.0],
            'outbox' => ['events' => 0, 'media' => 2],
            'startedAtMs' => $startMs,
            'detector' => null,
        ], $nowMs);
        // A laptop open on the same link - kept apart, never her presence
        $this->presence()->beat(self::ROUND, OnlineRoundsFixture::PARTICIPANT_CONNECTED, ['deviceId' => 'laptop', 'visible' => false], $nowMs - 5_000, holdsEntry: false);

        $browser->request('GET', self::LIVE, server: ['HTTP_ACCEPT' => 'application/json']);

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('no-store', (string) $browser->getResponse()->headers->get('Cache-Control'));
        $state = $this->json($browser);

        self::assertIsInt($state['serverNowMs'] ?? null);
        self::assertIsInt($state['asOfMs'] ?? null);
        self::assertTrue($state['presenceAvailable'] ?? null);
        self::assertSame([
            'id' => self::ROUND,
            'name' => 'Online Round',
            'minutesLimit' => 60,
            'status' => 'running',
            'stopwatchStatus' => 'running',
            'startedAtMs' => $startMs,
            'stoppedAtMs' => null,
            'endsAtMs' => $startMs + 3_600_000,
        ], array_diff_key((array) $state['round'], ['stateHash' => true]));
        self::assertIsArray($state['mercure']);
        self::assertSame(['/round-stopwatch/' . self::ROUND], $state['mercure']['topics'] ?? null);

        $participants = $state['participants'];
        self::assertIsArray($participants);
        self::assertSame(['Arthur Anonymous', 'Olivia Online'], array_column($participants, 'name'));

        [$arthur, $olivia] = $participants;
        self::assertIsArray($arthur);
        self::assertFalse($arthur['seen'], 'his phone never made contact');
        self::assertNull($arthur['presence']);
        self::assertNull($arthur['otherDevice']);
        self::assertNull($arthur['finish']);
        self::assertNull($arthur['photo']);

        self::assertIsArray($olivia);
        self::assertSame(OnlineRoundsFixture::PARTICIPANT_CONNECTED, $olivia['participantId']);
        self::assertSame(OnlineRoundsFixture::ENTRY_CONNECTED, $olivia['entryId']);
        self::assertTrue($olivia['seen']);
        self::assertIsInt($olivia['readyAtMs']);
        self::assertSame(OnlineRoundsFixture::DEVICE_CONNECTED, $olivia['activeDeviceId']);
        // Whole floats travel as JSON integers
        self::assertSame(38, $olivia['readyClockRttMs']);
        self::assertSame([
            'lastSeenMs' => $nowMs,
            'deviceId' => OnlineRoundsFixture::DEVICE_CONNECTED,
            'visible' => true,
            'camera' => ['ok' => true, 'w' => 1920, 'h' => 1080, 'fps' => 30],
            'clock' => ['offsetMs' => -12.5, 'rttMs' => 38],
            'outbox' => ['events' => 0, 'media' => 2],
            // Whether the page plays the hosts: this one does not say
            'hosts' => null,
            'startReported' => true,
            'startedAtMs' => $startMs,
            'detector' => null,
        ], $olivia['presence']);
        // Phase 2: the round's detection (off in the fixture) and no candidate
        self::assertSame('off', $state['detection'] ?? null);
        self::assertArrayHasKey('candidate', $olivia);
        self::assertNull($olivia['candidate']);
        self::assertSame(['deviceId' => 'laptop', 'lastSeenMs' => $nowMs - 5_000], $olivia['otherDevice']);
        // The last tap not taken back
        self::assertIsArray($olivia['finish']);
        self::assertSame($startMs + 1_150_000, $olivia['finish']['momentMs']);
        self::assertNotSame($tapId, $olivia['finish']['eventId']);
        self::assertSame('pending', $olivia['review']);
        self::assertSame([], $olivia['flags']);
        // The latest uploaded periodic photo, with a short-lived URL
        self::assertIsArray($olivia['photo']);
        self::assertSame($latest->id->toString(), $olivia['photo']['mediaId']);
        self::assertNotSame($older->id->toString(), $olivia['photo']['mediaId']);
        self::assertSame($startMs + 60_000, $olivia['photo']['takenMs']);
        self::assertIsString($olivia['photo']['url']);
        self::assertStringStartsWith(FakeOnlineMediaStorage::BASE_URL . '/primary/online/', $olivia['photo']['url']);
        self::assertStringContainsString('X-Fake-Expires=120', $olivia['photo']['url']);
    }

    /**
     * A run is one start of the round clock: after a Reset and a new start, a tap of the run that was is no finish -
     * neither while the new round runs nor while it waits for its start
     */
    public function testATapOfAnEarlierRunIsNoFinish(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $browser->disableReboot();

        $startMs = $this->startOnlineRound(600);
        $onlineEntry = $this->onlineEntryOf(OnlineRoundsFixture::ENTRY_CONNECTED);
        $this->finishTap($onlineEntry, $startMs - 1_800_000);

        $browser->request('GET', self::LIVE, server: ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseIsSuccessful();
        self::assertNoFinish($this->olivia($browser));

        $this->onlineRound()->resetStopwatch();
        $this->entityManager()->flush();

        $browser->request('GET', self::LIVE, server: ['HTTP_ACCEPT' => 'application/json']);
        self::assertNoFinish($this->olivia($browser));

        // A tap of this run is one
        $startMs = $this->startOnlineRound(300);
        // The requests cleared the entity manager - read it again
        $this->finishTap($this->onlineEntryOf(OnlineRoundsFixture::ENTRY_CONNECTED), $startMs + 120_000);
        $browser->request('GET', self::LIVE, server: ['HTTP_ACCEPT' => 'application/json']);
        $finish = $this->olivia($browser)['finish'] ?? null;
        self::assertIsArray($finish);
        self::assertSame($startMs + 120_000, $finish['momentMs']);
    }

    public function testATapThatCameTooLateToBeRecordedByItselfWaitsForAHost(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $browser->disableReboot();
        $startMs = $this->startOnlineRound(600);
        $this->finishTap($this->onlineEntryOf(OnlineRoundsFixture::ENTRY_CONNECTED), $startMs + 300_000, $startMs + 316_000);

        $browser->request('GET', self::LIVE, server: ['HTTP_ACCEPT' => 'application/json']);
        self::assertArrayNotHasKey('waitsLateMs', $this->olivia($browser), 'a reviewed round: every result waits anyway');

        self::getContainer()->get(Connection::class)->executeStatement('UPDATE online_round SET confirmation = :automatic', ['automatic' => 'automatic']);
        $this->entityManager()->clear();
        $browser->request('GET', self::LIVE, server: ['HTTP_ACCEPT' => 'application/json']);
        self::assertSame(16_000, $this->olivia($browser)['waitsLateMs'] ?? null);

        // Somebody entered a result meanwhile
        self::getContainer()->get(Connection::class)->executeStatement('UPDATE competition_participant_round SET result_seconds = 300 WHERE id = :id', ['id' => OnlineRoundsFixture::ENTRY_CONNECTED]);
        $browser->request('GET', self::LIVE, server: ['HTTP_ACCEPT' => 'application/json']);
        self::assertArrayNotHasKey('waitsLateMs', $this->olivia($browser));
    }

    /**
     * Two devices paired with a code are one puzzler's, nothing unusual (venue.md §4) - and in a camera round that confirms
     * by itself a Done without a picture around it waits for a host
     */
    public function testTheLiveStateTellsAPairFromAStrangerAndADoneWithoutPictures(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $browser->disableReboot();
        $startMs = $this->startOnlineRound(600);
        $this->finishTap($this->onlineEntryOf(OnlineRoundsFixture::ENTRY_CONNECTED), $startMs + 300_000, $startMs + 300_400);
        $nowMs = TestClock::milliseconds();
        $this->presence()->beat(self::ROUND, OnlineRoundsFixture::PARTICIPANT_CONNECTED, ['deviceId' => OnlineRoundsFixture::DEVICE_CONNECTED], $nowMs);
        $this->presence()->beat(self::ROUND, OnlineRoundsFixture::PARTICIPANT_CONNECTED, ['deviceId' => 'laptop'], $nowMs, holdsEntry: false);

        $browser->request('GET', self::LIVE, server: ['HTTP_ACCEPT' => 'application/json']);
        $olivia = $this->olivia($browser);
        self::assertSame(['deviceId' => 'laptop', 'lastSeenMs' => $nowMs], $olivia['otherDevice']);
        self::assertArrayNotHasKey('waitsForPictures', $olivia, 'a reviewed round: every result waits anyway');

        $bus = self::getContainer()->get(MessageBusInterface::class);
        $issued = $bus->dispatch(new CreateOnlinePairingCode(OnlineRoundsFixture::PARTICIPANT_CONNECTED, OnlineRoundsFixture::DEVICE_CONNECTED))->last(HandledStamp::class)?->getResult();
        self::assertInstanceOf(OnlinePairingCodeIssued::class, $issued);
        $bus->dispatch(new RedeemOnlinePairingCode($issued->code, 'laptop'));
        $this->connection($browser)->executeStatement('UPDATE online_round SET confirmation = :automatic', ['automatic' => 'automatic']);
        $this->entityManager()->clear();

        $browser->request('GET', self::LIVE, server: ['HTTP_ACCEPT' => 'application/json']);
        $olivia = $this->olivia($browser);
        self::assertSame(['deviceId' => 'laptop', 'lastSeenMs' => $nowMs, 'paired' => true], $olivia['otherDevice']);
        self::assertTrue($olivia['waitsForPictures'] ?? null);

        $this->evidence($this->onlineEntryOf(OnlineRoundsFixture::ENTRY_CONNECTED), OnlineMediaKind::Periodic, $startMs + 240_000, verified: true);
        $browser->request('GET', self::LIVE, server: ['HTTP_ACCEPT' => 'application/json']);
        self::assertArrayNotHasKey('waitsForPictures', $this->olivia($browser));
    }

    /**
     * Phase 2 (detection on): the latest finish candidate of the run with how many the run has - an earlier run's is
     * none -, the round's detection mode and the phone's detector as its heartbeat reports it (types checked again)
     */
    public function testTheLiveStateCarriesTheDetection(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $browser->disableReboot();

        $this->detectionMode(OnlineDetectionMode::On);
        $startMs = $this->startOnlineRound(1200);
        $onlineEntry = $this->onlineEntryOf(OnlineRoundsFixture::ENTRY_CONNECTED);
        // An earlier run's raise, then two of this run
        $this->finishCandidate($onlineEntry, $startMs - 60_000);
        $this->finishCandidate($onlineEntry, $startMs + 900_000);
        $latestId = $this->finishCandidate($onlineEntry, $startMs + 1_000_000, receivedAtMs: $startMs + 1_000_800);
        $nowMs = TestClock::milliseconds();
        $this->presence()->beat(self::ROUND, OnlineRoundsFixture::PARTICIPANT_CONNECTED, [
            'deviceId' => OnlineRoundsFixture::DEVICE_CONNECTED,
            'visible' => true,
            'detector' => ['ok' => true, 'fps' => 4.8, 'mode' => 'on', 'state' => 'ready', 'inferenceMs' => 92.5, 'view' => 'angled'],
        ], $nowMs);

        $browser->request('GET', self::LIVE, server: ['HTTP_ACCEPT' => 'application/json']);

        self::assertResponseIsSuccessful();
        self::assertSame('on', $this->json($browser)['detection'] ?? null);
        $olivia = $this->olivia($browser);
        self::assertSame(['eventId' => $latestId, 'momentMs' => $startMs + 1_000_000, 'receivedAtMs' => $startMs + 1_000_800, 'count' => 2], $olivia['candidate']);
        self::assertNull($olivia['finish'], 'no tap - the page decides a candidate is a finish (detection on)');
        $presence = $olivia['presence'];
        self::assertIsArray($presence);
        self::assertSame(['ok' => true, 'fps' => 4.8, 'mode' => 'on', 'state' => 'ready', 'inferenceMs' => 92.5, 'view' => 'angled'], $presence['detector']);

        // What a phone made up is not believed
        $this->presence()->beat(self::ROUND, OnlineRoundsFixture::PARTICIPANT_CONNECTED, [
            'deviceId' => OnlineRoundsFixture::DEVICE_CONNECTED,
            'detector' => ['ok' => 'yes', 'fps' => 'fast', 'state' => 'superb', 'view' => 'sideways'],
        ], $nowMs);
        $browser->request('GET', self::LIVE, server: ['HTTP_ACCEPT' => 'application/json']);
        $presence = $this->olivia($browser)['presence'];
        self::assertIsArray($presence);
        self::assertSame(['ok' => null, 'fps' => null, 'mode' => null, 'state' => null, 'inferenceMs' => null, 'view' => null], $presence['detector']);
    }

    /**
     * @param array<string, mixed> $participant
     */
    private static function assertNoFinish(array $participant): void
    {
        self::assertArrayHasKey('finish', $participant);
        self::assertNull($participant['finish']);
    }

    /**
     * @return array<string, mixed>
     */
    private function olivia(KernelBrowser $browser): array
    {
        $participants = $this->json($browser)['participants'] ?? null;
        self::assertIsArray($participants);

        foreach ($participants as $participant) {
            if (is_array($participant) && ($participant['participantId'] ?? null) === OnlineRoundsFixture::PARTICIPANT_CONNECTED) {
                /** @var array<string, mixed> $participant */
                return $participant;
            }
        }

        self::fail('Olivia is not in the control room');
    }

    /**
     * The "Online timing" page of a round that uses it links its control room and its review; a round that does not
     * use online timing has neither
     */
    public function testTheOnlineTimingPageLeadsToTheControlRoomAndTheReview(): void
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        $crawler = $browser->request('GET', '/en/online-rounds/' . self::ROUND . '/settings');

        self::assertResponseIsSuccessful();
        self::assertSame('/en/online-rounds/' . self::ROUND . '/control', $crawler->filter('[data-online-tool="control"]')->attr('href'));
        self::assertSame('Control room', trim($crawler->filter('[data-online-tool="control"]')->text()));
        self::assertSame('/en/online-rounds/' . self::ROUND . '/review', $crawler->filter('[data-online-tool="review"]')->attr('href'));
        self::assertSame('Review', trim($crawler->filter('[data-online-tool="review"]')->text()));

        $this->connection($browser)->executeStatement(
            "INSERT INTO competition_round (id, competition_id, name, minutes_limit, starts_at, slug)
             VALUES (:id, :competition, 'Round Without', 30, " . TestClock::SQL_NOW . " + INTERVAL '25 days', 'round-without')",
            ['id' => self::ROUND_WITHOUT, 'competition' => self::COMPETITION],
        );

        $crawler = $browser->request('GET', '/en/online-rounds/' . self::ROUND_WITHOUT . '/settings');

        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('[data-online-tool="control"]'));
        self::assertCount(0, $crawler->filter('[data-online-tool="review"]'));
    }

    public function testTheRoundToolsLeadToTheControlRoomAndTheReview(): void
    {
        self::bootKernel();
        $request = Request::create('/en/manage-event-rounds/x');
        $request->setLocale('en');
        self::getContainer()->get(RequestStack::class)->push($request);
        TestingViewer::signIn(self::getContainer(), PlayerFixture::PLAYER_ADMIN);

        $tools = $this->roundTools(self::ROUND, true);
        self::assertSame('/en/online-rounds/' . self::ROUND . '/control?return=/en/x&return_title=Rounds', $tools['online-control'] ?? null);
        self::assertSame('/en/online-rounds/' . self::ROUND . '/review?return=/en/x&return_title=Rounds', $tools['online-review'] ?? null);

        // Any other round - none
        self::assertArrayNotHasKey('online-control', $this->roundTools(OfficialResultsFixture::ROUND_GROUP_A, false));
        self::assertArrayNotHasKey('online-review', $this->roundTools(OfficialResultsFixture::ROUND_GROUP_A, true));
    }

    /**
     * @return array<string, string> tool => href
     */
    private function roundTools(string $roundId, bool $isOnline): array
    {
        $html = self::getContainer()->get(Environment::class)->render('official_results/_round_tool_links.html.twig', [
            'round_id' => $roundId,
            'is_online' => $isOnline,
            'return_url' => '/en/x',
            'return_title' => 'Rounds',
        ]);

        $tools = [];

        foreach ((new Crawler('<div>' . $html . '</div>'))->filter('[data-round-tool]') as $link) {
            \assert($link instanceof \DOMElement);
            $tools[$link->getAttribute('data-round-tool')] = urldecode($link->getAttribute('href'));
        }

        return $tools;
    }

    private function presence(): InMemoryOnlinePresence
    {
        return self::getContainer()->get(InMemoryOnlinePresence::class);
    }

    /**
     * @return array<string, mixed>
     */
    private function json(KernelBrowser $browser): array
    {
        $decoded = json_decode((string) $browser->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    private function connection(KernelBrowser $browser): Connection
    {
        $connection = $browser->getContainer()->get(Connection::class);

        return $connection;
    }
}
