<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\LiveVideo;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\StudioInvite;
use SpeedPuzzling\Web\Message\AnswerStageInvite;
use SpeedPuzzling\Web\Message\AnswerStudioInvite;
use SpeedPuzzling\Web\Message\AskToStage;
use SpeedPuzzling\Web\Value\StageGuestAnswer;
use SpeedPuzzling\Web\Message\InviteToStudio;
use SpeedPuzzling\Web\Message\PruneLiveVideoPeople;
use SpeedPuzzling\Web\Message\SyncLiveVideoRoles;
use SpeedPuzzling\Web\Repository\CompetitionRoundRepository;
use SpeedPuzzling\Web\Repository\OnlineBroadcastSeatRepository;
use SpeedPuzzling\Web\Services\LiveVideo\LiveVideoKeys;
use SpeedPuzzling\Web\Value\LiveVideoScope;
use SpeedPuzzling\Web\Services\LiveVideo\RealtimeKitApi;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineAccess;
use SpeedPuzzling\Web\Services\Stage\OnlineStageView;
use SpeedPuzzling\Web\Tests\Controller\Compete\CompeteApiRequests;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\LiveVideoTesting;
use SpeedPuzzling\Web\Tests\OnlineStage\StageWatchScene;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestDouble\RealtimeKitHttpMock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\StudioInviteAnswer;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * What the privacy policy promises: Cloudflare RealtimeKit never gets a name of ours - only a random number
 * (docs/features/online-competitions/venue.md §2.7). One event day, walked through the real services with a participant
 * who has a public profile, one with a private profile, a guest without an account and a private host: no request
 * carries anybody's name, code or e-mail, nor an id of our database. Every public method of the API client has to be met
 * on the way - a new call fails here until the walk makes it.
 */
final class RealtimeKitRequestsCarryNothingOfOursTest extends WebTestCase
{
    use CompeteApiRequests;
    use LiveVideoTesting;

    private const string ROUND = OnlineRoundsFixture::ROUND_ONLINE_SOLO;
    private const string COMPETITION = OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP;
    private const string NAMED = OnlineRoundsFixture::PARTICIPANT_CONNECTED;
    private const string PRIVATE_ONE = OnlineRoundsFixture::PARTICIPANT_ANONYMOUS;
    private const string GUEST = OnlineRoundsFixture::PARTICIPANT_WITHOUT_TOKEN;
    private const string GUEST_TOKEN = 'GuestWithoutAccount234';

    /** The client's methods by the request each one sends */
    private const array CALLS = [
        'createMeeting' => '~^POST .*/meetings$~',
        'meetingExists' => '~^GET .*/meetings/[^/]+$~',
        'addParticipant' => '~^POST .*/participants$~',
        'refreshKey' => '~^POST .*/participants/[^/]+/token$~',
        'deleteParticipant' => '~^DELETE .*/participants/[^/]+$~',
        'participants' => '~^GET .*/participants\?~',
        'liveParticipantCount' => '~^GET .*/active-session$~',
        'presets' => '~^GET .*/presets(\?|$)~',
        'createPreset' => '~^POST .*/presets$~',
        'updatePreset' => '~^(PATCH|PUT) .*/presets/[^/]+$~',
    ];

    protected function setUp(): void
    {
        self::resetLiveVideoDoubles();
    }

    protected function tearDown(): void
    {
        $this->restoreLiveVideo();

        parent::tearDown();
    }

    public function testNoCallCarriesANameACodeAnEmailOrAnIdOfOurs(): void
    {
        $browser = self::createClient();
        // The kernel stays: one mock, one list of requests
        $browser->disableReboot();
        $database = self::getContainer()->get(Connection::class);
        $this->seed($database);

        // The roles, made and then changed
        $bus = self::getContainer()->get(MessageBusInterface::class);
        $bus->dispatch(new SyncLiveVideoRoles(dryRun: false));
        RealtimeKitHttpMock::queue(RealtimeKitHttpMock::answer([['id' => 'preset-a', 'name' => 'puzzler'], ['id' => 'preset-b', 'name' => 'host'], ['id' => 'preset-c', 'name' => 'viewer']]));
        $bus->dispatch(new SyncLiveVideoRoles(dryRun: false));

        // Everybody into the hall, each with a second device
        foreach ([OnlineRoundsFixture::TOKEN_CONNECTED, OnlineRoundsFixture::TOKEN_ANONYMOUS, self::GUEST_TOKEN] as $token) {
            foreach (['phone', 'laptop'] as $device) {
                self::postJson($browser, self::api($token, 'video-token'), ['deviceId' => $device . '-1', 'room' => 'hall', 'role' => 'screen']);
                self::assertResponseIsSuccessful();
            }
        }

        // The studio with each of them, a "Thank you" and a spectator
        foreach ([self::NAMED => OnlineRoundsFixture::TOKEN_CONNECTED, self::PRIVATE_ONE => OnlineRoundsFixture::TOKEN_ANONYMOUS, self::GUEST => self::GUEST_TOKEN] as $participantId => $token) {
            $invite = $bus->dispatch(new InviteToStudio(self::COMPETITION, self::ROUND, $participantId, PlayerFixture::PLAYER_ADMIN))->last(HandledStamp::class)?->getResult();
            self::assertInstanceOf(StudioInvite::class, $invite);
            $bus->dispatch(new AnswerStudioInvite($invite->id->toString(), $participantId, StudioInviteAnswer::Join));
            self::postJson($browser, self::api($token, 'video-token'), ['deviceId' => 'phone-1', 'room' => 'studio', 'role' => 'screen']);
            self::assertResponseIsSuccessful();
            self::getContainer()->get(EntityManagerInterface::class)->clear();
        }

        // A spectator of "Watch the stage" (venue-parts.md §3 "As built: S")
        StageWatchScene::allow(self::getContainer(), true);
        $browser->request('POST', '/en/online-competitions/' . self::COMPETITION . '/stage/watch/token');
        self::assertResponseIsSuccessful();

        // The host (a private profile) in both rooms, letting somebody be heard, keeping somebody out
        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        foreach (['hall', 'studio'] as $room) {
            $this->asHost($browser, 'video-token', ['room' => $room]);
        }
        $this->asHost($browser, 'studio-invites/' . $invite->id->toString() . '/end', []);
        $this->asHost($browser, 'live-video/voices', ['participantId' => self::NAMED, 'allowed' => true]);
        $this->asHost($browser, 'live-video/ban', ['participantId' => self::PRIVATE_ONE]);

        // The public stage meeting (venue-parts.md §3 "As built: A0"): a hidden watcher, a host, a guest from their link;
        // the Broadcast's program (a hidden viewer of the hall) and a commentator's seat (`k:`)
        $keys = self::getContainer()->get(LiveVideoKeys::class);
        $round = self::getContainer()->get(CompetitionRoundRepository::class)->get(self::ROUND);
        $stage = LiveVideoScope::stage($round)->value;
        $hall = LiveVideoScope::hall($round)->value;
        $watcher = $keys->stageWatcher($round);
        self::assertSame([$stage, ['*']], [$watcher->room, $watcher->voices], 'a stage watcher hears everybody on the stage');
        self::assertStringStartsWith('s:', $watcher->identity);
        $stageHost = $keys->stageHost(PlayerFixture::PLAYER_ADMIN, $round);
        self::assertSame($stage, $stageHost->room);
        self::assertStringStartsWith('h:', $stageHost->identity);
        // The key asks StageGuests again once made: a guest standing there today - the round began half an hour ago
        // (the lounge is open), they are in today's hall, asked onto the stage and joined
        $database->executeStatement("UPDATE competition_round SET starts_at = '2026-10-14 11:30:00' WHERE id = :id", ['id' => self::ROUND]);
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        self::postJson($browser, self::api(self::GUEST_TOKEN, 'video-token'), ['deviceId' => 'phone-1', 'room' => 'hall', 'role' => 'screen']);
        self::assertResponseIsSuccessful();
        $today = self::getContainer()->get(CompetitionRoundRepository::class)->get(self::ROUND);
        $todaysHall = LiveVideoScope::hall($today)->value;
        $guestVideo = $keys->identityOf($today, self::GUEST);
        self::assertNotNull($guestVideo);
        $inviteId = Uuid::uuid7()->toString();
        // Their phone got ready and beats: they can go on air (StageGuestRules `camera_not_ready`)
        self::cameraDeviceHere(self::getContainer(), self::GUEST, self::ROUND);
        $bus->dispatch(new AskToStage($inviteId, self::COMPETITION, $todaysHall, self::ROUND, self::GUEST, $guestVideo, PlayerFixture::PLAYER_ADMIN));
        $bus->dispatch(new AnswerStageInvite(self::COMPETITION, $todaysHall, $inviteId, self::GUEST, StageGuestAnswer::Join, $guestVideo, self::ROUND, self::GUEST));
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        self::getContainer()->get(OnlineStageView::class)->forget($todaysHall);
        $stageGuest = $keys->stageGuest(self::getContainer()->get(OnlineAccess::class)->forToken(self::GUEST_TOKEN));
        self::assertSame(LiveVideoScope::stage($today)->value, $stageGuest->room);
        self::assertStringStartsWith('p:', $stageGuest->identity);
        $program = $keys->program($round, ['*', 'h:abc'], str_repeat('a', 64), $round->startsAt);
        self::assertSame($hall, $program->room, 'the program watches the hall');
        self::assertNotContains('*', $program->voices, 'the program hears only whom it is told, never everybody');
        self::assertStringStartsWith('s:', $program->identity);
        self::assertSame(LiveVideoKeys::programIdentity(str_repeat('a', 64)), $program->identity, 'one id per program link, known when it is replaced');
        self::assertStringNotContainsString(str_repeat('a', 16), $program->identity, 'never the link\'s hash itself');
        $seatId = Uuid::uuid7()->toString();
        $database->executeStatement(
            "INSERT INTO online_broadcast_seat (id, competition_id, day, host_id, label, public_id, created_at) VALUES (:id, :c, '2026-10-14', :player, 'Commentator', :public, " . TestClock::SQL_NOW . ')',
            ['id' => $seatId, 'c' => self::COMPETITION, 'player' => PlayerFixture::PLAYER_ADMIN, 'public' => 'a1b2c3d4e5f60718'],
        );
        // A seat's key is refused while "Broadcast" is off (asked again once its participant exists)
        $database->executeStatement(
            'INSERT INTO online_stage_settings (id, competition_id, spectators_allowed, broadcast_enabled, stage_screen_share, broadcast_enabled_at, changed_at) VALUES (:id, :c, false, true, false, ' . TestClock::SQL_NOW . ', ' . TestClock::SQL_NOW . ')
             ON CONFLICT (competition_id) DO UPDATE SET broadcast_enabled = true, broadcast_enabled_at = ' . TestClock::SQL_NOW,
            ['id' => Uuid::uuid7()->toString(), 'c' => self::COMPETITION],
        );
        $seat = self::getContainer()->get(OnlineBroadcastSeatRepository::class)->activeOfCompetition(self::COMPETITION, $seatId);
        self::assertNotNull($seat);
        $commentator = $keys->commentator($seat, $round, ['*', 'h:abc']);
        self::assertSame($hall, $commentator->room, 'a commentator sits in the hall');
        self::assertNotContains('*', $commentator->voices, 'a commentator hears only whom it is told, as the program');
        self::assertStringStartsWith('k:', $commentator->identity);
        self::getContainer()->get(EntityManagerInterface::class)->clear();

        // RealtimeKit lost the hall: it is asked about the meeting and everything is made again
        RealtimeKitHttpMock::queue(RealtimeKitHttpMock::notFound(), RealtimeKitHttpMock::notFound(), RealtimeKitHttpMock::notFound());
        self::postJson($browser, self::api(self::GUEST_TOKEN, 'video-token'), ['deviceId' => 'phone-1', 'room' => 'hall', 'role' => 'screen']);
        self::assertResponseIsSuccessful();

        $ours = $this->everythingOfOurs($database);

        // A week after the event
        $database->executeStatement("UPDATE competition SET date_from = " . TestClock::SQL_NOW . " - INTERVAL '20 days', date_to = " . TestClock::SQL_NOW . " - INTERVAL '20 days' WHERE id = :id", ['id' => self::COMPETITION]);
        $database->executeStatement("UPDATE competition_round SET starts_at = " . TestClock::SQL_NOW . " - INTERVAL '20 days' WHERE competition_id = :id", ['id' => self::COMPETITION]);
        $database->executeStatement('UPDATE live_video_room SET created_at = ' . TestClock::SQL_NOW . " - INTERVAL '20 days'");
        $bus->dispatch(new PruneLiveVideoPeople(7));

        $sent = array_map(
            static fn (array $request): string => $request['method'] . ' ' . $request['url'] . ($request['body'] === [] ? '' : "\n" . json_encode($request['body'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)),
            RealtimeKitHttpMock::requests(),
        );

        foreach ($sent as $request) {
            $plain = mb_strtolower(rawurldecode($request));

            foreach ($ours as $what => $values) {
                foreach ($values as $value) {
                    self::assertStringNotContainsString($value, $plain, "RealtimeKit was sent {$what}.");
                }
            }
        }

        // Nobody was forgotten: every method of the client was called
        $methods = array_diff(
            array_map(static fn (\ReflectionMethod $method): string => $method->getName(), (new \ReflectionClass(RealtimeKitApi::class))->getMethods(\ReflectionMethod::IS_PUBLIC)),
            ['__construct'],
        );
        self::assertEqualsCanonicalizing(array_keys(self::CALLS), array_values($methods), 'A new call of the API client: add it to CALLS and make the walk send it.');

        $lines = array_map(static fn (string $request): string => explode("\n", $request)[0], $sent);

        foreach (self::CALLS as $method => $pattern) {
            self::assertNotSame([], preg_grep($pattern, $lines), "The walk never called {$method}().");
        }

        // And the names that did go out are the neutral ones
        $names = [];

        foreach (RealtimeKitHttpMock::requests() as $request) {
            if (str_ends_with($request['url'], '/participants') && $request['method'] === 'POST') {
                $names[] = [$request['body']['name'] ?? null, array_keys($request['body'])];
                $number = $request['body']['custom_participant_id'] ?? null;
                self::assertIsString($number);
                self::assertMatchesRegularExpression('/^[phsk]:[0-9a-f]{16}$/', $number);
            }
        }

        self::assertSame([['Guest', ['name', 'preset_name', 'custom_participant_id', 'token']]], array_values(array_unique($names, SORT_REGULAR)));
    }

    private function seed(Connection $database): void
    {
        self::turnRoundVideoOn($database);
        $database->executeStatement('UPDATE competition SET is_draft = false WHERE id = :id', ['id' => self::COMPETITION]);
        $database->executeStatement('UPDATE competition_participant SET player_id = :player, email = :email WHERE id = :id', ['player' => PlayerFixture::PLAYER_PRIVATE, 'email' => 'private.one@example.com', 'id' => self::PRIVATE_ONE]);
        $database->executeStatement('UPDATE competition_participant SET online_token = :token, email = :email WHERE id = :id', ['token' => self::GUEST_TOKEN, 'email' => 'nora.guest@example.com', 'id' => self::GUEST]);
        $database->executeStatement('UPDATE player SET is_private = true WHERE id = :id', ['id' => PlayerFixture::PLAYER_ADMIN]);
        $database->insert('competition_participant_round', ['id' => Uuid::uuid7()->toString(), 'participant_id' => self::GUEST, 'round_id' => self::ROUND]);
    }

    /**
     * @return array<string, list<string>> lower case
     */
    private function everythingOfOurs(Connection $database): array
    {
        $ours = [];

        foreach (
            [
                'a name' => 'SELECT name FROM player WHERE name IS NOT NULL UNION SELECT name FROM competition_participant WHERE competition_id = :event UNION SELECT name FROM competition WHERE id = :event',
                'a code' => 'SELECT code FROM player',
                'an e-mail' => 'SELECT email FROM competition_participant WHERE competition_id = :event AND email IS NOT NULL UNION SELECT email FROM user_account',
                'a personal link' => 'SELECT online_token FROM competition_participant WHERE online_token IS NOT NULL',
                'an id of ours' => <<<SQL
SELECT id::text FROM player UNION SELECT id::text FROM competition_participant UNION SELECT id::text FROM competition UNION SELECT id::text FROM competition_round
UNION SELECT id::text FROM competition_participant_round UNION SELECT id::text FROM studio_invite
UNION SELECT id::text FROM live_video_room UNION SELECT id::text FROM live_video_member UNION SELECT id::text FROM live_video_host UNION SELECT id::text FROM live_video_ban
UNION SELECT id::text FROM online_broadcast_seat
SQL,
            ] as $what => $sql
        ) {
            /** @var list<string> $values */
            $values = $database->fetchFirstColumn($sql, str_contains($sql, ':event') ? ['event' => self::COMPETITION] : []);
            $ours[$what] = array_values(array_unique(array_map(mb_strtolower(...), $values)));
            self::assertNotSame([], $ours[$what]);
        }

        self::assertContains('olivia online', $ours['a name']);

        return $ours;
    }

    /**
     * @param array<string, mixed> $body
     */
    private function asHost(KernelBrowser $browser, string $path, array $body): void
    {
        $browser->request('POST', '/en/online-rounds/' . self::ROUND . '/' . $path, server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_ORIGIN' => 'http://localhost',
            'HTTP_REFERER' => 'http://localhost/',
            'HTTP_X_CSRF_TOKEN' => 'csrf-token',
        ], content: json_encode($body, JSON_THROW_ON_ERROR));
        self::assertResponseIsSuccessful((string) $browser->getResponse()->getContent());
    }
}
