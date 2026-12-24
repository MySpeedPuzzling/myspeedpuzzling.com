<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\OnlineBroadcast;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\ChangeOnlineStageSettings;
use SpeedPuzzling\Web\Services\LiveVideo\LiveVideoKeys;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineBoard;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlinePeopleDirectory;
use SpeedPuzzling\Web\Services\Stage\OnlineStageView;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\LiveVideoTesting;
use SpeedPuzzling\Web\Tests\OnlineStage\OnlineStageScene;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestDouble\RealtimeKitHttpMock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\BroadcastLinkToken;
use SpeedPuzzling\Web\Value\RoundClock;
use SpeedPuzzling\Web\Value\StageSwitch;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The Broadcast's program page for OBS and its link (venue-parts.md §3 "As built: B"): the link is the access right and
 * shown once; a new link or "Broadcast" off stops the old one at once (its pages 404, its participant leaves the hall);
 * the state is a public form (no link, no player, nothing hidden), plays exact voices only, and its Live wall shows only
 * whose camera may be broadcast.
 */
final class OnlineProgramEndpointsTest extends WebTestCase
{
    use LiveVideoTesting;

    private const string COMPETITION = OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP;
    private const string BASE = '/en/online-competitions/' . self::COMPETITION . '/broadcast';
    private const string STAGE = '/en/online-competitions/' . self::COMPETITION . '/stage';
    private const string DAY = 'hall:' . self::COMPETITION . ':2026-10-14';

    protected function setUp(): void
    {
        self::resetLiveVideoDoubles();
    }

    protected function tearDown(): void
    {
        $this->restoreLiveVideo();

        parent::tearDown();
    }

    public function testTheLinkIsShownOnceAndANewOneStopsTheOld(): void
    {
        $browser = self::createClient();
        $this->roundInAnHour($browser);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);

        // Off: no link
        $this->postTo($browser, self::BASE . '/program-link', ['lang' => 'cs']);
        self::assertResponseStatusCodeSame(409);
        self::assertSame('broadcast_off', $this->json($browser)['error'] ?? null);

        $this->broadcastOn($browser);
        $first = $this->newLink($browser);
        self::assertStringContainsString('no-store', (string) $browser->getResponse()->headers->get('Cache-Control'));
        self::assertMatchesRegularExpression('~^http://localhost/program/[A-Za-z0-9_-]{43}\?lang=cs$~', $first);
        $token = self::tokenOf($first);

        // The page: standalone, never cached or indexed, the Referer stays on our site, nothing of the link in its data
        $crawler = $browser->request('GET', '/program/' . $token . '?lang=cs');
        self::assertResponseIsSuccessful();
        foreach (['Cache-Control' => 'private', 'X-Robots-Tag' => 'noindex, nofollow', 'Referrer-Policy' => 'same-origin'] as $header => $value) {
            self::assertStringContainsString($value, (string) $browser->getResponse()->headers->get($header), $header);
        }
        self::assertSame('cs', $crawler->filter('html')->attr('lang'));
        $words = json_decode((string) $crawler->filter('#msp-program')->attr('data-texts'), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($words);
        self::assertSame('Hned jsme zpátky', $words['break'] ?? null, 'the picture\'s words in the link\'s language');
        self::assertCount(1, $crawler->filter('#msp-program [data-program-picture]'));
        self::assertCount(0, $crawler->filter('.navbar, footer, script[src*="googletagmanager"]'), 'nothing of the site');
        self::assertSame([], $browser->getResponse()->headers->getCookies(), 'no session, no cookie');

        // The state: a public form, never the link
        $browser->request('GET', '/program/' . $token . '/state?page=obs-page-1');
        self::assertResponseIsSuccessful();
        $raw = (string) $browser->getResponse()->getContent();
        self::assertStringNotContainsString($token, $raw);
        self::assertStringNotContainsString('_guestPlayers', $raw);
        self::assertStringNotContainsString(PlayerFixture::PLAYER_ADMIN, $raw);
        $state = $this->json($browser);
        self::assertSame(['serverNowMs', 'day', 'stage', 'live', 'voices', 'overlays', 'results', 'wall', 'clock', 'offAir', 'seats'], array_keys($state));
        self::assertSame([], $state['voices']);

        // The director sees the page connected, never the link
        $browser->request('GET', self::BASE . '/state?day=' . self::DAY);
        $director = $this->json($browser);
        self::assertSame(['hasLink' => true, 'connected' => 1], array_intersect_key((array) ($director['program'] ?? []), ['hasLink' => 1, 'connected' => 1]));
        self::assertStringNotContainsString($token, (string) $browser->getResponse()->getContent());

        // Its key: a hidden viewer in the hall, one participant per link - recorded, so a new link can take it out
        $browser->request('POST', '/program/' . $token . '/key');
        self::assertResponseIsSuccessful();
        $key = $this->json($browser);
        self::assertSame(self::DAY, $key['room'] ?? null);
        self::assertSame([], $key['voices'] ?? null);
        $identity = $key['identity'] ?? null;
        self::assertIsString($identity);
        self::assertSame(LiveVideoKeys::programIdentity((string) BroadcastLinkToken::hashOfRequested($token)), $identity);
        self::assertSame(1, $this->connection($browser)->fetchOne('SELECT COUNT(*) FROM live_video_member WHERE custom_participant_id = :id', ['id' => $identity]));

        // A new link: the old one 404s everywhere and its participant is deleted at RealtimeKit
        RealtimeKitHttpMock::reset();
        $second = $this->newLink($browser);
        self::assertNotSame($first, $second);
        foreach (['', '/state', '/people'] as $path) {
            $browser->request('GET', '/program/' . $token . $path);
            self::assertResponseStatusCodeSame(404, 'old link' . $path);
        }
        self::assertStringContainsString('private', (string) $browser->getResponse()->headers->get('Cache-Control'));
        self::assertNotSame([], array_filter(RealtimeKitHttpMock::requests(), static fn (array $request): bool => $request['method'] === 'DELETE'), 'the old link\'s participant leaves the hall');
        $browser->request('GET', '/program/' . self::tokenOf($second) . '/state');
        self::assertResponseIsSuccessful();

        // Not a link at all, or a made-up one: the same 404
        foreach (['short', str_repeat('A', 43)] as $wrong) {
            $browser->request('GET', '/program/' . $wrong . '/state');
            self::assertResponseStatusCodeSame(404, $wrong);
        }

        // A draft again: nothing of it on a program
        $this->connection($browser)->executeStatement('UPDATE competition SET is_draft = true WHERE id = :id', ['id' => self::COMPETITION]);
        $browser->getContainer()->get(EntityManagerInterface::class)->clear();
        $browser->request('GET', '/program/' . self::tokenOf($second) . '/state');
        self::assertResponseStatusCodeSame(404, 'a draft');
        $this->connection($browser)->executeStatement('UPDATE competition SET is_draft = false WHERE id = :id', ['id' => self::COMPETITION]);
        $browser->getContainer()->get(EntityManagerInterface::class)->clear();

        // "Broadcast" off on the Online timing card: the link is gone, its participant leaves the hall
        $browser->request('POST', '/program/' . self::tokenOf($second) . '/key');
        self::assertResponseIsSuccessful();
        RealtimeKitHttpMock::reset();
        $browser->request('POST', self::STAGE . '/settings', ['_token' => 'csrf-token', 'switch' => 'broadcast', 'on' => '0']);
        self::assertResponseStatusCodeSame(303);
        $browser->request('GET', '/program/' . self::tokenOf($second) . '/state');
        self::assertResponseStatusCodeSame(404);
        self::assertNotSame([], array_filter(RealtimeKitHttpMock::requests(), static fn (array $request): bool => $request['method'] === 'DELETE'), 'Broadcast off takes the link\'s participant out of the hall');
    }

    public function testAProgramPlaysOnlyTheHostsOnAirNotHidden(): void
    {
        $browser = self::createClient();
        $this->roundInAnHour($browser);
        $this->broadcastOn($browser);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $this->connection($browser)->insert('live_video_host', [
            'id' => Uuid::uuid7()->toString(),
            'public_id' => 'abcdef0123456789',
            'created_at' => TestClock::now()->format('Y-m-d H:i:s'),
            'competition_id' => self::COMPETITION,
            'player_id' => PlayerFixture::PLAYER_ADMIN,
        ]);
        $token = self::tokenOf($this->newLink($browser));

        // On the Stage with a microphone, the broadcast off air: nobody heard
        $this->postTo($browser, self::STAGE . '/act', ['act' => 'join', 'day' => self::DAY, 'version' => 0]);
        $this->postTo($browser, self::STAGE . '/act', ['act' => 'beat', 'day' => self::DAY, 'camera' => true, 'microphone' => true, 'screen' => false]);
        self::assertSame([], $this->programState($browser, $token)['voices']);

        // On air: exactly the host's id in the hall
        $this->postTo($browser, self::BASE . '/act', ['act' => 'go_live', 'day' => self::DAY, 'version' => 0]);
        self::assertResponseIsSuccessful();
        $onAir = $this->programState($browser, $token);
        self::assertSame(['h:abcdef0123456789'], $onAir['voices']);

        // Hidden from the broadcast: not heard on the program (still on the Stage)
        $this->postTo($browser, self::BASE . '/act', ['act' => 'hide', 'day' => self::DAY, 'kind' => 'host', 'id' => PlayerFixture::PLAYER_ADMIN]);
        self::assertResponseIsSuccessful();
        $state = $this->programState($browser, $token);
        self::assertSame([], $state['voices']);
        self::assertStringNotContainsString('abcdef0123456789', (string) json_encode($state, JSON_THROW_ON_ERROR));
    }

    /**
     * Off air the program shows one calm frame (design §4.2): no scene, slide, results, wall, voice or camera the director
     * left on - only what the frame needs, the event's name and logo; on air the director's scene again
     */
    public function testOffAirTheProgramShowsOnlyTheNeutralFrame(): void
    {
        $browser = self::createClient();
        $this->roundInAnHour($browser);
        $this->broadcastOn($browser);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $token = self::tokenOf($this->newLink($browser));
        // (a broadcast another test put on air is not this one's - the day's shared answer forgotten)
        self::getContainer()->get(OnlineStageView::class)->forget(self::DAY);

        // Before the director's first click
        $before = $this->programState($browser, $token);
        self::assertFalse($before['live']);
        self::assertNull($before['stage']);
        self::assertSame(['name' => 'Online Test Cup', 'logo' => null], $before['offAir']);

        // The Results scene chosen off air: still only the frame
        $this->postTo($browser, self::BASE . '/act', ['act' => 'scene', 'day' => self::DAY, 'version' => 0, 'scene' => 'results']);
        self::assertResponseIsSuccessful();
        $version = $this->json($browser)['version'] ?? null;
        self::assertIsInt($version);
        $offAir = $this->programState($browser, $token);
        self::assertNull($offAir['stage']);
        self::assertNull($offAir['results']);
        self::assertSame([], $offAir['wall']);
        self::assertSame([], $offAir['voices']);
        self::assertArrayHasKey('offAir', $offAir);
        $browser->request('GET', '/program/' . $token . '/people');
        self::assertResponseIsSuccessful();
        $people = json_decode((string) $browser->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($people);
        self::assertSame([], $people['people'] ?? null, 'off air the program names nobody');

        // On air: the director's scene, no frame
        $this->postTo($browser, self::BASE . '/act', ['act' => 'go_live', 'day' => self::DAY, 'version' => $version]);
        self::assertResponseIsSuccessful();
        $onAir = $this->programState($browser, $token);
        self::assertTrue($onAir['live']);
        self::assertIsArray($onAir['stage']);
        self::assertSame('results', $onAir['stage']['scene']);
        self::assertArrayNotHasKey('offAir', $onAir);
    }

    /**
     * A guest standing on the Stage is heard and named on the program while the broadcast is on air - by the video id
     * only (no participant id in the picture's answer); hidden from the broadcast, neither heard nor named
     */
    public function testAGuestOnTheStageIsHeardAndNamedUntilHidden(): void
    {
        $browser = self::createClient();
        OnlineStageScene::seed(self::getContainer(), PlayerFixture::PLAYER_ADMIN);
        OnlineStageScene::standGuest(self::getContainer(), PlayerFixture::PLAYER_ADMIN, PlayerFixture::PLAYER_REGULAR);
        $this->broadcastOn($browser);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $token = self::tokenOf($this->newLink($browser));
        $this->postTo($browser, self::BASE . '/act', ['act' => 'go_live', 'day' => self::DAY, 'version' => 0]);
        self::assertResponseIsSuccessful();
        $browser->getCookieJar()->clear();

        $state = $this->programState($browser, $token);
        self::assertContains(OnlineStageScene::GUEST_VIDEO, (array) $state['voices'], 'the guest is heard');
        self::assertStringNotContainsString(OnlineStageScene::GUEST, (string) json_encode($state, JSON_THROW_ON_ERROR), 'by the video id only');
        $browser->request('GET', '/program/' . $token . '/people');
        $people = (string) $browser->getResponse()->getContent();
        self::assertStringContainsString('Nora Notoken', $people, 'the guest is named');
        self::assertStringContainsString(OnlineStageScene::GUEST_VIDEO, $people);

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $this->postTo($browser, self::BASE . '/act', ['act' => 'hide', 'day' => self::DAY, 'kind' => 'participant', 'id' => OnlineStageScene::GUEST]);
        self::assertResponseIsSuccessful();
        $browser->getCookieJar()->clear();
        self::assertNotContains(OnlineStageScene::GUEST_VIDEO, (array) $this->programState($browser, $token)['voices'], 'hidden: not heard');
        $browser->request('GET', '/program/' . $token . '/people');
        self::assertStringNotContainsString('Nora Notoken', (string) $browser->getResponse()->getContent(), 'hidden: not named');
    }

    /**
     * Only who agreed to the broadcast: the round's consent given with the broadcast line on the card, after the switch,
     * no withdrawn media consent, no ban - else the camera stays off the program (the director's preview shows it)
     */
    public function testTheLiveWallShowsOnlyWhoseCameraMayBeBroadcast(): void
    {
        $browser = self::createClient();
        $this->connection($browser)->executeStatement(
            "UPDATE competition_round SET starts_at = '2026-10-14 11:50:00', stopwatch_status = 'running', stopwatch_started_at = '2026-10-14 11:50:00', stopwatch_stopped_at = NULL WHERE id = :id",
            ['id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO],
        );
        $this->connection($browser)->executeStatement(
            'UPDATE online_round SET video_enabled = true, participants_see_each_other = true WHERE round_id = :id',
            ['id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO],
        );
        self::getContainer()->get(OnlineBoard::class)->forget(OnlineRoundsFixture::ROUND_ONLINE_SOLO);
        self::getContainer()->get(OnlinePeopleDirectory::class)->forget(self::COMPETITION);
        $this->broadcastOn($browser);
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $token = self::tokenOf($this->newLink($browser));
        $this->postTo($browser, self::BASE . '/act', ['act' => 'scene', 'day' => self::DAY, 'version' => 0, 'scene' => 'live']);
        self::assertResponseIsSuccessful();
        self::assertContains(OnlineRoundsFixture::PARTICIPANT_CONNECTED, array_column((array) ($this->json($browser)['wall'] ?? []), 'id'), 'the director\'s preview shows the camera');
        // On air - off air the program shows only its neutral frame
        $this->postTo($browser, self::BASE . '/act', ['act' => 'go_live', 'day' => self::DAY, 'version' => $this->json($browser)['version'] ?? 0]);
        self::assertResponseIsSuccessful();

        // The fixture's consent came before the switch and without the broadcast line: not on the program
        self::assertSame([], $this->programState($browser, $token)['wall']);

        // Given with the broadcast line after the switch: on the program, and named by its people
        $nowMs = RoundClock::milliseconds(TestClock::now());
        $eventId = $this->consent($browser, $nowMs + 1_000);
        self::assertSame([['kind' => 'participant', 'id' => OnlineRoundsFixture::PARTICIPANT_CONNECTED]], $this->programState($browser, $token)['wall']);
        $browser->request('GET', '/program/' . $token . '/people');
        self::assertResponseIsSuccessful();
        $people = (array) ($this->json($browser)['people'] ?? []);
        self::assertSame([OnlineRoundsFixture::PARTICIPANT_CONNECTED], array_column($people, 'id'), 'only whom the program shows');
        $person = $people[0] ?? null;
        self::assertIsArray($person);
        self::assertFalse($person['card'] ?? null);
        self::assertFalse($person['following'] ?? null);

        // A withdrawn media consent
        $this->connection($browser)->executeStatement('UPDATE competition_participant SET online_media_consent_withdrawn_at = ' . TestClock::SQL_NOW . ' WHERE id = :id', ['id' => OnlineRoundsFixture::PARTICIPANT_CONNECTED]);
        self::assertSame([], $this->programState($browser, $token)['wall'], 'withdrawn');
        $this->connection($browser)->executeStatement('UPDATE competition_participant SET online_media_consent_withdrawn_at = NULL WHERE id = :id', ['id' => OnlineRoundsFixture::PARTICIPANT_CONNECTED]);

        // A ban (also the lounge's take out)
        $banId = Uuid::uuid7()->toString();
        $this->connection($browser)->insert('live_video_ban', [
            'id' => $banId,
            'banned_at' => TestClock::now()->format('Y-m-d H:i:s'),
            'competition_id' => self::COMPETITION,
            'participant_id' => OnlineRoundsFixture::PARTICIPANT_CONNECTED,
        ]);
        self::assertSame([], $this->programState($browser, $token)['wall'], 'banned');
        $this->connection($browser)->delete('live_video_ban', ['id' => $banId]);

        // Stamped before the switch on the phone (queued offline) though received after it
        $this->connection($browser)->executeStatement('UPDATE online_entry_event SET client_ms = :ms WHERE id = :id', ['ms' => $nowMs - 60_000, 'id' => $eventId]);
        self::assertSame([], $this->programState($browser, $token)['wall'], 'before the switch');
    }

    private function consent(KernelBrowser $browser, int $atMs): string
    {
        $id = Uuid::uuid7()->toString();
        $this->connection($browser)->insert('online_entry_event', [
            'id' => $id,
            'online_entry_id' => OnlineRoundsFixture::ONLINE_ENTRY_CONNECTED,
            'device_id' => 'device-broadcast-test',
            'type' => 'consent.given',
            'client_ms' => $atMs,
            'received_at_ms' => $atMs + 100,
            'payload' => '{"broadcast": true}',
        ]);

        return $id;
    }

    /**
     * @return array<string, mixed>
     */
    private function programState(KernelBrowser $browser, string $token): array
    {
        $browser->request('GET', '/program/' . $token . '/state');
        self::assertResponseIsSuccessful();

        return $this->json($browser);
    }

    private function newLink(KernelBrowser $browser): string
    {
        $this->postTo($browser, self::BASE . '/program-link', ['lang' => 'cs']);
        self::assertResponseIsSuccessful();
        $url = $this->json($browser)['programUrl'] ?? null;
        self::assertIsString($url);

        return $url;
    }

    private static function tokenOf(string $url): string
    {
        return (string) preg_replace('~^.*/program/([A-Za-z0-9_-]{43}).*$~', '$1', $url);
    }

    /** The Online Test Cup is a draft: nothing of a draft leaves its hosts' pages, the program 404s until it is published */
    private function broadcastOn(KernelBrowser $browser): void
    {
        $this->connection($browser)->executeStatement('UPDATE competition SET is_draft = false WHERE id = :id', ['id' => self::COMPETITION]);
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

    private function connection(KernelBrowser $browser): Connection
    {
        return $browser->getContainer()->get(Connection::class);
    }
}
