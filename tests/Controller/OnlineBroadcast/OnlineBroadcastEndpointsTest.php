<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\OnlineBroadcast;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Message\ChangeOnlineStageSettings;
use SpeedPuzzling\Web\Services\AnnouncementModals\ResolveAnnouncementModal;
use SpeedPuzzling\Web\Services\Native\NativePathConfiguration;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineBoard;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlinePeopleDirectory;
use SpeedPuzzling\Web\Services\Stage\StageSignal;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\LiveVideoTesting;
use SpeedPuzzling\Web\Tests\TestDouble\NullMercureHub;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\BroadcastOverlays;
use SpeedPuzzling\Web\Value\StageSwitch;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Mercure\Update;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The Broadcast's director page and its endpoints (venue-parts.md §3 "As built: B"): the event's organisers and admins
 * only; off until the event's "Broadcast" switch is on (the page says so and links the switch, every act is refused);
 * every Broadcast click carries the broadcast row's own number; overlays and "Hide from the broadcast" are switches of
 * their own whose hidden ids never leave the director's state.
 */
final class OnlineBroadcastEndpointsTest extends WebTestCase
{
    use LiveVideoTesting;

    private const string COMPETITION = OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP;
    private const string BASE = '/en/online-competitions/' . self::COMPETITION . '/broadcast';
    private const string STAGE = '/en/online-competitions/' . self::COMPETITION . '/stage';
    private const string ORGANISER = PlayerFixture::PLAYER_WITH_STRIPE;
    private const string DAY = 'hall:' . self::COMPETITION . ':2026-10-14';

    protected function tearDown(): void
    {
        $this->restoreLiveVideo();

        parent::tearDown();
    }

    public function testOnlyTheEventsOrganisersAndOffUntilSwitchedOn(): void
    {
        $browser = self::createClient();
        $this->roundInAnHour($browser);

        foreach ([PlayerFixture::PLAYER_REGULAR, self::ORGANISER] as $player) {
            TestingLogin::asPlayer($browser, $player);
            $browser->request('GET', self::BASE);
            self::assertResponseStatusCodeSame(403, $player);
            $browser->request('GET', self::BASE . '/state?day=' . self::DAY);
            self::assertResponseStatusCodeSame(403, $player);
            $this->post($browser, ['act' => 'go_live', 'day' => self::DAY, 'version' => 0]);
            self::assertResponseStatusCodeSame(403, $player);
        }

        // An admin, the switch off: the page says so and links the switch - no director, every act refused
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $crawler = $browser->request('GET', self::BASE);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('no-store', (string) $browser->getResponse()->headers->get('Cache-Control'));
        self::assertSame('strict-origin-when-cross-origin', $browser->getResponse()->headers->get('Referrer-Policy'));
        self::assertSame('noindex, nofollow', $crawler->filter('meta[name="robots"]')->attr('content'));
        $off = $crawler->filter('[data-testid="online-broadcast-off"]');
        self::assertCount(1, $off);
        self::assertSame('/en/online-competitions/' . self::COMPETITION . '/links#online-stage-card', parse_url((string) $off->filter('a')->attr('href'), PHP_URL_PATH) . '#' . parse_url((string) $off->filter('a')->attr('href'), PHP_URL_FRAGMENT));
        self::assertCount(0, $crawler->filter('[data-controller="online-broadcast"]'));
        $this->post($browser, ['act' => 'go_live', 'day' => self::DAY, 'version' => 0]);
        self::assertResponseStatusCodeSame(409);
        self::assertSame('broadcast_off', $this->json($browser)['error'] ?? null);
        $this->post($browser, ['act' => 'overlay', 'day' => self::DAY, 'name' => 'clock', 'on' => true]);
        self::assertResponseStatusCodeSame(409);
        self::assertSame('broadcast_off', $this->json($browser)['error'] ?? null);
        self::assertSame(0, $this->connection($browser)->fetchOne('SELECT COUNT(*) FROM online_stage'));

        // The way in: the Online timing card's Broadcast row opens the page, only while the switch is on
        $links = '/en/online-competitions/' . self::COMPETITION . '/links';
        self::assertCount(0, $browser->request('GET', $links)->filter('[data-online-broadcast-open]'));
        $this->broadcastOn($browser);
        $open = $browser->request('GET', $links)->filter('[data-online-stage-switch="broadcast"] [data-online-broadcast-open]');
        self::assertSame([['Open the Broadcast', self::BASE]], $open->each(static fn ($link): array => [trim($link->text()), $link->attr('href')]));

        // A live page: no announcement modal, no pull-to-refresh in the apps
        self::assertContains('online_broadcast', ResolveAnnouncementModal::QUIET_ROUTES);
        self::assertContains('online_broadcast', NativePathConfiguration::NO_PULL_TO_REFRESH_EXACT_ROUTES);
    }

    public function testTheDirectorRunsTheBroadcast(): void
    {
        $browser = self::createClient();
        $this->roundInAnHour($browser);
        $this->broadcastOn($browser);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        // The page: the director with its addresses, the scenes, the overlays' switches
        $crawler = $browser->request('GET', self::BASE . '?day=' . self::DAY);
        self::assertResponseIsSuccessful();
        $director = $crawler->filter('[data-controller="online-broadcast"]');
        self::assertCount(1, $director);
        // One name: "Broadcast" in the title, the breadcrumb and the tabs - never "Studio" (B4)
        self::assertStringStartsWith('Broadcast - ', trim($crawler->filter('title')->text()));
        self::assertSame('Broadcast', trim($crawler->filter('.breadcrumb li')->last()->text()));
        self::assertSame([['Stage', self::STAGE], ['Broadcast', self::BASE]], $crawler->filter('.online-stage-tabs a')->each(static fn ($tab): array => [trim($tab->text()), parse_url((string) $tab->attr('href'), PHP_URL_PATH)]));
        self::assertSame('Broadcast', trim($crawler->filter('.online-stage-tabs a[aria-current="page"]')->text()));
        self::assertSame('Stage and broadcast', $crawler->filter('.online-stage-tabs')->attr('aria-label'));
        self::assertStringNotContainsString('Studio', $crawler->filter('title')->text() . ' ' . $crawler->filter('.breadcrumb')->text());
        $urls = json_decode((string) $director->attr('data-online-broadcast-urls-value'), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($urls);
        self::assertSame(self::BASE . '/act', $urls['act'] ?? null);
        self::assertSame(self::STAGE . '/act', $urls['presence'] ?? null, 'a shared screen beats where every host page beats');
        // The page's texts: one JSON object the controller can read (escaped once, never twice)
        $texts = json_decode((string) $director->attr('data-online-broadcast-texts-value'), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($texts);
        self::assertSame('Broadcast on air', $texts['on_air_badge'] ?? null);
        self::assertSame(['host', 'live', 'presentation', 'results', 'break'], $crawler->filter('[data-online-stage-scene]')->each(static fn ($button): string => (string) $button->attr('data-online-stage-scene')));
        self::assertSame('online-broadcast#scene', $crawler->filter('[data-online-stage-scene="live"]')->attr('data-action'));
        self::assertSame(BroadcastOverlays::NAMES, $crawler->filter('[data-overlay-name]')->each(static fn ($input): string => (string) $input->attr('data-overlay-name')));
        self::assertSame('Put the broadcast on air', trim($crawler->filter('[data-online-broadcast-target="goLive"]')->text()));

        $browser->request('GET', self::BASE . '/state?day=' . self::DAY);
        self::assertResponseIsSuccessful();
        $state = $this->json($browser);
        self::assertSame([self::DAY, 0, true, 'host', false], [$state['day'] ?? null, $state['version'] ?? null, $state['enabled'] ?? null, $state['scene'] ?? null, $state['live'] ?? null]);
        self::assertSame(BroadcastOverlays::DEFAULTS, $state['overlays'] ?? null);
        self::assertSame('host', $state['suggested'] ?? null);

        // Join / Leave are the Stage's
        $this->post($browser, ['act' => 'join', 'day' => self::DAY, 'version' => 0]);
        self::assertResponseStatusCodeSame(422);

        // On air, then a scene: the broadcast row's own number, never the Stage's
        $this->post($browser, ['act' => 'go_live', 'day' => self::DAY, 'version' => 0]);
        self::assertResponseIsSuccessful();
        self::assertSame(1, $this->json($browser)['version'] ?? null);
        $this->post($browser, ['act' => 'scene', 'day' => self::DAY, 'version' => 1, 'scene' => 'results']);
        self::assertResponseIsSuccessful();
        $state = $this->json($browser);
        self::assertSame([2, 'results'], [$state['version'] ?? null, $state['scene'] ?? null]);
        self::assertArrayHasKey('board', (array) ($state['results'] ?? null));
        self::assertSame(['broadcast' => 1], $this->connection($browser)->fetchAllKeyValue('SELECT kind, COUNT(*) FROM online_stage GROUP BY kind'));

        // A click made on an older state: refused with the broadcast as it is now
        $this->post($browser, ['act' => 'scene', 'day' => self::DAY, 'version' => 1, 'scene' => 'break']);
        self::assertResponseStatusCodeSame(409);
        self::assertSame(['outdated', 2], [$this->json($browser)['error'] ?? null, $this->json($browser)['version'] ?? null]);

        // An overlay: a switch of its own, no number; an unknown one is no act
        $this->post($browser, ['act' => 'overlay', 'day' => self::DAY, 'name' => 'clock', 'on' => true]);
        self::assertResponseIsSuccessful();
        $state = $this->json($browser);
        self::assertTrue(self::at($state, 'overlays', 'clock'));
        // A director's click signals the other hosts' pages only - never `online.stage` to every phone of the event
        self::assertSame(
            [[StageSignal::hostsTopic(self::COMPETITION)], '{"type":"stage.signal"}'],
            [array_merge(...array_map(static fn (Update $update): array => $update->getTopics(), self::hub()->getPublishedUpdates())), implode('', array_map(static fn (Update $update): string => $update->getData(), self::hub()->getPublishedUpdates()))],
        );
        self::assertSame(BroadcastOverlays::NAMES, array_keys((array) self::at($state, 'stage', 'overlays')), 'the program reads the overlays alone');
        // The clock overlay's round: the round now, before its start
        self::assertSame('waiting', self::at($state, 'clock', 'clock', 'status'));
        $this->post($browser, ['act' => 'overlay', 'day' => self::DAY, 'name' => 'ticker', 'on' => true]);
        self::assertResponseStatusCodeSame(422);
    }

    public function testTheLiveWallHasThePuzzleCamerasOfTheRoundRunning(): void
    {
        $browser = self::createClient();
        $this->connection($browser)->executeStatement(
            "UPDATE competition_round SET starts_at = '2026-10-14 11:50:00', stopwatch_status = 'running', stopwatch_started_at = '2026-10-14 11:50:00', stopwatch_stopped_at = NULL WHERE id = :id",
            ['id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO],
        );
        $this->connection($browser)->executeStatement(
            "UPDATE online_round SET video_enabled = true, participants_see_each_other = true WHERE round_id = :id",
            ['id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO],
        );
        self::getContainer()->get(OnlineBoard::class)->forget(OnlineRoundsFixture::ROUND_ONLINE_SOLO);
        self::getContainer()->get(OnlinePeopleDirectory::class)->forget(self::COMPETITION);
        $this->broadcastOn($browser);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        $browser->request('GET', self::BASE . '/state?day=' . self::DAY);
        self::assertSame('live', self::at($this->json($browser), 'suggested'), 'while a round runs');
        self::assertSame([], self::at($this->json($browser), 'wall'), 'not Live: no wall');

        $this->post($browser, ['act' => 'scene', 'day' => self::DAY, 'version' => 0, 'scene' => 'live']);
        self::assertResponseIsSuccessful();
        $wall = (array) self::at($this->json($browser), 'wall');
        self::assertNotSame([], $wall, 'the puzzle cameras of the round running');
        foreach ($wall as $one) {
            // Ids only: the page's people answer names them
            self::assertSame(['kind', 'id'], array_keys((array) $one));
            self::assertSame('participant', self::at($one, 'kind'));
        }
    }

    /**
     * Past the time limit, inside the extra time, people still puzzle (extra-time.md): the director is offered Live, not
     * Results, and the clock overlay's round carries the extra time's end
     */
    public function testTheExtraTimeIsStillLive(): void
    {
        $browser = self::createClient();
        // The test clock stands at 12:00: the 60 minutes ended at 11:55, ten more run until 12:05
        $this->connection($browser)->executeStatement(
            "UPDATE competition_round SET starts_at = '2026-10-14 10:55:00', stopwatch_status = 'running', stopwatch_started_at = '2026-10-14 10:55:00', stopwatch_stopped_at = NULL, minutes_limit = 60 WHERE id = :id",
            ['id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO],
        );
        $this->connection($browser)->executeStatement('UPDATE online_round SET extra_minutes = 10 WHERE round_id = :id', ['id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO]);
        self::getContainer()->get(OnlineBoard::class)->forget(OnlineRoundsFixture::ROUND_ONLINE_SOLO);
        $this->broadcastOn($browser);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        $browser->request('GET', self::BASE . '/state?day=' . self::DAY);
        self::assertResponseIsSuccessful();
        $state = $this->json($browser);
        self::assertSame('live', self::at($state, 'suggested'), 'in the extra time');
        self::assertSame('ended', self::at($state, 'clock', 'clock', 'status'), 'the limit has passed');
        self::assertIsInt(self::at($state, 'clock', 'clock', 'extraEndsAtMs'), 'the overlay counts on until the extra time\'s end');

        // Without the extra time the same moment is over: Results
        $this->connection($browser)->executeStatement('UPDATE online_round SET extra_minutes = NULL WHERE round_id = :id', ['id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO]);
        $browser->request('GET', self::BASE . '/state?day=' . self::DAY);
        self::assertSame('results', self::at($this->json($browser), 'suggested'));
    }

    public function testAHiddenHostsSharedScreenStillShows(): void
    {
        $browser = self::createClient();
        $this->roundInAnHour($browser);
        $this->broadcastOn($browser);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        // The director is a host of the Stage, hidden from the broadcast, and shares a screen from the director page
        $this->postTo($browser, self::STAGE . '/act', ['act' => 'join', 'day' => self::DAY, 'version' => 0]);
        $this->post($browser, ['act' => 'hide', 'day' => self::DAY, 'kind' => 'host', 'id' => PlayerFixture::PLAYER_ADMIN]);
        self::assertResponseIsSuccessful();
        $this->postTo($browser, self::STAGE . '/act', ['act' => 'beat', 'day' => self::DAY, 'camera' => false, 'microphone' => false, 'screen' => true, 'device' => 'director']);
        self::assertResponseIsSuccessful();
        // Every click carries the number the last answer gave (an overlay or a hide moves it too)
        foreach ([['act' => 'go_live'], ['act' => 'scene', 'scene' => 'presentation'], ['act' => 'share']] as $act) {
            $browser->request('GET', self::BASE . '/state?day=' . self::DAY);
            $this->post($browser, [...$act, 'day' => self::DAY, 'version' => self::at($this->json($browser), 'version')]);
            self::assertResponseIsSuccessful((string) $act['act']);
        }
        $state = $this->json($browser);

        self::assertSame('presentation', self::at($state, 'stage', 'scene'));
        self::assertSame('host', self::at($state, 'stage', 'screen', 'kind'), 'the screen is on the program');
        self::assertSame([], (array) self::at($state, 'stage', 'cameras'), 'the hidden host\'s camera is not');
    }

    public function testHideFromTheBroadcastKeepsTheHostOnTheStage(): void
    {
        $browser = self::createClient();
        $this->roundInAnHour($browser);
        $this->broadcastOn($browser);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        // The host joins the Stage with the camera on and puts the broadcast on air
        $this->postTo($browser, self::STAGE . '/act', ['act' => 'join', 'day' => self::DAY, 'version' => 0]);
        self::assertResponseIsSuccessful();
        $this->postTo($browser, self::STAGE . '/act', ['act' => 'beat', 'day' => self::DAY, 'camera' => true, 'microphone' => true, 'screen' => false]);
        self::assertResponseIsSuccessful();
        $this->post($browser, ['act' => 'go_live', 'day' => self::DAY, 'version' => 0]);
        self::assertResponseIsSuccessful();
        $state = $this->json($browser);
        self::assertSame([['host', PlayerFixture::PLAYER_ADMIN, false]], array_map(static fn (mixed $one): array => [self::at($one, 'kind'), self::at($one, 'id'), self::at($one, 'hidden')], (array) self::at($state, 'lineUp')));
        $cameras = (array) self::at($state, 'stage', 'cameras');
        self::assertCount(1, $cameras, 'the Stage\'s host is on the broadcast');

        // Hidden: off the broadcast, still on the Stage - and the program's answer never names whom
        $this->post($browser, ['act' => 'hide', 'day' => self::DAY, 'kind' => 'host', 'id' => PlayerFixture::PLAYER_ADMIN]);
        self::assertResponseIsSuccessful();
        $state = $this->json($browser);
        self::assertTrue(self::at($state, 'lineUp', 0, 'hidden'));
        self::assertSame([], (array) self::at($state, 'stage', 'cameras'));
        self::assertNull(self::at($state, 'stage', 'speaker'));
        self::assertStringNotContainsString(PlayerFixture::PLAYER_ADMIN, (string) json_encode($state['stage'] ?? null, JSON_THROW_ON_ERROR));
        $browser->request('GET', self::STAGE . '/state?day=' . self::DAY);
        self::assertCount(1, (array) self::at($this->json($browser), 'stage', 'cameras'), 'the Stage keeps the host');

        // Shown again
        $this->post($browser, ['act' => 'show', 'day' => self::DAY, 'kind' => 'host', 'id' => PlayerFixture::PLAYER_ADMIN]);
        self::assertResponseIsSuccessful();
        self::assertCount(1, (array) self::at($this->json($browser), 'stage', 'cameras'));

        // Only a host or a guest of the Stage
        $this->post($browser, ['act' => 'hide', 'day' => self::DAY, 'kind' => 'camera', 'id' => 'x']);
        self::assertResponseStatusCodeSame(422);
    }

    private function broadcastOn(KernelBrowser $browser): void
    {
        $browser->getContainer()->get(MessageBusInterface::class)->dispatch(new ChangeOnlineStageSettings(self::COMPETITION, PlayerFixture::PLAYER_ADMIN, StageSwitch::Broadcast, true));
    }

    private function roundInAnHour(KernelBrowser $browser): void
    {
        $this->connection($browser)->executeStatement(
            "UPDATE competition_round SET starts_at = '2026-10-14 13:00:00', stopwatch_status = NULL, stopwatch_started_at = NULL, stopwatch_stopped_at = NULL WHERE id = :id",
            ['id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO],
        );
        self::getContainer()->get(OnlineBoard::class)->forget(OnlineRoundsFixture::ROUND_ONLINE_SOLO);
        self::getContainer()->get(OnlinePeopleDirectory::class)->forget(self::COMPETITION);
    }

    /**
     * @param array<string, mixed> $body
     */
    private function post(KernelBrowser $browser, array $body): void
    {
        $this->postTo($browser, self::BASE . '/act', $body);
    }

    /**
     * @param array<string, mixed> $body
     */
    private function postTo(KernelBrowser $browser, string $url, array $body): void
    {
        $browser->request('POST', $url, server: [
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

    private static function hub(): NullMercureHub
    {
        $hub = self::getContainer()->get(NullMercureHub::class); // @phpstan-ignore symfonyContainer.serviceNotFound
        assert($hub instanceof NullMercureHub);

        return $hub;
    }

    /** A value deep in an answer, null where the path ends */
    private static function at(mixed $value, string|int ...$path): mixed
    {
        foreach ($path as $key) {
            if (!is_array($value) || !array_key_exists($key, $value)) {
                return null;
            }

            $value = $value[$key];
        }

        return $value;
    }

    private function connection(KernelBrowser $browser): Connection
    {
        return $browser->getContainer()->get(Connection::class);
    }
}
