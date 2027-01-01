<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Compete;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Entity\StudioInvite;
use SpeedPuzzling\Web\Message\AnswerStudioInvite;
use SpeedPuzzling\Web\Message\InviteToStudio;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlinePeopleDirectory;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlinePresence;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestDouble\RealtimeKitHttpMock;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\LiveVideoTesting;
use SpeedPuzzling\Web\Value\StudioInviteAnswer;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * `POST /api/compete/{token}/video-token` (contract phase-1b.md §3, §5): the participant's access token to the hall or
 * the studio of their current round - the camera role for the device holding their entry only, a second screen
 * watching, the studio only with a joined invitation; `video_unavailable` without a media server, and for the studio with
 * the round's video off - its hall then has a key that only listens.
 */
final class ApiVideoTokenControllerTest extends WebTestCase
{
    use CompeteApiRequests;
    use LiveVideoTesting;

    private const string NOT_ENTERED_TOKEN = 'NoraNotEnteredToken222';
    private const string ROUND = OnlineRoundsFixture::ROUND_ONLINE_SOLO;
    private const string OLIVIA = OnlineRoundsFixture::PARTICIPANT_CONNECTED;

    private KernelBrowser $browser;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        self::forgetCachedAccess($this->browser, self::NOT_ENTERED_TOKEN);
        self::resetLiveVideoDoubles();
        // The event's people live 3 s in the shared cache, past the rollback of a class before
        self::getContainer()->get(OnlinePeopleDirectory::class)->forget(OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP);
    }

    protected function tearDown(): void
    {
        $this->restoreLiveVideo();

        parent::tearDown();
    }

    public function testTheDeviceHoldingTheEntryPublishesItsCameraToTheHall(): void
    {
        self::turnRoundVideoOn($this->connection());

        $this->ask(OnlineRoundsFixture::TOKEN_CONNECTED, ['deviceId' => OnlineRoundsFixture::DEVICE_CONNECTED, 'room' => 'hall', 'role' => 'camera']);

        self::assertResponseIsSuccessful();
        self::assertPrivateNoStore($this->browser);
        self::assertNoCookie($this->browser);
        $answer = self::json($this->browser);
        self::assertSame(['serverNowMs', 'provider', 'token', 'identity', 'room', 'voices'], array_keys($answer));
        // Who may be heard from the start - the hosts, nobody's microphone of the lounge yet
        self::assertSame(['h:*'], $answer['voices']);
        self::assertSame('realtimekit', $answer['provider']);
        self::assertIsString($answer['identity']);
        self::assertMatchesRegularExpression('/^p:[0-9a-f]{16}$/', $answer['identity'], 'a number, never an id of ours');
        self::assertIsString($answer['room']);
        self::assertStringStartsWith('hall:' . OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP . ':', $answer['room']);
        self::assertIsString($answer['token']);

        // ... and it counts as here from now on, before its first heartbeat (LoungeCameraDevices)
        self::assertArrayHasKey(
            OnlineRoundsFixture::DEVICE_CONNECTED,
            self::getContainer()->get(OnlinePresence::class)->devicesOfPeople(OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP, [self::OLIVIA])[self::OLIVIA] ?? [],
        );

        // The role is the camera's when not named
        $this->ask(OnlineRoundsFixture::TOKEN_CONNECTED, ['deviceId' => OnlineRoundsFixture::DEVICE_CONNECTED, 'room' => 'hall']);
        self::assertResponseIsSuccessful();
        self::assertSame($answer['identity'], self::json($this->browser)['identity']);
    }

    /**
     * A ban (the lounge's "For the rest of the event", LiveVideoBan) refuses every new key - of this row and of any other
     * row of the same player - so a page taken out cannot come back with a fresh token
     */
    public function testABannedPersonGetsNoKey(): void
    {
        self::turnRoundVideoOn($this->connection());
        $this->connection()->executeStatement(
            'INSERT INTO live_video_ban (id, banned_at, until, competition_id, participant_id, player_id) VALUES (:id, ' . TestClock::SQL_NOW . ', NULL, :competition, NULL, :player)',
            ['id' => Uuid::uuid7()->toString(), 'competition' => OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP, 'player' => PlayerFixture::PLAYER_REGULAR],
        );

        $this->ask(OnlineRoundsFixture::TOKEN_CONNECTED, ['deviceId' => OnlineRoundsFixture::DEVICE_CONNECTED, 'room' => 'hall', 'role' => 'camera']);
        self::assertRefused($this->browser, 403, 'video_banned');
        $this->ask(OnlineRoundsFixture::TOKEN_CONNECTED, ['deviceId' => 'laptop-1', 'room' => 'hall', 'role' => 'screen']);
        self::assertRefused($this->browser, 403, 'video_banned');
    }

    public function testAnotherDeviceOnlyWatches(): void
    {
        self::turnRoundVideoOn($this->connection());

        $this->ask(OnlineRoundsFixture::TOKEN_CONNECTED, ['deviceId' => 'laptop-1', 'room' => 'hall', 'role' => 'camera']);
        self::assertRefused($this->browser, 409, 'not_active_device');

        $this->ask(OnlineRoundsFixture::TOKEN_CONNECTED, ['deviceId' => 'laptop-1', 'room' => 'hall', 'role' => 'screen']);
        self::assertResponseIsSuccessful();
        $answer = self::json($this->browser);
        self::assertIsString($answer['identity']);
        self::assertStringStartsWith('p:', $answer['identity'], 'the same person in the room - the page shows the camera of the device that sends one');
        self::assertIsString($answer['token']);

        // Arthur's phone never said it is ready - no device holds his entry yet
        $this->ask(OnlineRoundsFixture::TOKEN_ANONYMOUS, ['deviceId' => 'phone-a', 'room' => 'hall', 'role' => 'camera']);
        self::assertRefused($this->browser, 409, 'not_active_device');
    }

    public function testTheStudioOnlyWithAJoinedInvitation(): void
    {
        self::turnRoundVideoOn($this->connection());
        $camera = ['deviceId' => OnlineRoundsFixture::DEVICE_CONNECTED, 'room' => 'studio', 'role' => 'camera'];

        $this->ask(OnlineRoundsFixture::TOKEN_CONNECTED, $camera);
        self::assertRefused($this->browser, 409, 'studio_not_joined');

        $inviteId = $this->invite(self::OLIVIA);
        $this->ask(OnlineRoundsFixture::TOKEN_CONNECTED, $camera);
        self::assertRefused($this->browser, 409, 'studio_not_joined');

        $this->bus()->dispatch(new AnswerStudioInvite($inviteId, self::OLIVIA, StudioInviteAnswer::Join));
        $this->ask(OnlineRoundsFixture::TOKEN_CONNECTED, $camera);

        self::assertResponseIsSuccessful();
        $answer = self::json($this->browser);
        self::assertSame('studio:' . self::ROUND, $answer['room']);
        self::assertIsString($answer['token']);

        // Arthur has no invitation of his own
        $this->ask(OnlineRoundsFixture::TOKEN_ANONYMOUS, ['deviceId' => 'phone-a', 'room' => 'studio', 'role' => 'screen']);
        self::assertRefused($this->browser, 409, 'studio_not_joined');
    }

    /**
     * Live video off, the camera only for the photos (venue-parts.md §3 "As built: hosts are heard in every round"): the
     * phone gets a key of the hall to hear and see the hosts, and RealtimeKit itself takes nothing from it - the role is
     * the hidden viewer's. The studio stays the puzzle camera's
     */
    public function testARoundWithoutLiveVideoGetsAKeyThatOnlyListens(): void
    {
        $this->ask(OnlineRoundsFixture::TOKEN_CONNECTED, ['deviceId' => OnlineRoundsFixture::DEVICE_CONNECTED, 'room' => 'hall', 'role' => 'camera']);
        self::assertResponseIsSuccessful();
        $answer = self::json($this->browser);
        self::assertIsString($answer['identity']);
        self::assertMatchesRegularExpression('/^l:[0-9a-f]{16}$/', $answer['identity']);
        self::assertSame(['h:*'], $answer['voices'], 'the hosts are heard');
        self::assertIsString($answer['room']);
        self::assertStringStartsWith('hall:' . OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP . ':', $answer['room'], 'the hall the hosts are in');
        $requests = RealtimeKitHttpMock::requests();
        self::assertSame('viewer', $requests[count($requests) - 1]['body']['preset_name'] ?? null);

        // No camera of theirs can be in the hall, so none is announced (LoungeCameraDevices)
        self::assertSame([], self::getContainer()->get(OnlinePresence::class)->devicesOfPeople(OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP, [self::OLIVIA])[self::OLIVIA] ?? []);

        // The same rules for its devices as everywhere
        $this->ask(OnlineRoundsFixture::TOKEN_CONNECTED, ['deviceId' => 'laptop-1', 'room' => 'hall', 'role' => 'camera']);
        self::assertRefused($this->browser, 409, 'not_active_device');
        $this->ask(OnlineRoundsFixture::TOKEN_CONNECTED, ['deviceId' => 'laptop-1', 'room' => 'hall', 'role' => 'screen']);
        self::assertResponseIsSuccessful();
        self::assertSame($answer['identity'], self::json($this->browser)['identity']);

        $this->ask(OnlineRoundsFixture::TOKEN_CONNECTED, ['deviceId' => OnlineRoundsFixture::DEVICE_CONNECTED, 'room' => 'studio', 'role' => 'camera']);
        self::assertRefused($this->browser, 409, 'video_unavailable');
    }

    /**
     * A simple-timer round (venue-parts.md §3 "As built: A4"): no puzzle camera, but a hall for talking - the Stage heard
     * while solving, the Lounge after Done, a guest on the Stage - with the device holding the entry as the camera. Never
     * the old studio: that one is the puzzle camera's
     */
    public function testASimpleTimerRoundHasAHallButNoStudio(): void
    {
        $this->connection()->update('online_round', ['camera_mode' => 'none', 'video_enabled' => false], ['id' => OnlineRoundsFixture::ONLINE_ROUND_SOLO], ['video_enabled' => 'boolean']);

        $this->ask(OnlineRoundsFixture::TOKEN_CONNECTED, ['deviceId' => OnlineRoundsFixture::DEVICE_CONNECTED, 'room' => 'hall', 'role' => 'camera']);
        self::assertResponseIsSuccessful();
        $answer = self::json($this->browser);
        self::assertIsString($answer['identity']);
        self::assertMatchesRegularExpression('/^p:[0-9a-f]{16}$/', $answer['identity']);
        self::assertIsString($answer['room']);
        self::assertStringStartsWith('hall:' . OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP . ':', $answer['room']);

        $this->ask(OnlineRoundsFixture::TOKEN_CONNECTED, ['deviceId' => 'laptop-1', 'room' => 'hall', 'role' => 'camera']);
        self::assertRefused($this->browser, 409, 'not_active_device');

        $this->ask(OnlineRoundsFixture::TOKEN_CONNECTED, ['deviceId' => OnlineRoundsFixture::DEVICE_CONNECTED, 'room' => 'studio', 'role' => 'camera']);
        self::assertRefused($this->browser, 409, 'video_unavailable');
    }

    public function testWithoutAMediaServerNothingIsMinted(): void
    {
        self::ensureKernelShutdown();
        $this->turnLiveVideoOff();
        $this->browser = self::createClient();
        self::turnRoundVideoOn($this->connection());

        $this->ask(OnlineRoundsFixture::TOKEN_CONNECTED, ['deviceId' => OnlineRoundsFixture::DEVICE_CONNECTED, 'room' => 'hall']);

        self::assertRefused($this->browser, 409, 'video_unavailable');
    }

    public function testRefusals(): void
    {
        self::turnRoundVideoOn($this->connection());

        $this->ask('NoSuchLinkAnywhere2222', ['deviceId' => 'phone-a', 'room' => 'hall']);
        self::assertRefused($this->browser, 404, 'unknown_link');

        foreach ([['room' => 'hall'], ['deviceId' => 'phone-a'], ['deviceId' => 'phone-a', 'room' => 'kitchen'], ['deviceId' => 'phone-a', 'room' => 'hall', 'role' => 'director'], ['deviceId' => '', 'room' => 'hall']] as $body) {
            $this->ask(OnlineRoundsFixture::TOKEN_CONNECTED, $body);
            self::assertRefused($this->browser, 422, 'invalid_fields');
        }

        self::postJson($this->browser, self::api(OnlineRoundsFixture::TOKEN_CONNECTED, 'video-token'), [1, 2]);
        self::assertRefused($this->browser, 400, 'invalid_json');

        // Nora is not entered in the round
        $nora = $this->connection()->executeStatement('UPDATE competition_participant SET online_token = :token WHERE id = :id', [
            'token' => self::NOT_ENTERED_TOKEN,
            'id' => OnlineRoundsFixture::PARTICIPANT_WITHOUT_TOKEN,
        ]);
        self::assertSame(1, $nora);
        $this->ask(self::NOT_ENTERED_TOKEN, ['deviceId' => 'phone-n', 'room' => 'hall', 'role' => 'screen']);
        self::assertRefused($this->browser, 409, 'not_entered');
    }

    /**
     * @param array<string, mixed> $body
     */
    private function ask(string $token, array $body): void
    {
        self::postJson($this->browser, self::api($token, 'video-token'), $body);
    }

    private function invite(string $participantId): string
    {
        $invite = $this->bus()->dispatch(new InviteToStudio(OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP, self::ROUND, $participantId, PlayerFixture::PLAYER_ADMIN))
            ->last(HandledStamp::class)?->getResult();
        self::assertInstanceOf(StudioInvite::class, $invite);

        return $invite->id->toString();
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
