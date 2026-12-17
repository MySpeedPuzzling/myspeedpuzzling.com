<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\LiveVideo;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\StudioInvite;
use SpeedPuzzling\Web\Exceptions\RealtimeKitRequestFailed;
use SpeedPuzzling\Web\Message\AnswerStudioInvite;
use SpeedPuzzling\Web\Message\BanFromLiveVideo;
use SpeedPuzzling\Web\Message\InviteToStudio;
use SpeedPuzzling\Web\Message\RecordLiveVideoHost;
use SpeedPuzzling\Web\Repository\CompetitionRoundRepository;
use SpeedPuzzling\Web\Services\LiveVideo\RealtimeKitKeys;
use SpeedPuzzling\Web\Tests\Controller\Compete\CompeteApiRequests;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\LiveVideoTesting;
use SpeedPuzzling\Web\Tests\TestDouble\RealtimeKitHttpMock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\LiveKitRoomKind;
use SpeedPuzzling\Web\Value\LiveVideoKey;
use SpeedPuzzling\Web\Value\LiveVideoRole;
use SpeedPuzzling\Web\Value\LiveVideoScope;
use SpeedPuzzling\Web\Value\StudioInviteAnswer;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * The video keys with Cloudflare RealtimeKit carrying the video (LIVE_VIDEO_PROVIDER=realtimekit,
 * docs/features/online-competitions/venue.md §2.3) - RealtimeKit's REST API answers from RealtimeKitHttpMock:
 * - a participant's devices share one participant per room (made once, then a key per device), the hall of the event
 *   day, keys that always expire, `voices` naming who may be heard;
 * - hosts carry a random `h:` id, a spectator the hidden `viewer` role;
 * - nothing RealtimeKit is sent carries a player's id or a private player's name;
 * - a ban refuses every key and deletes the participant at RealtimeKit - also one made in the same moment -, and says
 *   when RealtimeKit did not delete them; a guest thanked while their key was being made never gets it;
 * - what RealtimeKit no longer knows is made anew, once, and never because a role is missing; nobody waits for a slow
 *   API; another name goes out before the next key; people the participant blocked are named in the key.
 */
final class RealtimeKitKeysTest extends WebTestCase
{
    use CompeteApiRequests;
    use LiveVideoTesting;

    private const string ROUND = OnlineRoundsFixture::ROUND_ONLINE_SOLO;
    private const string OLIVIA = OnlineRoundsFixture::PARTICIPANT_CONNECTED;
    private const string ARTHUR = OnlineRoundsFixture::PARTICIPANT_ANONYMOUS;
    private const string COMPETITION = OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP;

    private KernelBrowser $browser;

    protected function setUp(): void
    {
        self::resetLiveVideoDoubles();
        $this->useRealtimeKit();
        $this->browser = self::createClient();
        self::turnRoundVideoOn($this->connection());
    }

    protected function tearDown(): void
    {
        $this->restoreLiveVideo();

        parent::tearDown();
    }

    public function testAParticipantsDevicesShareOneParticipantOfTheHall(): void
    {
        $this->askAsParticipant(OnlineRoundsFixture::TOKEN_CONNECTED, ['deviceId' => OnlineRoundsFixture::DEVICE_CONNECTED, 'room' => 'hall', 'role' => 'camera']);

        self::assertResponseIsSuccessful();
        $answer = self::json($this->browser);
        self::assertSame(['serverNowMs', 'provider', 'token', 'identity', 'room', 'voices'], array_keys($answer));
        self::assertSame('realtimekit', $answer['provider']);
        self::assertSame('p:' . self::OLIVIA, $answer['identity']);
        self::assertIsString($answer['room']);
        self::assertMatchesRegularExpression('/^hall:' . self::COMPETITION . ':\d{4}-\d{2}-\d{2}$/', $answer['room']);
        self::assertSame(['h:*'], $answer['voices']);
        self::assertSame('key-of-participant-2', $answer['token']);

        $requests = RealtimeKitHttpMock::requests();
        self::assertCount(2, $requests);
        self::assertSame('POST', $requests[0]['method']);
        self::assertStringEndsWith('/accounts/test-account/realtime/kit/test-app/meetings', $requests[0]['url']);
        self::assertFalse($requests[0]['body']['record_on_start']);
        self::assertStringEndsWith('/meetings/meeting-1/participants', $requests[1]['url']);
        self::assertSame('puzzler', $requests[1]['body']['preset_name']);
        self::assertSame('p:' . self::OLIVIA, $requests[1]['body']['custom_participant_id']);
        self::assertSame('Olivia Online', $requests[1]['body']['name']);
        $token = $requests[1]['body']['token'];
        self::assertIsArray($token);
        self::assertIsString($token['expires_on']);
        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{3}Z$/', $token['expires_on']);

        // Her laptop: a key of the same participant, no new participant, no new meeting
        $this->askAsParticipant(OnlineRoundsFixture::TOKEN_CONNECTED, ['deviceId' => 'laptop-1', 'room' => 'hall', 'role' => 'screen']);

        self::assertResponseIsSuccessful();
        self::assertSame('p:' . self::OLIVIA, self::json($this->browser)['identity']);
        $requests = RealtimeKitHttpMock::requests();
        self::assertCount(3, $requests);
        self::assertStringEndsWith('/meetings/meeting-1/participants/participant-2/token', $requests[2]['url']);
        self::assertIsString($requests[2]['body']['expires_on']);

        // Arthur: another participant of the same meeting
        $this->connection()->executeStatement('UPDATE online_entry SET active_device_id = :device WHERE entry_id = :entry', [
            'device' => 'phone-a',
            'entry' => OnlineRoundsFixture::ENTRY_ANONYMOUS,
        ]);
        $this->askAsParticipant(OnlineRoundsFixture::TOKEN_ANONYMOUS, ['deviceId' => 'phone-a', 'room' => 'hall', 'role' => 'screen']);
        self::assertResponseIsSuccessful();
        self::assertStringEndsWith('/meetings/meeting-1/participants', RealtimeKitHttpMock::requests()[3]['url']);

        $this->assertNoPlayerIdWasSent();
    }

    public function testAPrivatePlayersNameNeverReachesRealtimeKit(): void
    {
        $this->connection()->executeStatement('UPDATE player SET is_private = true WHERE id = (SELECT player_id FROM competition_participant WHERE id = :id)', ['id' => self::OLIVIA]);

        $this->askAsParticipant(OnlineRoundsFixture::TOKEN_CONNECTED, ['deviceId' => OnlineRoundsFixture::DEVICE_CONNECTED, 'room' => 'hall']);

        self::assertResponseIsSuccessful();
        $sent = (string) json_encode(RealtimeKitHttpMock::requests());
        self::assertStringNotContainsString('Olivia', $sent);
        self::assertSame('Hidden Puzzler', RealtimeKitHttpMock::requests()[1]['body']['name']);
    }

    public function testTheStudioKeyPutsAJoinedGuestOnAirAndEverybodyThereMayBeHeard(): void
    {
        $camera = ['deviceId' => OnlineRoundsFixture::DEVICE_CONNECTED, 'room' => 'studio', 'role' => 'camera'];

        $this->askAsParticipant(OnlineRoundsFixture::TOKEN_CONNECTED, $camera);
        self::assertRefused($this->browser, 409, 'studio_not_joined');
        self::assertSame([], RealtimeKitHttpMock::requests());

        $invite = $this->bus()->dispatch(new InviteToStudio(self::COMPETITION, self::ROUND, self::OLIVIA, PlayerFixture::PLAYER_ADMIN))->last(HandledStamp::class)?->getResult();
        self::assertInstanceOf(StudioInvite::class, $invite);
        $this->bus()->dispatch(new AnswerStudioInvite($invite->id->toString(), self::OLIVIA, StudioInviteAnswer::Join));

        $this->askAsParticipant(OnlineRoundsFixture::TOKEN_CONNECTED, $camera);

        self::assertResponseIsSuccessful();
        $answer = self::json($this->browser);
        self::assertSame('studio:' . self::ROUND, $answer['room']);
        self::assertSame(['*'], $answer['voices']);
        self::assertNotNull($this->connection()->fetchOne('SELECT on_air_from FROM studio_invite WHERE id = :id', ['id' => $invite->id->toString()]), 'RealtimeKit has no webhooks: the studio key records the guest on air');

        // The host's "Thank you": the guest's participant in the studio goes at RealtimeKit - off air for good
        $this->post($this->signedIn(PlayerFixture::PLAYER_ADMIN), '/en/online-rounds/' . self::ROUND . '/studio-invites/' . $invite->id->toString() . '/end', []);
        self::assertResponseIsSuccessful();
        $last = self::lastRequest();
        self::assertSame('DELETE', $last['method']);
        self::assertStringEndsWith('/meetings/meeting-1/participants/participant-2', $last['url']);
        self::assertSame(0, self::number($this->connection()->fetchOne('SELECT COUNT(*) FROM live_video_member')));
    }

    public function testAHostCarriesARandomIdAndTheHostRole(): void
    {
        $browser = $this->signedIn(PlayerFixture::PLAYER_ADMIN);

        $this->askAsOrganiser($browser, ['room' => 'hall']);

        self::assertResponseIsSuccessful();
        $answer = $this->organiserJson($browser);
        self::assertSame(['provider', 'token', 'identity', 'room', 'voices'], array_keys($answer));
        self::assertIsString($answer['identity']);
        self::assertMatchesRegularExpression('/^h:[0-9a-f]{16}$/', $answer['identity']);
        $requests = RealtimeKitHttpMock::requests();
        self::assertSame('host', $requests[1]['body']['preset_name']);
        self::assertSame($answer['identity'], $requests[1]['body']['custom_participant_id']);

        // The same id in the studio, the next time too
        $this->askAsOrganiser($browser, ['room' => 'studio']);
        self::assertResponseIsSuccessful();
        self::assertSame($answer['identity'], $this->organiserJson($browser)['identity']);
        self::assertSame(1, self::number($browser->getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM live_video_host')));

        $this->assertNoPlayerIdWasSent();
    }

    public function testASpectatorGetsAHiddenViewerOfTheStudio(): void
    {
        $this->connection()->executeStatement('UPDATE competition SET is_draft = false WHERE id = :id', ['id' => self::COMPETITION]);

        $this->browser->request('POST', '/en/online-rounds/' . self::ROUND . '/watch/token');

        self::assertResponseIsSuccessful();
        $answer = self::json($this->browser);
        self::assertSame('realtimekit', $answer['provider']);
        self::assertIsString($answer['identity']);
        self::assertStringStartsWith('s:', $answer['identity']);
        $participant = array_values(array_filter(RealtimeKitHttpMock::requests(), static fn (array $request): bool => str_ends_with($request['url'], '/participants')));
        self::assertCount(1, $participant);
        self::assertSame('viewer', $participant[0]['body']['preset_name']);
    }

    public function testABanRefusesEveryKeyAndTakesThemOutOfEveryRoom(): void
    {
        $this->askAsParticipant(OnlineRoundsFixture::TOKEN_CONNECTED, ['deviceId' => OnlineRoundsFixture::DEVICE_CONNECTED, 'room' => 'hall']);
        self::assertResponseIsSuccessful();

        $host = $this->signedIn(PlayerFixture::PLAYER_ADMIN);
        $this->post($host, '/en/online-rounds/' . self::ROUND . '/live-video/ban', ['participantId' => self::OLIVIA, 'minutes' => 30]);

        self::assertResponseIsSuccessful();
        self::assertSame(['banned' => true, 'removed' => 1, 'failed' => 0], $this->organiserJson($host));
        $last = self::lastRequest();
        self::assertSame('DELETE', $last['method']);
        self::assertStringEndsWith('/meetings/meeting-1/participants/participant-2', $last['url']);
        self::assertSame(0, self::number($host->getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM live_video_member')));

        $this->post($host, '/en/online-rounds/' . self::ROUND . '/live-video/ban', ['participantId' => self::OLIVIA, 'minutes' => 0]);
        self::assertResponseStatusCodeSame(422);
        $this->post($host, '/en/online-rounds/' . self::ROUND . '/live-video/ban', ['participantId' => '018d0050-0000-0000-0000-000000009999']);
        self::assertResponseStatusCodeSame(404);

        $this->askAsParticipant(OnlineRoundsFixture::TOKEN_CONNECTED, ['deviceId' => OnlineRoundsFixture::DEVICE_CONNECTED, 'room' => 'hall']);
        self::assertRefused($this->browser, 403, 'video_banned');
    }

    public function testAHostLetsAParticipantBeHeardInTheHall(): void
    {
        $host = $this->signedIn(PlayerFixture::PLAYER_ADMIN);

        $this->post($host, '/en/online-rounds/' . self::ROUND . '/live-video/voices', ['participantId' => self::ARTHUR, 'allowed' => true]);
        self::assertResponseIsSuccessful();
        self::assertSame(['voices' => ['h:*', 'p:' . self::ARTHUR]], $this->organiserJson($host));

        $this->post($host, '/en/online-rounds/' . self::ROUND . '/live-video/voices', ['participantId' => self::ARTHUR, 'allowed' => true]);
        self::assertSame(['voices' => ['h:*', 'p:' . self::ARTHUR]], $this->organiserJson($host), 'allowed twice = once');

        $this->askAsParticipant(OnlineRoundsFixture::TOKEN_CONNECTED, ['deviceId' => OnlineRoundsFixture::DEVICE_CONNECTED, 'room' => 'hall']);
        self::assertSame(['h:*', 'p:' . self::ARTHUR], self::json($this->browser)['voices']);

        $this->post($host, '/en/online-rounds/' . self::ROUND . '/live-video/voices', ['participantId' => self::ARTHUR, 'allowed' => false]);
        self::assertSame(['voices' => ['h:*']], $this->organiserJson($host));

        $this->post($host, '/en/online-rounds/' . self::ROUND . '/live-video/voices', ['participantId' => self::ARTHUR, 'allowed' => 'yes']);
        self::assertResponseStatusCodeSame(422);
    }

    public function testRealtimeKitNotAnsweringIsAServiceError(): void
    {
        RealtimeKitHttpMock::queue(RealtimeKitHttpMock::answer([], 500));

        $this->askForTheHall();

        self::assertRefused($this->browser, 503, 'video_unreachable');
    }

    /**
     * Asked of the services, not over HTTP: the pause lives in an in-memory pool here, which a request empties
     */
    public function testARoomThatCouldNotBeMadeIsNotTriedAgainForAFewSeconds(): void
    {
        RealtimeKitHttpMock::queue(RealtimeKitHttpMock::answer([], 500));

        $failure = $this->refusedHallKey();
        self::assertFalse($failure->isRoutine);
        self::assertSame(500, $failure->httpStatus);

        // The next phone is refused without a call, and nothing is reported twice
        self::assertTrue($this->refusedHallKey()->isRoutine);
        self::assertCount(1, RealtimeKitHttpMock::requests());

        $this->pausesOver();
        self::assertSame('key-of-participant-2', $this->hallKey()->token);
    }

    public function testAnApiThatDoesNotAnswerIsAskedOnceForEverybody(): void
    {
        $this->hallKey();
        RealtimeKitHttpMock::queue(new MockResponse('', ['error' => 'Idle timeout reached']));

        self::assertTrue($this->refusedHallKey()->isUnreachable);
        $asked = count(RealtimeKitHttpMock::requests());

        self::assertTrue($this->refusedHallKey()->isRoutine);
        self::assertCount($asked, RealtimeKitHttpMock::requests());
    }

    public function testNobodyWaitsWhileAnotherRequestMakesTheRoom(): void
    {
        $this->askForTheHall();
        $scope = self::json($this->browser)['room'];
        self::assertIsString($scope);
        $this->connection()->executeStatement('DELETE FROM live_video_room');
        $lock = $this->browser->getContainer()->get(LockFactory::class)->createLock('live-video-room-' . $scope);
        self::assertTrue($lock->acquire());
        $asked = count(RealtimeKitHttpMock::requests());

        $this->askForTheHall();

        self::assertRefused($this->browser, 503, 'video_unreachable');
        self::assertCount($asked, RealtimeKitHttpMock::requests());
        $lock->release();

        // Busy is not a failure: the next ask goes through at once
        $this->askForTheHall();
        self::assertResponseIsSuccessful();
    }

    public function testAParticipantRealtimeKitNoLongerKnowsIsMadeAgain(): void
    {
        $this->askForTheHall();
        RealtimeKitHttpMock::queue(RealtimeKitHttpMock::notFound('Participant not found'));

        $this->askForTheHall();

        self::assertResponseIsSuccessful();
        self::assertSame('key-of-participant-3', self::json($this->browser)['token']);
        self::assertSame(['participant-3'], $this->column('SELECT provider_participant_id FROM live_video_member'));
        self::assertSame(['meeting-1'], $this->column('SELECT provider_meeting_id FROM live_video_room'));
    }

    public function testARoomRealtimeKitNoLongerKnowsIsMadeAgain(): void
    {
        $this->askForTheHall();
        // The refresh, the new participant, the question about the meeting: all 404
        RealtimeKitHttpMock::queue(RealtimeKitHttpMock::notFound(), RealtimeKitHttpMock::notFound(), RealtimeKitHttpMock::notFound());

        $this->askForTheHall();

        self::assertResponseIsSuccessful();
        self::assertSame(['meeting-3'], $this->column('SELECT provider_meeting_id FROM live_video_room'));
        self::assertSame(['participant-4'], $this->column('SELECT provider_participant_id FROM live_video_member'));
    }

    public function testAMissingRoleNeverMakesMeetings(): void
    {
        // A 404 as well (measured): the roles command was never run for this app
        RealtimeKitHttpMock::queue(RealtimeKitHttpMock::answer(['id' => 'meeting-a']), RealtimeKitHttpMock::notFound('No preset found with name puzzler'));

        $this->askForTheHall();

        self::assertRefused($this->browser, 503, 'video_unreachable');
        $requests = RealtimeKitHttpMock::requests();
        self::assertCount(3, $requests);
        self::assertSame('GET', $requests[2]['method']);
        self::assertStringEndsWith('/meetings/meeting-a', $requests[2]['url']);
        self::assertSame(['meeting-a'], $this->column('SELECT provider_meeting_id FROM live_video_room'));
    }

    public function testAnotherAppGetsRoomsOfItsOwn(): void
    {
        $this->askForTheHall();
        $this->connection()->executeStatement("UPDATE live_video_room SET provider_app_id = 'the-old-app'");

        $this->askForTheHall();

        self::assertResponseIsSuccessful();
        self::assertSame(['meeting-3'], $this->column('SELECT provider_meeting_id FROM live_video_room'));
        self::assertSame(['test-app'], $this->column('SELECT provider_app_id FROM live_video_room'));
        self::assertSame(['participant-4'], $this->column('SELECT provider_participant_id FROM live_video_member'));
    }

    public function testAPlayerWhoTurnsPrivateIsRenamedBeforeTheNextKey(): void
    {
        $this->askForTheHall();
        $this->connection()->executeStatement('UPDATE player SET is_private = true WHERE id = (SELECT player_id FROM competition_participant WHERE id = :id)', ['id' => self::OLIVIA]);

        // Not renamed = no key with the old name
        RealtimeKitHttpMock::queue(RealtimeKitHttpMock::answer([], 500));
        $this->askForTheHall();
        self::assertRefused($this->browser, 503, 'video_unreachable');

        $this->askForTheHall();
        self::assertResponseIsSuccessful();
        [$rename, $refresh] = array_slice(RealtimeKitHttpMock::requests(), -2);
        self::assertSame(['PATCH', ['name' => 'Hidden Puzzler']], [$rename['method'], $rename['body']]);
        self::assertStringEndsWith('/meetings/meeting-1/participants/participant-2', $rename['url']);
        self::assertStringEndsWith('/participants/participant-2/token', $refresh['url']);

        // Once
        $asked = count(RealtimeKitHttpMock::requests());
        $this->askForTheHall();
        self::assertCount($asked + 1, RealtimeKitHttpMock::requests());
    }

    public function testAGuestThankedWhileTheirKeyWasMadeNeverGetsIt(): void
    {
        foreach (['camera', 'screen'] as $role) {
            $this->browser->getContainer()->get(EntityManagerInterface::class)->clear();
            $invite = $this->bus()->dispatch(new InviteToStudio(self::COMPETITION, self::ROUND, self::OLIVIA, PlayerFixture::PLAYER_ADMIN))->last(HandledStamp::class)?->getResult();
            self::assertInstanceOf(StudioInvite::class, $invite);
            $this->bus()->dispatch(new AnswerStudioInvite($invite->id->toString(), self::OLIVIA, StudioInviteAnswer::Join));
            // The host's "Thank you" finds no participant to delete: it is being made right now
            RealtimeKitHttpMock::during('/participants', function () use ($invite): void {
                $this->connection()->executeStatement("UPDATE studio_invite SET status = 'ended' WHERE id = :id", ['id' => $invite->id->toString()]);
            });

            $this->askAsParticipant(OnlineRoundsFixture::TOKEN_CONNECTED, ['deviceId' => OnlineRoundsFixture::DEVICE_CONNECTED, 'room' => 'studio', 'role' => $role]);

            self::assertRefused($this->browser, 409, 'studio_not_joined');
            self::assertSame('DELETE', self::lastRequest()['method'], $role);
            self::assertSame([], $this->column('SELECT id FROM live_video_member'), $role);
        }
    }

    public function testABanOfTheSameMomentTakesTheNewParticipantOutToo(): void
    {
        RealtimeKitHttpMock::during('/participants', function (): void {
            $this->bus()->dispatch(new BanFromLiveVideo(Uuid::uuid7()->toString(), self::COMPETITION, self::OLIVIA, PlayerFixture::PLAYER_ADMIN, null));
        });

        $this->askForTheHall();

        self::assertRefused($this->browser, 403, 'video_banned');
        self::assertSame('DELETE', self::lastRequest()['method']);
        self::assertSame([], $this->column('SELECT id FROM live_video_member'));
    }

    public function testABanRealtimeKitDidNotFollowSaysSo(): void
    {
        $this->askForTheHall();
        $host = $this->signedIn(PlayerFixture::PLAYER_ADMIN);
        RealtimeKitHttpMock::queue(RealtimeKitHttpMock::answer([], 500));

        $this->post($host, '/en/online-rounds/' . self::ROUND . '/live-video/ban', ['participantId' => self::OLIVIA]);
        self::assertSame(['banned' => true, 'removed' => 0, 'failed' => 1], $this->organiserJson($host));

        // Asked again: the participant is still known and goes now
        $this->post($host, '/en/online-rounds/' . self::ROUND . '/live-video/ban', ['participantId' => self::OLIVIA]);
        self::assertSame(['banned' => true, 'removed' => 1, 'failed' => 0], $this->organiserJson($host));
    }

    public function testTheSecondFirstKeyOfAHostCarriesTheSameId(): void
    {
        $host = $this->signedIn(PlayerFixture::PLAYER_ADMIN);
        $name = 'live-video-host-' . self::COMPETITION . '-' . PlayerFixture::PLAYER_ADMIN;
        $lock = $this->browser->getContainer()->get(LockFactory::class)->createLock($name);
        self::assertTrue($lock->acquire());

        // The other request still makes the id: refused for now, never a 500
        $this->askAsOrganiser($host, ['room' => 'studio']);
        self::assertResponseStatusCodeSame(503);
        $lock->release();

        $first = $this->bus()->dispatch(new RecordLiveVideoHost(Uuid::uuid7()->toString(), self::COMPETITION, PlayerFixture::PLAYER_ADMIN, 'aaaaaaaaaaaaaaaa'))->last(HandledStamp::class)?->getResult();
        $second = $this->bus()->dispatch(new RecordLiveVideoHost(Uuid::uuid7()->toString(), self::COMPETITION, PlayerFixture::PLAYER_ADMIN, 'bbbbbbbbbbbbbbbb'))->last(HandledStamp::class)?->getResult();
        self::assertSame([$first, $first], [$first, $second]);
    }

    public function testTheKeyNamesWhomTheParticipantBlocked(): void
    {
        $viewer = $this->column('SELECT player_id FROM competition_participant WHERE id = ?', [self::OLIVIA])[0];
        $this->connection()->executeStatement('UPDATE competition_participant SET player_id = :player WHERE id = :id', ['player' => PlayerFixture::PLAYER_WITH_STRIPE, 'id' => self::ARTHUR]);
        $block = fn (string $blocker, string $blocked): int|string => $this->connection()->executeStatement(
            "INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (:id, :blocker, :blocked, '2026-01-01', 'admin')",
            ['id' => Uuid::uuid7()->toString(), 'blocker' => $blocker, 'blocked' => $blocked],
        );
        self::assertIsString($viewer);
        $this->connection()->executeStatement('DELETE FROM user_block');

        // One direction: whom Arthur blocked is nothing to Olivia's page
        $block(PlayerFixture::PLAYER_WITH_STRIPE, $viewer);
        $this->askForTheHall();
        self::assertArrayNotHasKey('hidden', self::json($this->browser));

        $block($viewer, PlayerFixture::PLAYER_WITH_STRIPE);
        $block($viewer, PlayerFixture::PLAYER_ADMIN);
        $host = $this->bus()->dispatch(new RecordLiveVideoHost(Uuid::uuid7()->toString(), self::COMPETITION, PlayerFixture::PLAYER_ADMIN, 'abcdef0123456789'))->last(HandledStamp::class)?->getResult();
        self::assertSame('abcdef0123456789', $host);

        $this->askForTheHall();
        self::assertSame(['h:abcdef0123456789', 'p:' . self::ARTHUR], self::json($this->browser)['hidden']);

        // A pair of the round: one camera shows both, so the blocked one's partner goes too
        $partner = '018d0050-0000-0000-0000-000000000203';
        $pair = Uuid::uuid7()->toString();
        $this->connection()->executeStatement('INSERT INTO competition_team (id, round_id) VALUES (?, ?)', [$pair, self::ROUND]);
        $this->connection()->executeStatement('INSERT INTO competition_participant_round (id, participant_id, round_id) VALUES (?, ?, ?)', [Uuid::uuid7()->toString(), $partner, self::ROUND]);
        $inThePair = fn (string ...$participants): int|string => $this->connection()->executeStatement(
            'UPDATE competition_participant_round SET team_id = CASE WHEN participant_id IN (:people) THEN CAST(:pair AS uuid) END WHERE round_id = :round',
            ['people' => $participants, 'pair' => $pair, 'round' => self::ROUND],
            ['people' => ArrayParameterType::STRING],
        );
        $inThePair(self::ARTHUR, $partner);
        $this->askForTheHall();
        self::assertSame(['h:abcdef0123456789', 'p:' . self::ARTHUR, 'p:' . $partner], self::json($this->browser)['hidden']);

        // Her own pair stays, whoever is in it
        $inThePair(self::ARTHUR, self::OLIVIA);
        $this->askForTheHall();
        self::assertSame(['h:abcdef0123456789'], self::json($this->browser)['hidden']);
    }

    private function askForTheHall(): void
    {
        $this->askAsParticipant(OnlineRoundsFixture::TOKEN_CONNECTED, ['deviceId' => OnlineRoundsFixture::DEVICE_CONNECTED, 'room' => 'hall']);
    }

    private function hallKey(): LiveVideoKey
    {
        $container = $this->browser->getContainer();
        $round = $container->get(CompetitionRoundRepository::class)->get(self::ROUND);

        return $container->get(RealtimeKitKeys::class)->key(
            $round,
            LiveVideoScope::of(LiveKitRoomKind::Hall, $round),
            'p:' . self::OLIVIA,
            LiveVideoRole::Puzzler,
            'Olivia Online',
            ['h:*'],
        );
    }

    private function refusedHallKey(): RealtimeKitRequestFailed
    {
        try {
            $this->hallKey();
        } catch (RealtimeKitRequestFailed $e) {
            return $e;
        }

        self::fail('No key while RealtimeKit fails');
    }

    private function pausesOver(): void
    {
        $this->browser->getContainer()->get('live_video_pause')->clear();
    }

    /**
     * @param list<string> $params
     * @return list<mixed>
     */
    private function column(string $sql, array $params = []): array
    {
        return $this->connection()->fetchFirstColumn($sql, $params);
    }

    /**
     * @return array{method: string, url: string, body: array<mixed>}
     */
    private static function lastRequest(): array
    {
        $requests = RealtimeKitHttpMock::requests();
        self::assertNotSame([], $requests);

        return $requests[count($requests) - 1];
    }

    private static function number(mixed $value): int
    {
        self::assertIsNumeric($value);

        return (int) $value;
    }

    private function assertNoPlayerIdWasSent(): void
    {
        $sent = (string) json_encode(RealtimeKitHttpMock::requests());

        foreach ([PlayerFixture::PLAYER_ADMIN, PlayerFixture::PLAYER_REGULAR] as $playerId) {
            self::assertStringNotContainsString($playerId, $sent);
        }
    }

    /**
     * @param array<string, mixed> $body
     */
    private function askAsParticipant(string $token, array $body): void
    {
        self::postJson($this->browser, self::api($token, 'video-token'), $body);
    }

    /**
     * @param array<string, mixed> $body
     */
    private function askAsOrganiser(KernelBrowser $browser, array $body): void
    {
        $this->post($browser, '/en/online-rounds/' . self::ROUND . '/video-token', $body);
    }

    private function signedIn(string $playerId): KernelBrowser
    {
        // The participant API does not look at the session - one browser serves both
        TestingLogin::asPlayer($this->browser, $playerId);

        return $this->browser;
    }

    /**
     * @param array<string, mixed> $body
     */
    private function post(KernelBrowser $browser, string $url, array $body): void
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
    private function organiserJson(KernelBrowser $browser): array
    {
        $decoded = json_decode((string) $browser->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    private function bus(): MessageBusInterface
    {
        return $this->browser->getContainer()->get(MessageBusInterface::class);
    }

    private function connection(): Connection
    {
        return $this->browser->getContainer()->get(Connection::class);
    }
}
