<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Compete;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use SpeedPuzzling\Web\Entity\StudioInvite;
use SpeedPuzzling\Web\Message\InviteToStudio;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\LiveVideoTesting;
use SpeedPuzzling\Web\Tests\TestDouble\InMemoryStudioInviteSignal;
use SpeedPuzzling\Web\Tests\TestDouble\RealtimeKitHttpMock;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * `POST /api/compete/{token}/studio-invites/{inviteId}` (contract phase-1b.md §4, §5): the participant joins or
 * declines an invitation to the studio from their personal link - only their own, only while it waits; the heartbeat's
 * signal goes with the answer.
 */
final class ApiStudioAnswerControllerTest extends WebTestCase
{
    use CompeteApiRequests;
    use LiveVideoTesting;

    private const string ROUND = OnlineRoundsFixture::ROUND_ONLINE_SOLO;
    private const string OLIVIA = OnlineRoundsFixture::PARTICIPANT_CONNECTED;

    private KernelBrowser $browser;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        self::forgetCachedAccess($this->browser);
        self::resetLiveVideoDoubles();
    }

    protected function tearDown(): void
    {
        $this->restoreLiveVideo();

        parent::tearDown();
    }

    public function testJoiningPutsTheParticipantOnAirAndTheSignalGoes(): void
    {
        self::turnRoundVideoOn($this->connection());
        $inviteId = $this->invite(self::OLIVIA);
        (new InMemoryStudioInviteSignal())->raise(self::ROUND, self::OLIVIA, $inviteId, 120);

        $this->answer(OnlineRoundsFixture::TOKEN_CONNECTED, $inviteId, 'join');

        self::assertResponseIsSuccessful();
        self::assertPrivateNoStore($this->browser);
        self::assertNoCookie($this->browser);
        $answer = self::json($this->browser);
        self::assertSame(['serverNowMs', 'studio'], array_keys($answer));
        self::assertSame(['inviteId' => $inviteId, 'status' => 'joined'], $answer['studio']);
        self::assertSame('joined', $this->statusOf($inviteId));
        self::assertNull((new InMemoryStudioInviteSignal())->open(self::ROUND, self::OLIVIA));

        // A double tap is answered again
        $this->answer(OnlineRoundsFixture::TOKEN_CONNECTED, $inviteId, 'join');
        self::assertResponseIsSuccessful();

        // Changing the mind afterwards is not
        $this->answer(OnlineRoundsFixture::TOKEN_CONNECTED, $inviteId, 'decline');
        self::assertRefused($this->browser, 409, 'invite_not_open');
    }

    /**
     * "Leave the studio" is stored: the state a reload reads says `ended` (never back on air), the host may invite again,
     * and the same request repeated late ends nothing of the new invitation
     */
    public function testLeavingIsStoredAndTheGuestMayBeInvitedAgain(): void
    {
        self::turnRoundVideoOn($this->connection());
        $inviteId = $this->invite(self::OLIVIA);

        $this->answer(OnlineRoundsFixture::TOKEN_CONNECTED, $inviteId, 'leave');
        self::assertRefused($this->browser, 409, 'invite_not_open');
        self::assertSame('invited', $this->statusOf($inviteId));

        $this->answer(OnlineRoundsFixture::TOKEN_CONNECTED, $inviteId, 'join');
        self::assertSame('joined', $this->stateStudio()['status'] ?? null);
        $this->joinTheStudio();

        $this->answer(OnlineRoundsFixture::TOKEN_ANONYMOUS, $inviteId, 'leave');
        self::assertRefused($this->browser, 404, 'invite_not_found');
        self::assertSame('joined', $this->statusOf($inviteId));

        $this->answer(OnlineRoundsFixture::TOKEN_CONNECTED, $inviteId, 'leave');
        self::assertResponseIsSuccessful();
        self::assertSame(['inviteId' => $inviteId, 'status' => 'ended'], self::json($this->browser)['studio']);
        self::assertNotNull($this->connection()->fetchOne('SELECT on_air_to FROM studio_invite WHERE id = :id', ['id' => $inviteId]));
        self::assertSame(['inviteId' => $inviteId, 'status' => 'ended'], $this->stateStudio());
        self::assertSame(1, $this->removedFromTheStudio(), 'taken out of the studio at RealtimeKit too');

        $again = $this->invite(self::OLIVIA);
        $this->answer(OnlineRoundsFixture::TOKEN_CONNECTED, $again, 'join');
        self::assertResponseIsSuccessful();
        $this->joinTheStudio();

        $this->answer(OnlineRoundsFixture::TOKEN_CONNECTED, $inviteId, 'leave');
        self::assertResponseIsSuccessful();
        self::assertSame('joined', $this->statusOf($again));
        self::assertSame(1, $this->removedFromTheStudio(), 'the late repeat removes nobody');
    }

    public function testDeclining(): void
    {
        self::turnRoundVideoOn($this->connection());
        $inviteId = $this->invite(self::OLIVIA);

        $this->answer(OnlineRoundsFixture::TOKEN_CONNECTED, strtoupper($inviteId), 'decline');

        self::assertResponseIsSuccessful();
        self::assertSame(['inviteId' => $inviteId, 'status' => 'declined'], self::json($this->browser)['studio']);
        self::assertSame('declined', $this->statusOf($inviteId));
    }

    public function testOnlyTheParticipantsOwnInvitationWhileItWaits(): void
    {
        self::turnRoundVideoOn($this->connection());
        $inviteId = $this->invite(self::OLIVIA);

        // Arthur's link, Olivia's invitation
        $this->answer(OnlineRoundsFixture::TOKEN_ANONYMOUS, $inviteId, 'join');
        self::assertRefused($this->browser, 404, 'invite_not_found');

        $this->answer(OnlineRoundsFixture::TOKEN_CONNECTED, '018d0060-0000-7000-8000-00000000ffff', 'join');
        self::assertRefused($this->browser, 404, 'invite_not_found');

        $this->answer(OnlineRoundsFixture::TOKEN_CONNECTED, 'not-an-invitation', 'join');
        self::assertRefused($this->browser, 404, 'invite_not_found');

        foreach ([[], ['answer' => 'maybe'], ['answer' => true]] as $body) {
            self::postJson($this->browser, self::api(OnlineRoundsFixture::TOKEN_CONNECTED, 'studio-invites/' . $inviteId), $body);
            self::assertRefused($this->browser, 422, 'invalid_fields');
        }

        $this->connection()->executeStatement("UPDATE studio_invite SET invited_at = invited_at - interval '3 minutes' WHERE id = :id", ['id' => $inviteId]);
        $this->answer(OnlineRoundsFixture::TOKEN_CONNECTED, $inviteId, 'join');
        self::assertRefused($this->browser, 409, 'invite_expired');

        $this->answer('NoSuchLinkAnywhere2222', $inviteId, 'join');
        self::assertRefused($this->browser, 404, 'unknown_link');

        self::assertSame('invited', $this->statusOf($inviteId));
    }

    public function testJoiningOnceTheRoundsVideoWasTurnedOff(): void
    {
        self::turnRoundVideoOn($this->connection());
        $inviteId = $this->invite(self::OLIVIA);
        $this->connection()->update('online_round', ['video_enabled' => false], ['id' => OnlineRoundsFixture::ONLINE_ROUND_SOLO], ['video_enabled' => 'boolean']);
        // The request below runs in the kernel that made the invitation - its entity manager read the round before
        $this->browser->getContainer()->get(EntityManagerInterface::class)->clear();

        $this->answer(OnlineRoundsFixture::TOKEN_CONNECTED, $inviteId, 'join');

        self::assertRefused($this->browser, 409, 'video_unavailable');
        self::assertSame('invited', $this->statusOf($inviteId));
    }

    public function testWithoutAMediaServerNothingIsAnswered(): void
    {
        self::turnRoundVideoOn($this->connection());
        $inviteId = $this->invite(self::OLIVIA);
        self::ensureKernelShutdown();
        $this->turnLiveVideoOff();
        $this->browser = self::createClient();

        $this->answer(OnlineRoundsFixture::TOKEN_CONNECTED, $inviteId, 'join');

        self::assertRefused($this->browser, 409, 'video_unavailable');
        $this->answer(OnlineRoundsFixture::TOKEN_CONNECTED, $inviteId, 'decline');
        self::assertRefused($this->browser, 409, 'video_unavailable');
        self::assertSame('invited', $this->statusOf($inviteId));
    }

    public function testLeavingIsPossibleWithoutAMediaServerAndOnceTheRoundsVideoWasTurnedOff(): void
    {
        self::turnRoundVideoOn($this->connection());
        $inviteId = $this->invite(self::OLIVIA);
        $this->answer(OnlineRoundsFixture::TOKEN_CONNECTED, $inviteId, 'join');
        self::assertResponseIsSuccessful();
        $this->connection()->update('online_round', ['video_enabled' => false], ['id' => OnlineRoundsFixture::ONLINE_ROUND_SOLO], ['video_enabled' => 'boolean']);
        self::ensureKernelShutdown();
        $this->turnLiveVideoOff();
        $this->browser = self::createClient();

        $this->answer(OnlineRoundsFixture::TOKEN_CONNECTED, $inviteId, 'leave');

        self::assertResponseIsSuccessful();
        self::assertSame(['inviteId' => $inviteId, 'status' => 'ended'], self::json($this->browser)['studio']);
        self::assertSame('ended', $this->statusOf($inviteId));
    }

    private function answer(string $token, string $inviteId, string $answer): void
    {
        self::postJson($this->browser, self::api($token, 'studio-invites/' . $inviteId), ['answer' => $answer]);
    }

    /**
     * What a reload reads: the state's `studio`
     *
     * @return array<mixed>
     */
    private function stateStudio(): array
    {
        $this->browser->request('GET', self::api(OnlineRoundsFixture::TOKEN_CONNECTED, 'state'));
        self::assertResponseIsSuccessful();
        $studio = self::json($this->browser)['studio'] ?? null;
        self::assertIsArray($studio);

        return $studio;
    }

    /**
     * Their phone asks for its key to the studio
     */
    private function joinTheStudio(): void
    {
        self::postJson($this->browser, self::api(OnlineRoundsFixture::TOKEN_CONNECTED, 'video-token'), ['deviceId' => OnlineRoundsFixture::DEVICE_CONNECTED, 'room' => 'studio']);
        self::assertResponseIsSuccessful();
    }

    private function removedFromTheStudio(): int
    {
        return count(array_filter(
            RealtimeKitHttpMock::requests(),
            static fn (array $request): bool => $request['method'] === 'DELETE',
        ));
    }

    private function invite(string $participantId): string
    {
        $invite = $this->browser->getContainer()->get(MessageBusInterface::class)
            ->dispatch(new InviteToStudio(OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP, self::ROUND, $participantId, PlayerFixture::PLAYER_ADMIN))
            ->last(HandledStamp::class)?->getResult();
        self::assertInstanceOf(StudioInvite::class, $invite);

        return $invite->id->toString();
    }

    private function statusOf(string $inviteId): mixed
    {
        return $this->connection()->fetchOne('SELECT status FROM studio_invite WHERE id = :id', ['id' => $inviteId]);
    }

    private function connection(): Connection
    {
        return $this->browser->getContainer()->get(Connection::class);
    }
}
