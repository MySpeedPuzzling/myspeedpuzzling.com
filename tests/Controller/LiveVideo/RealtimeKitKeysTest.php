<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\LiveVideo;

use DateTimeImmutable;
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
use SpeedPuzzling\Web\Tests\OnlineStage\StageWatchScene;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestDouble\InMemoryStudioInviteSignal;
use SpeedPuzzling\Web\Tests\TestDouble\RealtimeKitHttpMock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\LiveVideoRoomKind;
use SpeedPuzzling\Web\Value\LiveVideoKey;
use SpeedPuzzling\Web\Value\LiveVideoScope;
use SpeedPuzzling\Web\Value\StudioInviteAnswer;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\LockInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * The video keys of Cloudflare RealtimeKit (docs/features/online-competitions/venue.md §2.3) - RealtimeKit's REST API answers from RealtimeKitHttpMock:
 * - a participant's devices share one participant per room (made once, then a key per device), the hall of the event
 *   day, keys that always expire, `voices` naming who may be heard;
 * - hosts carry a random `h:` id, a spectator the hidden `viewer` role;
 * - a participant is a random number there, one per event day, the same in the hall and the studio, and everybody is
 *   called `Guest` (what no request may carry: RealtimeKitRequestsCarryNothingOfOursTest);
 * - a ban refuses every key and deletes the participant at RealtimeKit - also one made in the same moment -, and says
 *   when RealtimeKit did not delete them; a guest thanked while their key was being made never gets it;
 * - what RealtimeKit no longer knows is made anew, once, and never because a role is missing; nobody waits for a slow
 *   API.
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
        $number = $answer['identity'];
        self::assertIsString($number);
        self::assertMatchesRegularExpression('/^p:[0-9a-f]{16}$/', $number);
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
        self::assertSame($number, $requests[1]['body']['custom_participant_id']);
        self::assertSame('Guest', $requests[1]['body']['name']);
        $token = $requests[1]['body']['token'];
        self::assertIsArray($token);
        self::assertIsString($token['expires_on']);
        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{3}Z$/', $token['expires_on']);

        // Her laptop: a key of the same participant, no new participant, no new meeting
        $this->askAsParticipant(OnlineRoundsFixture::TOKEN_CONNECTED, ['deviceId' => 'laptop-1', 'room' => 'hall', 'role' => 'screen']);

        self::assertResponseIsSuccessful();
        self::assertSame($number, self::json($this->browser)['identity']);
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

    public function testANumberIsForOneEventDayInEveryRoomOfIt(): void
    {
        $this->askForTheHall();
        $number = self::json($this->browser)['identity'];
        $invite = $this->bus()->dispatch(new InviteToStudio(self::COMPETITION, self::ROUND, self::OLIVIA, PlayerFixture::PLAYER_ADMIN))->last(HandledStamp::class)?->getResult();
        self::assertInstanceOf(StudioInvite::class, $invite);
        $this->bus()->dispatch(new AnswerStudioInvite($invite->id->toString(), self::OLIVIA, StudioInviteAnswer::Join));

        $this->askAsParticipant(OnlineRoundsFixture::TOKEN_CONNECTED, ['deviceId' => OnlineRoundsFixture::DEVICE_CONNECTED, 'room' => 'studio']);
        self::assertResponseIsSuccessful();
        self::assertSame($number, self::json($this->browser)['identity']);

        // The round moved to the next day: another number, and the first one still belongs to her (a ban finds both)
        $this->connection()->executeStatement("UPDATE competition_round SET starts_at = starts_at + INTERVAL '1 day' WHERE id = :id", ['id' => self::ROUND]);
        $this->askForTheHall();
        self::assertResponseIsSuccessful();
        self::assertNotSame($number, self::json($this->browser)['identity']);
        self::assertSame([self::OLIVIA], $this->column('SELECT DISTINCT participant_id FROM live_video_member'));
        self::assertCount(2, $this->column('SELECT DISTINCT custom_participant_id FROM live_video_member'));
    }

    /**
     * A participant keeps the role it was made with at RealtimeKit, whatever key is asked for later (venue-parts.md §3 "As
     * built: hosts are heard in every round"): who listened in a round without Live video is another one there than who
     * films in the next round of the same day - never one key for both, in whichever order the rounds come
     */
    public function testListeningAndFilmingAreTwoParticipantsOfTheHall(): void
    {
        $identities = [];

        foreach ([false, true, false, true] as $liveVideo) {
            $this->liveVideo($liveVideo);
            $this->askForTheHall();
            self::assertResponseIsSuccessful();
            $identities[] = self::json($this->browser)['identity'];
        }

        [$listens, $films] = $identities;
        self::assertIsString($listens);
        self::assertIsString($films);
        self::assertMatchesRegularExpression('/^l:[0-9a-f]{16}$/', $listens);
        self::assertMatchesRegularExpression('/^p:[0-9a-f]{16}$/', $films);
        self::assertSame([$listens, $films, $listens, $films], $identities, 'each kept for the day');

        $made = array_values(array_filter(RealtimeKitHttpMock::requests(), static fn (array $request): bool => str_ends_with($request['url'], '/participants')));
        self::assertSame(
            [['viewer', $listens, 'Guest'], ['puzzler', $films, 'Guest']],
            array_map(static fn (array $request): array => [$request['body']['preset_name'], $request['body']['custom_participant_id'], $request['body']['name']], $made),
        );
        self::assertSame([self::OLIVIA], $this->column('SELECT DISTINCT participant_id FROM live_video_member'));
        self::assertSame(['puzzler', 'viewer'], $this->column('SELECT role FROM live_video_member ORDER BY role'));
        $this->assertNoPlayerIdWasSent();
    }

    public function testTwoFirstKeysOfOneMomentNeverGiveOnePersonTwoNumbers(): void
    {
        $day = $this->column("SELECT to_char(starts_at AT TIME ZONE 'UTC', 'YYYY-MM-DD') FROM competition_round WHERE id = ?", [self::ROUND])[0];
        self::assertIsString($day);
        $locks = $this->browser->getContainer()->get(LockFactory::class);
        // The round's zone may be a day off UTC: both
        $middle = new DateTimeImmutable($day);
        $held = array_map(
            static fn (DateTimeImmutable $date): LockInterface => $locks->createLock('live-video-number-' . self::OLIVIA . '-' . $date->format('Y-m-d')),
            [$middle->modify('-1 day'), $middle, $middle->modify('+1 day')],
        );
        array_map(static fn (LockInterface $lock): bool => $lock->acquire(), $held);

        // The other request still makes the number: refused for now
        $this->askForTheHall();
        self::assertRefused($this->browser, 503, 'video_unreachable');
        self::assertSame([], RealtimeKitHttpMock::requests());

        array_map(static fn (LockInterface $lock) => $lock->release(), $held);
        $this->askForTheHall();
        self::assertResponseIsSuccessful();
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
        self::assertNotNull($this->connection()->fetchOne('SELECT on_air_from FROM studio_invite WHERE id = :id', ['id' => $invite->id->toString()]), 'nothing else tells us who is there: the studio key records the guest on air');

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

    public function testASpectatorGetsAHiddenViewerOfTheStage(): void
    {
        $this->connection()->executeStatement('UPDATE competition SET is_draft = false WHERE id = :id', ['id' => self::COMPETITION]);
        // "Watch the stage" (venue-parts.md §3 "As built: S"): only while the event allows spectators
        StageWatchScene::allow($this->browser->getContainer(), true);

        $this->browser->request('POST', '/en/online-competitions/' . self::COMPETITION . '/stage/watch/token');

        self::assertResponseIsSuccessful();
        $answer = self::json($this->browser);
        self::assertSame('realtimekit', $answer['provider']);
        self::assertIsString($answer['room']);
        self::assertStringStartsWith('stage:', $answer['room']);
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

    /**
     * Whoever listened in one round and filmed in another is in the hall twice: a ban takes out both, and no key of either
     * kind is given again
     */
    public function testABanAlsoTakesOutWhoOnlyListens(): void
    {
        foreach ([false, true] as $liveVideo) {
            $this->liveVideo($liveVideo);
            $this->askForTheHall();
            self::assertResponseIsSuccessful();
        }

        self::assertCount(2, RealtimeKitHttpMock::participantsOf('meeting-1'));

        $host = $this->signedIn(PlayerFixture::PLAYER_ADMIN);
        $this->post($host, '/en/online-rounds/' . self::ROUND . '/live-video/ban', ['participantId' => self::OLIVIA, 'minutes' => 30]);
        self::assertResponseIsSuccessful();
        self::assertSame(['banned' => true, 'removed' => 2, 'failed' => 0], $this->organiserJson($host));
        self::assertSame([], RealtimeKitHttpMock::participantsOf('meeting-1'));
        self::assertSame([], $this->column('SELECT id FROM live_video_member'));

        foreach ([false, true] as $liveVideo) {
            $this->liveVideo($liveVideo);
            $this->askForTheHall();
            self::assertRefused($this->browser, 403, 'video_banned');
        }
    }

    public function testAHostLetsAParticipantBeHeardInTheHall(): void
    {
        $host = $this->signedIn(PlayerFixture::PLAYER_ADMIN);

        // Nobody in the room yet, nobody to be heard
        $this->post($host, '/en/online-rounds/' . self::ROUND . '/live-video/voices', ['participantId' => self::ARTHUR, 'allowed' => true]);
        self::assertResponseStatusCodeSame(409);
        self::assertSame('participant_not_in_room', $this->organiserJson($host)['error']);

        $this->askAsParticipant(OnlineRoundsFixture::TOKEN_ANONYMOUS, ['deviceId' => 'phone-a', 'room' => 'hall', 'role' => 'screen']);
        $arthur = self::json($this->browser)['identity'];
        self::assertIsString($arthur);

        $this->post($host, '/en/online-rounds/' . self::ROUND . '/live-video/voices', ['participantId' => self::ARTHUR, 'allowed' => true]);
        self::assertResponseIsSuccessful();
        self::assertSame(['voices' => ['h:*', $arthur]], $this->organiserJson($host));

        $this->post($host, '/en/online-rounds/' . self::ROUND . '/live-video/voices', ['participantId' => self::ARTHUR, 'allowed' => true]);
        self::assertSame(['voices' => ['h:*', $arthur]], $this->organiserJson($host), 'allowed twice = once');

        $this->askAsParticipant(OnlineRoundsFixture::TOKEN_CONNECTED, ['deviceId' => OnlineRoundsFixture::DEVICE_CONNECTED, 'room' => 'hall']);
        self::assertSame(['h:*', $arthur], self::json($this->browser)['voices']);

        $this->post($host, '/en/online-rounds/' . self::ROUND . '/live-video/voices', ['participantId' => self::ARTHUR, 'allowed' => false]);
        self::assertSame(['voices' => ['h:*']], $this->organiserJson($host));

        $this->post($host, '/en/online-rounds/' . self::ROUND . '/live-video/voices', ['participantId' => self::ARTHUR, 'allowed' => 'yes']);
        self::assertResponseStatusCodeSame(422);

        // Whose voice it was is known - and nobody who solves is let in
        $database = $host->getContainer()->get(Connection::class);
        self::assertSame([[self::ARTHUR, 'let_speak'], [self::ARTHUR, 'mute']], $database->fetchAllNumeric('SELECT participant_id, action FROM online_moderation_action ORDER BY id'));
        $database->executeStatement(
            "UPDATE competition_round SET stopwatch_status = 'running', stopwatch_started_at = :at, stopwatch_stopped_at = NULL WHERE id = :id",
            ['at' => TestClock::now()->modify('-5 minutes')->format('Y-m-d H:i:s'), 'id' => self::ROUND],
        );
        $this->post($host, '/en/online-rounds/' . self::ROUND . '/live-video/voices', ['participantId' => self::ARTHUR, 'allowed' => true]);
        self::assertResponseStatusCodeSame(409);
        self::assertSame('still_solving', $this->organiserJson($host)['error']);
        self::assertSame(0, self::number($database->fetchOne('SELECT COUNT(*) FROM live_video_voice')));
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

    public function testAChangeOfTheProfileIsNothingToRealtimeKit(): void
    {
        $this->askForTheHall();
        $this->connection()->executeStatement("UPDATE player SET is_private = true, name = 'Somebody Else' WHERE id = (SELECT player_id FROM competition_participant WHERE id = :id)", ['id' => self::OLIVIA]);
        $asked = count(RealtimeKitHttpMock::requests());

        $this->askForTheHall();

        self::assertResponseIsSuccessful();
        self::assertCount($asked + 1, RealtimeKitHttpMock::requests());
        self::assertStringEndsWith('/participants/participant-2/token', self::lastRequest()['url']);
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

    /**
     * The ban is what matters: a failure while their invitations end (Redis gone) never answers 500 nor leaves them in
     * RealtimeKit - the removal comes first, the invitations end after it, a failure there is a warning
     */
    public function testABanTakesThemOutOfRealtimeKitEvenWhenEndingTheirInvitationsFails(): void
    {
        $this->askForTheHall();
        $this->connection()->executeStatement(
            "INSERT INTO studio_invite (id, round_id, participant_id, invited_by_id, status, place, invited_at, answered_at, on_air_from)
             VALUES (:id, :round, :participant, :host, 'joined', 'studio', '2026-10-14 11:58:00', '2026-10-14 11:58:30', '2026-10-14 11:58:30')",
            ['id' => Uuid::uuid7()->toString(), 'round' => self::ROUND, 'participant' => self::OLIVIA, 'host' => PlayerFixture::PLAYER_ADMIN],
        );
        $host = $this->signedIn(PlayerFixture::PLAYER_ADMIN);
        InMemoryStudioInviteSignal::$broken = true;

        $this->post($host, '/en/online-rounds/' . self::ROUND . '/live-video/ban', ['participantId' => self::OLIVIA]);

        self::assertResponseIsSuccessful();
        self::assertSame(['banned' => true, 'removed' => 1, 'failed' => 0], $this->organiserJson($host));
        self::assertSame(0, self::number($host->getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM live_video_member')));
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

    private function askForTheHall(): void
    {
        $this->askAsParticipant(OnlineRoundsFixture::TOKEN_CONNECTED, ['deviceId' => OnlineRoundsFixture::DEVICE_CONNECTED, 'room' => 'hall']);
    }

    private function liveVideo(bool $on): void
    {
        $this->connection()->update('online_round', ['video_enabled' => $on], ['id' => OnlineRoundsFixture::ONLINE_ROUND_SOLO], ['video_enabled' => 'boolean']);
    }

    private function hallKey(): LiveVideoKey
    {
        $container = $this->browser->getContainer();
        $round = $container->get(CompetitionRoundRepository::class)->get(self::ROUND);

        return $container->get(RealtimeKitKeys::class)->participantKey(
            $round,
            LiveVideoScope::of(LiveVideoRoomKind::Hall, $round),
            self::OLIVIA,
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
