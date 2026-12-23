<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\OnlineRounds;

use Doctrine\DBAL\Connection;
use SpeedPuzzling\Web\Entity\StudioInvite;
use SpeedPuzzling\Web\Message\AnswerStudioInvite;
use SpeedPuzzling\Web\Message\InviteToStudio;
use SpeedPuzzling\Web\Services\LiveVideo\StudioLiveUpdates;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineAccessLight;
use SpeedPuzzling\Web\Tests\DataFixtures\OfficialResultsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\LiveVideoTesting;
use SpeedPuzzling\Web\Tests\TestDouble\InMemoryStudioInviteSignal;
use SpeedPuzzling\Web\Tests\TestDouble\NullMercureHub;
use SpeedPuzzling\Web\Tests\TestDouble\RealtimeKitHttpMock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\StudioInviteAnswer;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * The old "Invite to the studio" and "Thank you" (contract phase-1b.md §4, §5 `online_studio_invite`,
 * `online_studio_end`): the invitation is retired (design/stage-and-broadcast.md §5.3, §10 A3 - the control room brings
 * people to the stage instead), so a control room opened before the deploy gets a clear 409 `studio_retired` after the
 * same authorisation as ever, and nothing is created. "Thank you" stays for the invitations still open at the deploy:
 * the guest taken out of the studio after an end. A RealtimeKit that fails never fails the request.
 */
final class OnlineStudioControllersTest extends WebTestCase
{
    use LiveVideoTesting;

    private const string ROUND = OnlineRoundsFixture::ROUND_ONLINE_SOLO;
    private const string OLIVIA = OnlineRoundsFixture::PARTICIPANT_CONNECTED;
    private const string INVITE = '/en/online-rounds/' . self::ROUND . '/studio-invites';

    protected function setUp(): void
    {
        self::resetLiveVideoDoubles();
    }

    protected function tearDown(): void
    {
        $this->restoreLiveVideo();

        parent::tearDown();
    }

    public function testTheRetiredInvitationAnswersAClearConflictAndCreatesNothing(): void
    {
        $browser = $this->signedIn(PlayerFixture::PLAYER_ADMIN);
        $hub = self::hub($browser);
        $hub->reset();

        // With the round's video off as with it on: the same answer, whatever the body
        $this->post($browser, self::INVITE, ['participantId' => self::OLIVIA]);
        self::assertRefusal($browser, 409, 'studio_retired');
        self::turnRoundVideoOn($this->connection($browser));

        foreach ([['participantId' => self::OLIVIA], [], ['participantId' => OfficialResultsFixture::PARTICIPANT_ANNA]] as $body) {
            $this->post($browser, self::INVITE, $body);
            self::assertRefusal($browser, 409, 'studio_retired');
        }

        self::assertSame(0, $this->connection($browser)->fetchOne('SELECT COUNT(*) FROM studio_invite'));
        self::assertNull((new InMemoryStudioInviteSignal())->open(self::ROUND, self::OLIVIA));
        self::assertSame([], $hub->getPublishedUpdates());
        self::assertSame([], RealtimeKitHttpMock::requests());
    }

    public function testOnlyTheRoundsOrganisersWithTheCsrfHeader(): void
    {
        $browser = self::createClient();
        self::turnRoundVideoOn($this->connection($browser));

        $this->post($browser, self::INVITE, ['participantId' => self::OLIVIA]);
        self::assertRefusal($browser, 401, 'sign_in_required');

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_REGULAR);
        $this->post($browser, self::INVITE, ['participantId' => self::OLIVIA]);
        self::assertRefusal($browser, 403, 'forbidden');

        TestingLogin::asPlayer($browser, PlayerFixture::PLAYER_ADMIN);
        $this->post($browser, self::INVITE, ['participantId' => self::OLIVIA], origin: 'https://elsewhere.example');
        self::assertRefusal($browser, 403, 'invalid_csrf_token');

        self::assertNull((new InMemoryStudioInviteSignal())->open(self::ROUND, self::OLIVIA));
        self::assertSame(0, $this->connection($browser)->fetchOne('SELECT COUNT(*) FROM studio_invite'));
    }

    public function testTheThankYouTakesTheGuestOutOfTheStudio(): void
    {
        $browser = $this->signedIn(PlayerFixture::PLAYER_ADMIN);
        self::turnRoundVideoOn($this->connection($browser));
        $inviteId = $this->invite($browser);
        $this->goOnAir($browser, $inviteId);

        $this->post($browser, self::end($inviteId), []);

        self::assertResponseIsSuccessful();
        $invite = $this->json($browser)['invite'] ?? null;
        self::assertIsArray($invite);
        self::assertSame('ended', $invite['status']);
        self::assertIsInt($invite['onAirToMs']);

        // Her participant in the studio is deleted: off air at once, and no key of hers opens it again
        $requests = RealtimeKitHttpMock::requests();
        self::assertCount(1, $requests);
        self::assertSame('DELETE', $requests[0]['method']);
        self::assertMatchesRegularExpression('~/meetings/meeting-\d+/participants/participant-\d+$~', $requests[0]['url']);

        // Again: nobody left to take out
        RealtimeKitHttpMock::reset();
        $this->post($browser, self::end($inviteId), []);
        self::assertResponseIsSuccessful();
        self::assertSame([], RealtimeKitHttpMock::requests());
    }

    /**
     * A stale or second "Thank you" of an invitation over already (a host's second tab, a double click) must not take out
     * the guest who came back on air meanwhile with a newer invitation
     */
    public function testAStaleThankYouNeverTakesOutTheGuestOfANewerInvitation(): void
    {
        $browser = $this->signedIn(PlayerFixture::PLAYER_ADMIN);
        self::turnRoundVideoOn($this->connection($browser));
        $first = $this->invite($browser);
        $this->goOnAir($browser, $first);
        $this->post($browser, self::end($first), []);
        self::assertResponseIsSuccessful();

        $second = $this->invite($browser);
        $this->goOnAir($browser, $second);

        $this->post($browser, self::end($first), []);

        self::assertResponseIsSuccessful();
        self::assertSame([], RealtimeKitHttpMock::requests(), 'the guest of the newer invitation stays on air');
    }

    public function testEndingAnInvitationNobodyAnsweredWithdrawsItAndClearsTheSignal(): void
    {
        $browser = $this->signedIn(PlayerFixture::PLAYER_ADMIN);
        self::turnRoundVideoOn($this->connection($browser));
        $inviteId = $this->invite($browser);

        $this->post($browser, self::end($inviteId), []);

        self::assertResponseIsSuccessful();
        $invite = $this->json($browser)['invite'] ?? null;
        self::assertIsArray($invite);
        self::assertSame('ended', $invite['status']);
        self::assertSame([], RealtimeKitHttpMock::requests(), 'never in the studio - nobody to take out');
        self::assertNull((new InMemoryStudioInviteSignal())->open(self::ROUND, self::OLIVIA));
    }

    public function testAGuestRealtimeKitDidNotTakeOutIsStillThanked(): void
    {
        $browser = $this->signedIn(PlayerFixture::PLAYER_ADMIN);
        self::turnRoundVideoOn($this->connection($browser));
        $inviteId = $this->invite($browser);
        $this->goOnAir($browser, $inviteId);
        RealtimeKitHttpMock::queue(RealtimeKitHttpMock::answer([], 500));

        $this->post($browser, self::end($inviteId), []);

        self::assertResponseIsSuccessful();
        self::assertSame('ended', $this->connection($browser)->fetchOne('SELECT status FROM studio_invite WHERE id = :id', ['id' => $inviteId]));
        self::assertSame('DELETE', RealtimeKitHttpMock::requests()[0]['method'] ?? null);
    }

    public function testEndingNeedsAnInvitationOfTheRoundAndAMediaServer(): void
    {
        $browser = $this->signedIn(PlayerFixture::PLAYER_ADMIN);
        self::turnRoundVideoOn($this->connection($browser));

        $this->post($browser, self::end('018d0060-0000-7000-8000-00000000ffff'), []);
        self::assertRefusal($browser, 404, 'invite_not_found');

        $inviteId = $this->invite($browser);
        // The same invitation through another round of another event: not found
        $this->post($browser, '/en/online-rounds/' . OfficialResultsFixture::ROUND_GROUP_A . '/studio-invites/' . $inviteId . '/end', []);
        self::assertResponseStatusCodeSame(404);

        self::ensureKernelShutdown();
        $this->turnLiveVideoOff();
        $browser = $this->signedIn(PlayerFixture::PLAYER_ADMIN);
        $this->post($browser, self::end($inviteId), []);
        self::assertRefusal($browser, 409, 'video_unavailable');

        $this->post($browser, self::INVITE, ['participantId' => self::OLIVIA]);
        self::assertRefusal($browser, 409, 'studio_retired');
    }

    private static function hub(KernelBrowser $browser): NullMercureHub
    {
        $hub = $browser->getContainer()->get(NullMercureHub::class); // @phpstan-ignore symfonyContainer.serviceNotFound
        self::assertInstanceOf(NullMercureHub::class, $hub);

        return $hub;
    }

    private static function end(string $inviteId): string
    {
        return self::INVITE . '/' . $inviteId . '/end';
    }

    /**
     * Olivia joins and her phone asks for its key to the studio
     */
    private function goOnAir(KernelBrowser $browser, string $inviteId): void
    {
        $browser->getContainer()->get(MessageBusInterface::class)->dispatch(new AnswerStudioInvite($inviteId, self::OLIVIA, StudioInviteAnswer::Join));
        $browser->getContainer()->get(OnlineAccessLight::class)->forget(OnlineRoundsFixture::TOKEN_CONNECTED);
        $browser->request('POST', '/api/compete/' . OnlineRoundsFixture::TOKEN_CONNECTED . '/video-token', server: ['CONTENT_TYPE' => 'application/json'], content: json_encode(['deviceId' => OnlineRoundsFixture::DEVICE_CONNECTED, 'room' => 'studio'], JSON_THROW_ON_ERROR));
        self::assertResponseIsSuccessful();
        RealtimeKitHttpMock::reset();
    }

    /**
     * An invitation of before the deploy (the console's invite is retired): Olivia invited by the admin, her phone told
     */
    private function invite(KernelBrowser $browser): string
    {
        $invite = $browser->getContainer()->get(MessageBusInterface::class)->dispatch(new InviteToStudio(
            competitionId: OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP,
            roundId: self::ROUND,
            participantId: self::OLIVIA,
            actingPlayerId: PlayerFixture::PLAYER_ADMIN,
        ))->last(HandledStamp::class)?->getResult();
        self::assertInstanceOf(StudioInvite::class, $invite);
        // ... and its phone heard of it, as the controller of then did
        $browser->getContainer()->get(StudioLiveUpdates::class)->invited($invite);

        return $invite->id->toString();
    }

    private function signedIn(string $playerId): KernelBrowser
    {
        $browser = self::createClient();
        TestingLogin::asPlayer($browser, $playerId);

        return $browser;
    }

    private function assertRefusal(KernelBrowser $browser, int $status, string $error): void
    {
        self::assertResponseStatusCodeSame($status);
        self::assertSame($error, $this->json($browser)['error'] ?? null);
        self::assertStringContainsString('no-store', (string) $browser->getResponse()->headers->get('Cache-Control'));
    }

    /**
     * @param array<string, mixed> $body
     */
    private function post(KernelBrowser $browser, string $url, array $body, string $origin = 'http://localhost'): void
    {
        $browser->request('POST', $url, server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_ORIGIN' => $origin,
            'HTTP_REFERER' => $origin . '/',
            'HTTP_X_CSRF_TOKEN' => 'csrf-token',
        ], content: json_encode($body === [] ? new \stdClass() : $body, JSON_THROW_ON_ERROR));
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
        return $browser->getContainer()->get(Connection::class);
    }
}
