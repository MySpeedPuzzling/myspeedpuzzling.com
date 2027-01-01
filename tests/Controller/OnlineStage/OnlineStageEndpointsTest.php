<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\OnlineStage;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\AskToSpeak;
use SpeedPuzzling\Web\Message\ChangeOnlineStageSettings;
use SpeedPuzzling\Web\Services\AnnouncementModals\ResolveAnnouncementModal;
use SpeedPuzzling\Web\Services\Lounge\LoungeVenue;
use SpeedPuzzling\Web\Services\OnlineRounds\InMemoryOnlinePresence;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineBoard;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineLiveState;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlinePeopleDirectory;
use SpeedPuzzling\Web\Services\Stage\StagePresence;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\LiveVideoTesting;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\StageSwitch;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The Studio's Stage tab and its endpoints (venue-parts.md §3): the event's organisers and admins only; every click
 * carries the number of the state it was made on and a refusal answers the stage as it is now; slides are pictures
 * checked before they are stored.
 */
final class OnlineStageEndpointsTest extends WebTestCase
{
    use LiveVideoTesting;

    private const string COMPETITION = OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP;
    private const string BASE = '/en/online-competitions/' . self::COMPETITION . '/stage';
    private const string ORGANISER = PlayerFixture::PLAYER_WITH_STRIPE;
    private const array UPLOAD_HEADERS = ['HTTP_X_CSRF_TOKEN' => 'csrf-token', 'HTTP_ACCEPT' => 'application/json', 'HTTP_ORIGIN' => 'http://localhost', 'HTTP_REFERER' => 'http://localhost/'];
    private const string DAY = 'hall:' . self::COMPETITION . ':2026-10-14';

    protected function tearDown(): void
    {
        $this->restoreLiveVideo();

        parent::tearDown();
    }

    public function testOnlyTheEventsOrganisers(): void
    {
        $browser = self::createClient();
        $this->roundInAnHour($browser);

        foreach ([PlayerFixture::PLAYER_REGULAR, self::ORGANISER] as $player) {
            TestingLogin::asPlayer($browser, $player);
            $browser->request('GET', self::BASE);
            self::assertResponseStatusCodeSame(403, $player);
            $browser->request('GET', self::BASE . '/state');
            self::assertResponseStatusCodeSame(403, $player);
            $this->post($browser, ['act' => 'go_live', 'day' => self::DAY, 'version' => 0]);
            self::assertResponseStatusCodeSame(403, $player);
            $browser->request('POST', self::BASE . '/slides', ['slideId' => Uuid::uuid7()->toString()], ['file' => $this->picture()], self::UPLOAD_HEADERS);
            self::assertResponseStatusCodeSame(403, $player);
        }

        self::assertSame([0, 0], [$this->connection($browser)->fetchOne('SELECT COUNT(*) FROM online_stage'), $this->connection($browser)->fetchOne('SELECT COUNT(*) FROM online_slide')]);

        $this->connection($browser)->insert('competition_maintainer', ['competition_id' => self::COMPETITION, 'player_id' => self::ORGANISER]);
        self::ensureKernelShutdown();
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, self::ORGANISER);
        $crawler = $browser->request('GET', self::BASE);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('no-store', (string) $browser->getResponse()->headers->get('Cache-Control'));
        // The Broadcast off (the default): the Stage alone - its "Broadcast" tab shows while the switch is on (OnlineTimingMenusTest)
        self::assertSame(['stage'], $crawler->filter('[data-online-stage-tab]')->each(static fn ($tab): string => (string) $tab->attr('data-online-stage-tab')));
        self::assertSame('page', $crawler->filter('[data-online-stage-tab="stage"]')->attr('aria-current'));
        // The day's round now: its puzzle card, painted from the state (no read of its own), empty in the markup
        // Beside the preview (the side column), so the scenes, Mute and Off air keep their place on the first screen
        $puzzle = $crawler->filter('.online-stage-side .online-host-puzzle[data-host-puzzle]');
        self::assertCount(1, $puzzle);
        // The round's Live video is off: its hosts can go live all the same
        self::assertCount(0, $crawler->filter('[data-online-stage-missing="video"]'));
        self::assertCount(1, $crawler->filter('[data-online-stage-target="start"]'));
        self::assertSame('', (string) $puzzle->attr('data-host-puzzle-url'));
        self::assertNotNull($puzzle->filter('[data-puzzle-card="card"]')->attr('hidden'));
        self::assertSame('', trim($puzzle->text()));
        // A live page: no announcement modal over it
        self::assertContains('online_stage', ResolveAnnouncementModal::QUIET_ROUTES);
    }

    /**
     * A held slide is free on a day once that day's first round started: the Slides section says so only when the event has
     * online rounds on more than one day - upload the next day's puzzle slides on that day
     */
    public function testTheSlidesSayHowHeldSlidesWorkOnlyForSeveralDays(): void
    {
        $browser = self::createClient();
        $this->roundInAnHour($browser);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        $crawler = $browser->request('GET', self::BASE);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('[data-online-stage-held-by-day]'), 'one day: nothing to say');

        $this->copyRound($browser, 'day-two', '2026-10-15 13:00:00');

        $crawler = $browser->request('GET', self::BASE);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString("upload the next day's puzzle slides on that day", $crawler->filter('[data-online-stage-held-by-day]')->text());
    }

    /**
     * Another online round of the fixture's: a copy of its round with its online timing - its id
     */
    private function copyRound(KernelBrowser $browser, string $slug, string $startsAt): string
    {
        $connection = $this->connection($browser);
        $round = Uuid::uuid7()->toString();
        $connection->executeStatement('CREATE TEMP TABLE copied_round AS SELECT * FROM competition_round WHERE id = :id', ['id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO]);
        $connection->executeStatement("UPDATE copied_round SET id = :round, slug = :slug, name = :slug, starts_at = :startsAt, stopwatch_status = NULL, stopwatch_started_at = NULL, stopwatch_stopped_at = NULL", ['round' => $round, 'slug' => $slug, 'startsAt' => $startsAt]);
        $connection->executeStatement('INSERT INTO competition_round SELECT * FROM copied_round');
        $connection->executeStatement('DROP TABLE copied_round');
        $connection->executeStatement(
            "INSERT INTO online_round (id, round_id, enabled_at, detection_mode, video_enabled, participants_see_each_other, studio_enabled, recording_enabled, unfinished_measure, missing_piece_rule)
             SELECT :id, :round, enabled_at, detection_mode, video_enabled, participants_see_each_other, studio_enabled, recording_enabled, unfinished_measure, missing_piece_rule FROM online_round WHERE round_id = :first",
            ['id' => Uuid::uuid7()->toString(), 'round' => $round, 'first' => OnlineRoundsFixture::ROUND_ONLINE_SOLO],
        );

        return $round;
    }

    /**
     * The Stage tab has the counts of the round now (§3 "Who sees what": ready, solving, finished - from the live board the
     * phones read) and the hosts' message box of the control room, posting to the round's own route
     */
    public function testTheStageTabHasTheCountsAndTheHostsMessageBox(): void
    {
        $browser = self::createClient();
        $this->roundInAnHour($browser);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        $crawler = $browser->request('GET', self::BASE);
        self::assertResponseIsSuccessful();
        // ... and how many watch the Stage (StageAudience - the number a guest's prompt says)
        self::assertMatchesRegularExpression('/^Ready: \d+ of \d+ · \d+ watching$/', trim($crawler->filter('[data-online-stage-counts]')->text()));
        self::assertCount(1, $crawler->filter('form[data-online-messages-send][action$="/online-rounds/' . OnlineRoundsFixture::ROUND_ONLINE_SOLO . '/messages/send"]'));
        self::assertCount(0, $crawler->filter('[data-online-stage-messages-of]'), 'one round that day: no choice of round');
        self::assertSame(OnlineRoundsFixture::ROUND_ONLINE_SOLO, $crawler->filter('turbo-frame#online-stage-clock [data-online-stage-clock]')->attr('data-online-stage-clock'));
        self::assertCount(0, $crawler->filter('[data-online-stage-clock-rounds]'));

        $browser->request('GET', self::BASE . '/state');
        $counts = $this->json($browser)['counts'] ?? null;
        self::assertIsString($counts);
        self::assertMatchesRegularExpression('/^Ready: \d+ of \d+ · \d+ watching$/', $counts);
        self::assertSame([], $this->json($browser)['voices'] ?? null, 'nobody on the Stage: no stage voice to play');

        // The round runs: who solves and who finished
        $this->connection($browser)->executeStatement(
            "UPDATE competition_round SET starts_at = '2026-10-14 11:50:00', stopwatch_status = 'running', stopwatch_started_at = '2026-10-14 11:50:00' WHERE id = :id",
            ['id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO],
        );
        self::getContainer()->get(OnlineBoard::class)->forget(OnlineRoundsFixture::ROUND_ONLINE_SOLO);
        $browser->request('GET', self::BASE . '/state');
        $counts = $this->json($browser)['counts'] ?? null;
        self::assertIsString($counts);
        self::assertMatchesRegularExpression('/^Solving: \d+ · Finished: \d+ of \d+ · \d+ watching$/', $counts);

        // A day of two rounds: the box is the running round's, the other one a link away - never a message to the wrong round
        $later = $this->copyRound($browser, 'later-round', '2026-10-14 15:00:00');
        $crawler = $browser->request('GET', self::BASE);
        self::assertCount(1, $crawler->filter('form[data-online-messages-send][action$="/online-rounds/' . OnlineRoundsFixture::ROUND_ONLINE_SOLO . '/messages/send"]'));
        self::assertCount(1, $crawler->filter('[data-online-stage-messages-of] a[href*="round=' . $later . '"]'));
        $crawler = $browser->request('GET', self::BASE . '?day=' . rawurlencode(self::DAY) . '&round=' . $later);
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('form[data-online-messages-send][action$="/online-rounds/' . $later . '/messages/send"]'));

        // The clock with "Start in 10 s" (_clock.html.twig): the round asked for; not asked, the one that runs - and once it
        // is over the next one to start, never the one before
        $clockOf = static fn (): null|string => $browser->request('GET', self::BASE . '?day=' . rawurlencode(self::DAY))->filter('[data-online-stage-clock]')->attr('data-online-stage-clock');
        self::assertSame($later, $crawler->filter('[data-online-stage-clock]')->attr('data-online-stage-clock'));
        self::assertCount(1, $crawler->filter('turbo-frame#online-stage-clock [data-online-stage-clock-rounds] a'));
        self::assertSame(OnlineRoundsFixture::ROUND_ONLINE_SOLO, $clockOf());
        $this->connection($browser)->executeStatement(
            "UPDATE competition_round SET stopwatch_status = 'stopped', stopwatch_stopped_at = '2026-10-14 11:55:00' WHERE id = :id",
            ['id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO],
        );
        self::assertSame($later, $clockOf());
    }

    /**
     * Hosts share the Stage page on a screen: neither its clock's first state nor what it polls has anybody of the round in
     * it - the control room's answer has everybody. How many phones hold the start is the control room's own count.
     */
    public function testTheClockOfTheStageKnowsNobody(): void
    {
        $browser = self::createClient();
        $this->roundInAnHour($browser);
        $this->connection($browser)->executeStatement(
            "UPDATE competition_round SET stopwatch_status = 'running', stopwatch_started_at = '2026-10-14 12:00:08' WHERE id = :id",
            ['id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO],
        );
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $nowMs = TestClock::milliseconds();
        $startMs = new \DateTimeImmutable('2026-10-14 12:00:08', new \DateTimeZone('UTC'))->getTimestamp() * 1000;
        $presence = self::getContainer()->get(InMemoryOnlinePresence::class);
        // One phone holds the start, one does not yet
        $presence->beat(OnlineRoundsFixture::ROUND_ONLINE_SOLO, OnlineRoundsFixture::PARTICIPANT_CONNECTED, ['deviceId' => OnlineRoundsFixture::DEVICE_CONNECTED, 'startedAtMs' => $startMs], $nowMs);
        $presence->beat(OnlineRoundsFixture::ROUND_ONLINE_SOLO, OnlineRoundsFixture::PARTICIPANT_ANONYMOUS, ['deviceId' => OnlineRoundsFixture::DEVICE_CONNECTED, 'startedAtMs' => null], $nowMs);

        $page = $browser->request('GET', self::BASE);
        self::assertResponseIsSuccessful();
        $first = json_decode($page->filter('#online-stage-clock [data-online-control-target="initialState"]')->text(), true, flags: JSON_THROW_ON_ERROR);
        $urls = json_decode((string) $page->filter('[data-online-stage-clock]')->attr('data-online-control-urls-value'), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($first);
        self::assertIsArray($urls);
        self::assertIsString($urls['live']);

        $browser->request('GET', $urls['live'], server: ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseIsSuccessful();
        $answer = $this->json($browser);
        $round = ['id', 'name', 'minutesLimit', 'status', 'stopwatchStatus', 'startedAtMs', 'stoppedAtMs', 'endsAtMs', 'stateHash'];

        foreach ([$first, $answer] as $state) {
            self::assertSame(['serverNowMs', 'asOfMs', 'round', 'presenceAvailable', 'startReach', 'secretAtStart', 'mercure'], array_keys($state));
            self::assertIsArray($state['round']);
            self::assertSame($round, array_keys($state['round']));
            self::assertSame('scheduled', $state['round']['status']);
            self::assertSame(['have' => 1, 'present' => 2], $state['startReach']);
        }

        // The control room reads the people, the same phones among them - and counts a phone as there equally long
        $browser->request('GET', '/en/online-rounds/' . OnlineRoundsFixture::ROUND_ONLINE_SOLO . '/live.json', server: ['HTTP_ACCEPT' => 'application/json']);
        self::assertNotEmpty($this->json($browser)['participants'] ?? null);
        self::assertStringContainsString('export const ONLINE_FRESH_MS = ' . OnlineLiveState::PHONE_FRESH_MS . ';', (string) file_get_contents(__DIR__ . '/../../../assets/online/review_control.js'));

        // For the hosts only
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $browser->request('GET', $urls['live'], server: ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseStatusCodeSame(403);
    }

    public function testAHostRunsTheStageAndAnOlderClickIsRefused(): void
    {
        $browser = self::createClient();
        $this->roundInAnHour($browser);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        $browser->request('GET', self::BASE . '/state');
        self::assertResponseIsSuccessful();
        $state = $this->json($browser);
        self::assertSame(self::DAY, $state['day'] ?? null);
        self::assertSame(0, $state['version'] ?? null);

        $this->post($browser, ['act' => 'join', 'day' => self::DAY, 'version' => 0]);
        self::assertResponseIsSuccessful();
        self::assertSame(1, $this->json($browser)['version'] ?? null);
        // The Stage has no Go live: joining is going on air (venue-parts.md §3 "As built: A0")
        $this->post($browser, ['act' => 'go_live', 'day' => self::DAY, 'version' => 1]);
        self::assertResponseStatusCodeSame(409);
        self::assertSame('scene_retired', $this->json($browser)['error'] ?? null);
        self::assertNotSame('', $this->json($browser)['message'] ?? '');

        // "The host stays on air": camera off with the microphone on = still the speaker, drawn by initials; a reload
        // (`away`) keeps them - no break - until the grace ends; an asked Leave takes them off at once
        $this->post($browser, ['act' => 'beat', 'day' => self::DAY, 'camera' => false, 'microphone' => true, 'screen' => false]);
        self::assertResponseIsSuccessful();
        $browser->request('GET', self::BASE . '/state');
        $stage = $this->json($browser)['stage'] ?? null;
        self::assertIsArray($stage);
        $speaker = $stage['speaker'] ?? null;
        self::assertIsArray($speaker);
        self::assertSame(['host', true, null], [$stage['scene'] ?? null, $speaker['cameraOff'] ?? null, $speaker['away'] ?? null]);
        $this->post($browser, ['act' => 'away', 'day' => self::DAY, 'camera' => true, 'microphone' => true, 'screen' => false]);
        $browser->request('GET', self::BASE . '/state');
        $state = $this->json($browser);
        $stage = $state['stage'] ?? null;
        $nowMs = $state['serverNowMs'] ?? null;
        self::assertIsArray($stage);
        self::assertIsInt($nowMs);
        $speaker = $stage['speaker'] ?? null;
        self::assertIsArray($speaker);
        self::assertSame(['host', true, null], [$stage['scene'] ?? null, $speaker['away'] ?? null, $speaker['cameraOff'] ?? null]);
        self::assertSame($nowMs + StagePresence::AWAY_GRACE_MS, $stage['changesAtMs'] ?? null, 'the phones read again when the grace ends');
        // A second tab of the host closing: its Leave (another tab id) leaves the tab that beats now on the stage
        $this->post($browser, ['act' => 'beat', 'day' => self::DAY, 'camera' => true, 'microphone' => true, 'screen' => false, 'tab' => 'tab-live-0000001']);
        $this->post($browser, ['act' => 'left', 'day' => self::DAY, 'tab' => 'tab-other-000002']);
        $browser->request('GET', self::BASE . '/state');
        $stage = $this->json($browser)['stage'] ?? null;
        self::assertIsArray($stage);
        self::assertSame('host', $stage['scene'] ?? null);
        $this->post($browser, ['act' => 'left', 'day' => self::DAY, 'tab' => 'tab-live-0000001']);
        $browser->request('GET', self::BASE . '/state');
        $stage = $this->json($browser)['stage'] ?? null;
        self::assertIsArray($stage);
        // Nobody there: the Stage shows nothing - never "We'll be right back"
        self::assertSame([null, 'call', false], [$stage['scene'] ?? null, $stage['layout'] ?? null, $stage['live'] ?? null]);

        // A click made on the first state: refused, with the stage as it is now
        $this->post($browser, ['act' => 'slide_off', 'day' => self::DAY, 'version' => 0]);
        self::assertResponseStatusCodeSame(409);
        $refused = $this->json($browser);
        self::assertSame('outdated', $refused['error'] ?? null);
        self::assertSame(1, $refused['version'] ?? null);
        self::assertNotSame('', $refused['message'] ?? '');

        // A click without the header's token changes nothing
        $browser->request('POST', self::BASE . '/act', server: ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'], content: json_encode(['act' => 'slide_off', 'day' => self::DAY, 'version' => 1], JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame(403);
        self::assertSame(1, $this->connection($browser)->fetchOne('SELECT version FROM online_stage'));

        // A kind of stage this release does not know is no act
        $this->post($browser, ['act' => 'slide_off', 'day' => self::DAY, 'version' => 1, 'kind' => 'program']);
        self::assertResponseStatusCodeSame(422);

        // Not a day of this event
        $this->post($browser, ['act' => 'leave', 'day' => 'hall:' . self::COMPETITION . ':2026-10-20', 'version' => 1]);
        self::assertResponseStatusCodeSame(409);
        self::assertSame('unknown_day', $this->json($browser)['error'] ?? null);
    }

    /**
     * One host, two pages - a laptop with the camera, a phone without: each beats with its own `device`, so the host
     * stays "with a camera" whichever beat came last, and leaving the phone keeps the laptop (StagePresence)
     */
    public function testOneHostsTwoPagesBeatApart(): void
    {
        $browser = self::createClient();
        $this->roundInAnHour($browser);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        // null: the host is not there; else whether they have a camera
        $camera = static function (): null|bool {
            $present = self::getContainer()->get(StagePresence::class)->presentOn(self::COMPETITION, '2026-10-14', TestClock::timestamp() * 1000);

            return isset($present[PlayerFixture::PLAYER_ADMIN]) ? $present[PlayerFixture::PLAYER_ADMIN]['camera'] : null;
        };

        $this->post($browser, ['act' => 'beat', 'day' => self::DAY, 'camera' => true, 'screen' => false, 'device' => 'laptop-1']);
        self::assertResponseIsSuccessful();
        $this->post($browser, ['act' => 'beat', 'day' => self::DAY, 'camera' => false, 'screen' => false, 'device' => 'phone-2']);
        self::assertTrue($camera(), 'the phone\'s beat does not take the laptop\'s camera');

        $this->post($browser, ['act' => 'left', 'day' => self::DAY, 'device' => 'phone-2']);
        self::assertTrue($camera(), 'the laptop stays');
        $this->post($browser, ['act' => 'left', 'day' => self::DAY, 'device' => 'laptop-1']);
        self::assertNull($camera());
    }

    /**
     * The control room's live sign (venue-parts.md §3 "As built: one live sign") from what the host's Stage page last said, and how many of
     * the round wait for a tap before they hear the hosts - a number, never who
     */
    public function testTheStateSaysWhatTheHostIsNowAndHowManyMayNotHear(): void
    {
        $browser = self::createClient();
        $this->roundInAnHour($browser);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $state = function () use ($browser): array {
            $browser->request('GET', self::BASE . '/state');
            $answer = $this->json($browser);

            return [is_array($answer['me'] ?? null) ? $answer['me']['sign'] ?? null : null, $answer['mayNotHear'] ?? null];
        };
        $seen = function () use ($browser): mixed {
            $me = $this->json($browser)['me'] ?? null;

            return is_array($me) ? $me['camera'] ?? null : null;
        };
        $beat = fn (bool $camera, bool $microphone, null|bool $muted, string $act = 'beat') => $this->post($browser, ['act' => $act, 'day' => self::DAY, 'camera' => $camera, 'microphone' => $microphone, 'screen' => false] + ($muted === null ? [] : ['muted' => $muted]));

        [$sign, $waiting] = $state();
        self::assertSame('off', $sign);
        self::assertSame(0, $waiting);
        $beat(true, true, false);
        self::assertSame('off', $state()[0], 'camera and microphone on, but not on the Stage');
        $this->post($browser, ['act' => 'join', 'day' => self::DAY, 'version' => 0]);
        self::assertSame('live', $state()[0]);
        self::assertTrue($seen());
        $beat(false, true, false);
        self::assertSame('live', $state()[0], 'a tablet behind the control room: heard');
        self::assertFalse($seen(), 'and not seen');
        $beat(true, true, true);
        self::assertSame('muted', $state()[0]);
        $beat(true, true, null);
        self::assertSame('live', $state()[0], 'a page of the release before does not say it');
        $beat(true, false, false);
        self::assertSame('muted', $state()[0], 'a camera alone: nobody hears them');

        $nowMs = TestClock::timestamp() * 1000;
        $presence = self::getContainer()->get(InMemoryOnlinePresence::class);
        foreach (['waiting', 'silenced', 'on'] as $hosts) {
            $presence->beat(OnlineRoundsFixture::ROUND_ONLINE_SOLO, Uuid::uuid7()->toString(), ['hosts' => $hosts], $nowMs);
        }
        $presence->beat(OnlineRoundsFixture::ROUND_ONLINE_SOLO, Uuid::uuid7()->toString(), ['hosts' => 'waiting'], $nowMs - 600_000);
        self::assertSame(1, $state()[1], 'only a page here now that waits for a tap');

        $beat(true, true, null, 'away');
        self::assertSame('away', $state()[0], 'their page is loading again');
        $beat(false, false, null, 'left');
        self::assertSame('off', $state()[0]);
    }

    /**
     * Whose key a host's page asks for: the day's round now - its end decides how long the key lasts. The page's Broadcast
     * asks the same way (BroadcastHostView)
     */
    public function testTheHostsKeyIsTheOneOfTheRoundNow(): void
    {
        $browser = self::createClient();
        $this->roundInAnHour($browser);
        $second = $this->copyRound($browser, 'second-of-the-day', '2026-10-14 15:00:00');
        $browser->getContainer()->get(MessageBusInterface::class)->dispatch(new ChangeOnlineStageSettings(self::COMPETITION, PlayerFixture::PLAYER_ADMIN, StageSwitch::Broadcast, true));
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $asked = function () use ($browser): array {
            $browser->request('GET', self::BASE . '/state');
            self::assertResponseIsSuccessful();
            $stage = $this->json($browser)['tokenUrl'] ?? null;
            $browser->request('GET', '/en/online-competitions/' . self::COMPETITION . '/broadcast/state');
            self::assertResponseIsSuccessful();

            return [$stage, $this->json($browser)['tokenUrl'] ?? null];
        };
        $urls = static fn (string $round): array => array_fill(0, 2, '/en/online-rounds/' . $round . '/video-token');

        self::assertSame($urls(OnlineRoundsFixture::ROUND_ONLINE_SOLO), $asked(), 'nothing started: the first');

        $connection = $this->connection($browser);
        $connection->executeStatement("UPDATE competition_round SET stopwatch_status = 'stopped', stopwatch_started_at = '2026-10-14 10:00:00', stopwatch_stopped_at = '2026-10-14 11:00:00' WHERE id = :id", ['id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO]);
        $connection->executeStatement("UPDATE competition_round SET stopwatch_status = 'running', stopwatch_started_at = '2026-10-14 11:30:00' WHERE id = :id", ['id' => $second]);
        self::assertSame($urls($second), $asked());

        // A second round without Live video gives the host a key like any other
        $browser->request('POST', '/en/online-rounds/' . $second . '/video-token', server: self::UPLOAD_HEADERS + ['CONTENT_TYPE' => 'application/json'], content: '{"room":"hall"}');
        self::assertResponseIsSuccessful();
        self::assertSame(self::DAY, $this->json($browser)['room'] ?? null, 'the hall is the day\'s');
    }

    /**
     * Whom the hosts' pages may play (assets/online/lounge_sound.js) is the lounge's own list - open, muted, closed
     */
    public function testTheStateSaysWhoMayBeHeardInTheLounge(): void
    {
        $browser = self::createClient();
        $this->roundInAnHour($browser);
        // The round is over: the lounge is open, nobody is still solving
        $this->connection($browser)->executeStatement("UPDATE competition_round SET starts_at = '2026-10-14 11:30:00', stopwatch_status = 'stopped', stopwatch_started_at = '2026-10-14 11:30:00', stopwatch_stopped_at = '2026-10-14 11:40:00' WHERE id = :id", ['id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO]);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $lounge = function () use ($browser): mixed {
            $browser->request('GET', self::BASE . '/state');
            self::assertResponseIsSuccessful();

            return $this->json($browser)['lounge'] ?? null;
        };

        self::assertSame(['open' => true, 'heard' => ['h:*'], 'ageMs' => 0], $lounge());

        $participantId = OnlineRoundsFixture::PARTICIPANT_CONNECTED;
        $bus = $browser->getContainer()->get(MessageBusInterface::class);
        $bus->dispatch(new AskToSpeak(self::COMPETITION, self::DAY, OnlineRoundsFixture::ROUND_ONLINE_SOLO, $participantId, 'p:aaaa', $participantId, false));
        $browser->getContainer()->get(LoungeVenue::class)->forget(self::DAY);
        self::assertSame(['open' => true, 'heard' => ['h:*', 'p:aaaa'], 'ageMs' => 0], $lounge());

        $browser->request('POST', '/en/online-competitions/' . self::COMPETITION . '/moderation/act', ['_token' => 'csrf-token', 'act' => 'mute', 'day' => self::DAY, 'participant_id' => $participantId]);
        self::assertSame(['open' => true, 'heard' => ['h:*'], 'ageMs' => 0], $lounge());

        $browser->request('POST', '/en/online-competitions/' . self::COMPETITION . '/moderation/act', ['_token' => 'csrf-token', 'act' => 'close_lounge', 'day' => self::DAY]);
        $closed = $lounge();
        self::assertIsArray($closed);
        self::assertFalse($closed['open'] ?? null);
    }

    /**
     * The Stage has no Results scene since A0 (venue-parts.md §3 "As built: A0" - it comes back with the Broadcast, B1):
     * the act is refused and the hosts' state reads no board
     */
    public function testTheStageHasNoResultsScene(): void
    {
        $browser = self::createClient();
        $this->roundInAnHour($browser);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        $this->post($browser, ['act' => 'scene', 'scene' => 'results', 'version' => 0, 'day' => self::DAY]);
        self::assertResponseStatusCodeSame(409);
        self::assertSame('scene_retired', $this->json($browser)['error'] ?? null);
        $browser->request('GET', self::BASE . '/state');
        self::assertNull($this->json($browser)['results'] ?? null);
        self::assertSame(0, $this->connection($browser)->fetchOne('SELECT COUNT(*) FROM online_stage'));
    }

    /**
     * The hosts' page suggests Host before the start, Live while a round runs, Results after it - the Broadcast's buttons
     * (B1); the Stage takes no scene since A0 (venue-parts.md §3 "As built: A0"), so its state carries no wall
     */
    public function testTheHostsGetTheSuggestedSceneAndTheStageNoWall(): void
    {
        $browser = self::createClient();
        $this->roundInAnHour($browser);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        $browser->request('GET', self::BASE . '/state');
        $before = $this->json($browser);
        self::assertSame('host', $before['suggested'] ?? null, 'before the start');
        self::assertSame([], $before['wall'] ?? null, 'not Live: no wall');
        // The puzzle card of the day's round now, by the phones' rule (SecretPuzzleRoutesTest: never more than a puzzler sees)
        $card = $before['puzzle'] ?? null;
        self::assertIsArray($card);
        self::assertIsString($card['roundId'] ?? null);
        self::assertIsArray($card['round'] ?? null);
        self::assertSame(['puzzle', 'puzzleReveal', 'startedAtMs'], array_keys($card['round']));
        self::assertNull($card['round']['startedAtMs']);

        $this->connection($browser)->executeStatement(
            "UPDATE competition_round SET starts_at = '2026-10-14 11:50:00', stopwatch_status = 'running', stopwatch_started_at = '2026-10-14 11:50:00' WHERE id = :id",
            ['id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO],
        );
        $this->connection($browser)->executeStatement('UPDATE competition_participant_round SET result_seconds = 900 WHERE id = :id', ['id' => OnlineRoundsFixture::ENTRY_CONNECTED]);
        $browser->getContainer()->get(OnlineBoard::class)->forget(OnlineRoundsFixture::ROUND_ONLINE_SOLO);
        $browser->request('GET', self::BASE . '/state');
        $running = $this->json($browser);
        self::assertSame('live', $running['suggested'] ?? null, 'while it runs');
        $card = $running['puzzle'] ?? null;
        self::assertIsArray($card);
        self::assertSame(OnlineRoundsFixture::ROUND_ONLINE_SOLO, $card['roundId'] ?? null, 'the round running');
        self::assertIsArray($card['round'] ?? null);
        self::assertIsInt($card['round']['startedAtMs'] ?? null);
        // The wall's rule is the lounge's: live video and "Participants see each other" - what a finisher would get
        $this->connection($browser)->executeStatement(
            "UPDATE online_round SET camera_mode = 'required', video_enabled = true, participants_see_each_other = true WHERE round_id = :id",
            ['id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO],
        );

        $this->post($browser, ['act' => 'scene', 'scene' => 'live', 'version' => 0, 'day' => self::DAY]);
        self::assertResponseStatusCodeSame(409);
        self::assertSame('scene_retired', $this->json($browser)['error'] ?? null);
        $this->post($browser, ['act' => 'join', 'version' => 0, 'day' => self::DAY]);
        self::assertResponseIsSuccessful();
        self::assertSame([], $this->json($browser)['wall'] ?? null, 'the Stage: no puzzle wall');

        $this->connection($browser)->executeStatement(
            "UPDATE competition_round SET stopwatch_status = 'stopped', stopwatch_stopped_at = '2026-10-14 11:55:00' WHERE id = :id",
            ['id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO],
        );
        $browser->request('GET', self::BASE . '/state');
        $after = $this->json($browser);
        self::assertSame('results', $after['suggested'] ?? null, 'after the end');
    }

    /**
     * The card names the zone of the round it shows (a day's rounds may be planned in different zones), keeps its room
     * from the first paint while that round has its one puzzle, and is read only where the page shows it - with live video
     */
    public function testTheStageCardTakesItsRoundsZoneAndIsReadOnlyWithLiveVideo(): void
    {
        $browser = self::createClient();
        $this->roundInAnHour($browser);
        $this->connection($browser)->executeStatement("UPDATE competition_round SET timezone = 'America/New_York' WHERE id = :id", ['id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO]);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        $crawler = $browser->request('GET', self::BASE);
        self::assertResponseIsSuccessful();
        $box = $crawler->filter('.online-host-puzzle[data-host-puzzle]');
        self::assertSame('America/New_York', $box->attr('data-host-puzzle-zone'));
        self::assertStringContainsString('online-host-puzzle--reserved', (string) $box->attr('class'), 'the round has its one puzzle: a card, its room kept');

        $browser->request('GET', self::BASE . '/state');
        $card = $this->json($browser)['puzzle'] ?? null;
        self::assertIsArray($card);
        self::assertSame(OnlineRoundsFixture::ROUND_ONLINE_SOLO, $card['roundId'] ?? null);
        self::assertSame('America/New_York', $card['zone'] ?? null);

        // No live video on this server: no card on the page, no puzzle read for the state
        self::ensureKernelShutdown();
        $this->turnLiveVideoOff();
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $crawler = $browser->request('GET', self::BASE);
        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('[data-host-puzzle]'));
        // Nobody could be live: one sentence instead of a "Go live" that leads nowhere
        self::assertCount(1, $crawler->filter('[data-online-stage-missing="video"]'));
        self::assertCount(0, $crawler->filter('[data-online-stage-target="start"], [data-online-stage-target="startOther"]'));
        $browser->request('GET', self::BASE . '/state');
        $state = $this->json($browser);
        self::assertArrayHasKey('puzzle', $state);
        self::assertNull($state['puzzle']);
    }

    public function testSlidesArePicturesOnly(): void
    {
        $browser = self::createClient();
        $this->roundInAnHour($browser);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $slideId = Uuid::uuid7()->toString();

        $text = tempnam(sys_get_temp_dir(), 'slide_');
        file_put_contents($text, 'not a picture at all');
        $browser->request('POST', self::BASE . '/slides', ['slideId' => Uuid::uuid7()->toString()], ['file' => new UploadedFile($text, 'slide.jpg', 'image/jpeg', null, true)], self::UPLOAD_HEADERS);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('slide_unreadable', $this->json($browser)['error'] ?? null);

        // Over the pixel cap (8000 x 8000 = 64 Mpx, a few hundred bytes): refused by its header, never decoded
        $huge = tempnam(sys_get_temp_dir(), 'slide_') . '.png';
        file_put_contents($huge, self::hugePng(8000));
        $browser->request('POST', self::BASE . '/slides', ['slideId' => Uuid::uuid7()->toString()], ['file' => new UploadedFile($huge, 'huge.png', 'image/png', null, true)], self::UPLOAD_HEADERS);
        self::assertResponseStatusCodeSame(422);
        self::assertSame('slide_too_many_pixels', $this->json($browser)['error'] ?? null);
        self::assertSame('That picture has too many pixels. The limit is 60 megapixels - make it smaller (1920 × 1080 is enough) and add it again.', $this->json($browser)['message'] ?? null);
        self::assertSame(0, $this->connection($browser)->fetchOne('SELECT COUNT(*) FROM online_slide'));

        $browser->request('POST', self::BASE . '/slides', ['slideId' => $slideId], ['file' => $this->picture()], array_diff_key(self::UPLOAD_HEADERS, ['HTTP_X_CSRF_TOKEN' => true]));
        self::assertResponseStatusCodeSame(403, 'the upload carries the header token too');
        self::assertSame('invalid_csrf_token', $this->json($browser)['error'] ?? null);

        $browser->request('POST', self::BASE . '/slides', ['slideId' => $slideId], ['file' => $this->picture()], self::UPLOAD_HEADERS);
        self::assertResponseIsSuccessful();
        $browser->request('GET', self::BASE . '/state');
        $slides = $this->json($browser)['slides'] ?? null;
        self::assertIsArray($slides);
        self::assertCount(1, $slides);
        self::assertIsArray($slides[0]);
        self::assertSame($slideId, $slides[0]['id'] ?? null);
        self::assertSame([64, 36], [$slides[0]['width'] ?? null, $slides[0]['height'] ?? null]);

        // "Not before the start" is one slide and the wanted state - never a list (a stale order cannot un-hold it)
        $this->post($browser, ['act' => 'hold', 'day' => self::DAY, 'slideId' => $slideId, 'held' => true]);
        self::assertResponseIsSuccessful();
        $slides = $this->json($browser)['slides'] ?? null;
        self::assertIsArray($slides);
        self::assertIsArray($slides[0]);
        self::assertTrue($slides[0]['notBeforeStart'] ?? null);
        $this->post($browser, ['act' => 'arrange', 'day' => self::DAY, 'order' => [$slideId], 'heldBack' => []]);
        self::assertResponseIsSuccessful();
        self::assertSame(1, $this->connection($browser)->fetchOne('SELECT COUNT(*) FROM online_slide WHERE not_before_start'));
        $this->post($browser, ['act' => 'hold', 'day' => self::DAY, 'slideId' => $slideId]);
        self::assertResponseStatusCodeSame(422, 'a hold says which state it wants');
    }

    private function roundInAnHour(KernelBrowser $browser): void
    {
        $this->connection($browser)->executeStatement(
            "UPDATE competition_round SET starts_at = '2026-10-14 13:00:00', stopwatch_status = NULL, stopwatch_started_at = NULL, stopwatch_stopped_at = NULL WHERE id = :id",
            ['id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO],
        );
        // Cached for some seconds outside the database: the round's board and the event's people as the test before left them
        self::getContainer()->get(OnlineBoard::class)->forget(OnlineRoundsFixture::ROUND_ONLINE_SOLO);
        self::getContainer()->get(OnlinePeopleDirectory::class)->forget(self::COMPETITION);
    }

    /**
     * @param array<string, mixed> $body
     */
    private function post(KernelBrowser $browser, array $body): void
    {
        $browser->request('POST', self::BASE . '/act', server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_ORIGIN' => 'http://localhost',
            'HTTP_REFERER' => 'http://localhost/',
            'HTTP_X_CSRF_TOKEN' => 'csrf-token',
        ], content: json_encode($body, JSON_THROW_ON_ERROR));
    }

    /**
     * @return array<string, mixed>
     */
    private function json(KernelBrowser $browser): array
    {
        $answer = json_decode((string) $browser->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($answer);

        /** @var array<string, mixed> $answer */
        return $answer;
    }

    private function connection(KernelBrowser $browser): Connection
    {
        return $browser->getContainer()->get(Connection::class);
    }

    private function picture(): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'slide_') . '.jpg';
        $image = imagecreatetruecolor(64, 36);
        assert($image !== false);
        imagejpeg($image, $path);

        return new UploadedFile($path, 'slide.jpg', 'image/jpeg', null, true);
    }

    /**
     * A real PNG of $side x $side black-and-white pixels - tiny, since every row is the same
     */
    private static function hugePng(int $side): string
    {
        $chunk = static fn (string $type, string $data): string => pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
        $row = "\0" . str_repeat("\0", intdiv($side + 7, 8));

        return "\x89PNG\r\n\x1a\n"
            . $chunk('IHDR', pack('NNCCCCC', $side, $side, 1, 0, 0, 0, 0))
            . $chunk('IDAT', (string) gzcompress(str_repeat($row, $side), 9))
            . $chunk('IEND', '');
    }
}
