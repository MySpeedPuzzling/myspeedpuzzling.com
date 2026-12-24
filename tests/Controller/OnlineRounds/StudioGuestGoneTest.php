<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\OnlineRounds;

use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\StudioInvite;
use SpeedPuzzling\Web\Exceptions\RealtimeKitRequestFailed;
use SpeedPuzzling\Web\Exceptions\StudioInviteRefused;
use SpeedPuzzling\Web\Message\BanFromLiveVideo;
use SpeedPuzzling\Web\Message\EndLostStudioGuests;
use SpeedPuzzling\Web\Message\InviteToStudio;
use SpeedPuzzling\Web\Message\RetryLiveVideoRemoval;
use SpeedPuzzling\Web\Repository\StudioInviteRepository;
use SpeedPuzzling\Web\Services\LiveVideo\LostStudioGuests;
use SpeedPuzzling\Web\Services\LiveVideo\StudioLiveUpdates;
use SpeedPuzzling\Web\Services\OnlineRounds\InMemoryOnlinePresence;
use SpeedPuzzling\Web\Tests\Controller\Compete\CompeteApiRequests;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\LiveVideoTesting;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestDouble\RealtimeKitHttpMock;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\RoundClock;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * A studio guest who closed the page, lost the network or whose phone died (venue.md §2.6 "A guest who is gone"): off air
 * by themselves once no device of their link beat for OnlinePresence::GONE_AFTER_MS - whoever looks next ends it (the
 * hosts' read, the next invitation, the guest's own key) -, and back only with a new invitation. A short drop changes
 * nothing, and a silence of everybody is ours: it ends nobody (OnlineEventSigns). Where Olivia's page is the only one, the
 * hosts' console reads say that we work. Moments are seconds after the guest joined.
 */
final class StudioGuestGoneTest extends WebTestCase
{
    use CompeteApiRequests;
    use LiveVideoTesting;

    private const string EVENT = OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP;
    private const string ROUND = OnlineRoundsFixture::ROUND_ONLINE_SOLO;
    private const string OLIVIA = OnlineRoundsFixture::PARTICIPANT_CONNECTED;
    private const string ARTHUR = OnlineRoundsFixture::PARTICIPANT_ANONYMOUS;
    private const string PHONE = OnlineRoundsFixture::DEVICE_CONNECTED;
    private const string STUDIO = '/en/online-rounds/' . self::ROUND . '/studio';

    private const array JSON_REQUEST = [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
        'HTTP_ORIGIN' => 'http://localhost',
        'HTTP_REFERER' => 'http://localhost/',
        'HTTP_X_CSRF_TOKEN' => 'csrf-token',
    ];

    private KernelBrowser $browser;

    private null|string $lastInviteId = null;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        self::forgetCachedAccess($this->browser);
        self::resetLiveVideoDoubles();
        self::turnRoundVideoOn($this->browser->getContainer()->get(Connection::class));
        TestingLogin::asPlayer($this->browser, PlayerFixture::PLAYER_ADMIN);
    }

    public function testAShortDropChangesNothing(): void
    {
        $inviteId = $this->onAir();

        $this->beatsUntil(30);
        $this->hostsWatchUntil(90);
        self::assertSame(['joined', null], $this->hostsSee($inviteId), 'a tunnel, a reload, a phone locked for a moment');
        self::assertSame(['inviteId' => $inviteId, 'status' => 'joined'], $this->guestSees());

        // Found gone by a host whose read was a moment older: looked at again before anything is written
        $this->browser->getContainer()->get(MessageBusInterface::class)->dispatch(new EndLostStudioGuests(self::ROUND, [self::OLIVIA]));
        self::assertSame('joined', $this->row($inviteId)['status']);

        $this->beat();
        $this->askForTheStudio();
        self::assertResponseIsSuccessful();
        self::assertSame([], $this->takenOut());
        self::assertSame(409, $this->invite(), 'still on air');
    }

    public function testTheOnlyGuestOfAnEventIsGone(): void
    {
        $inviteId = $this->onAir();
        $this->beatsUntil(30);

        $this->hostsWatchUntil(92);
        self::assertSame(['joined', null], $this->hostsSee($inviteId));
        $this->passTo(93);
        self::assertSame(['ended', $this->msAt(30)], $this->hostsSee($inviteId));
        self::assertCount(1, $this->takenOut(), 'their old key opens the studio no more');
        self::assertSame($this->at(30), $this->row($inviteId)['on_air_to'], 'on air until they were there last');

        self::assertSame(['ended', $this->msAt(30)], $this->hostsSee($inviteId));
        self::assertCount(1, $this->takenOut(), 'once');
    }

    public function testBackTooLateNeedsANewInvitation(): void
    {
        $inviteId = $this->onAir();

        // No host looked meanwhile
        $this->somebodyElseUntil(300);
        self::assertSame(['inviteId' => $inviteId, 'status' => 'ended', 'connectionLostAtMs' => $this->msAt(0)], $this->guestSees());
        self::assertSame('joined', $this->row($inviteId)['status'], 'reading the state writes nothing');

        $this->beatsUntil(330);
        self::assertSame('ended', $this->guestSees()['status'] ?? null, 'also once the page beats again');
        $this->askForTheStudio();
        self::assertRefused($this->browser, 409, 'studio_connection_lost');
        self::assertSame('ended', $this->row($inviteId)['status']);
        self::assertCount(1, $this->takenOut());

        self::assertSame(200, $this->invite());
        $this->askForTheStudio();
        self::assertRefused($this->browser, 409, 'studio_not_joined');
    }

    public function testBackTooLateIsSeenByTheHostsToo(): void
    {
        $inviteId = $this->onAir();
        $this->beatsUntil(30);
        $this->somebodyElseUntil(120);
        $this->beatsUntil(150);

        self::assertSame(['ended', $this->msAt(30)], $this->hostsSee($inviteId));
        self::assertCount(1, $this->takenOut());
    }

    public function testTheHostInvitesAgainAtOnce(): void
    {
        $gone = $this->onAir();
        $this->somebodyElseUntil(63);

        self::assertSame(200, $this->invite());

        self::assertSame(['ended', 'invited'], $this->statuses());
        self::assertSame('ended', $this->row($gone)['status']);
        self::assertCount(1, $this->takenOut(), 'before the new invitation is out');
    }

    /**
     * venue.md §2.6 "A host who is gone": the host's studio page reads the invitations every 3 s while somebody is on air
     * (console_invites.js OPEN_POLL_MS) - its last read is the sign of a host in the studio. Without one for
     * StudioGuestsLeftAlone::ALONE_AFTER_MS the guest's own stage read ends them like a "Thank you": not their connection
     */
    public function testAGuestLeftAloneEndsOnceTheHostsStudioPageIsGone(): void
    {
        $inviteId = $this->onAir();

        $this->studioPageWatchesUntil(300);
        self::assertSame('joined', $this->row($inviteId)['status'], 'a host in the studio keeps them on air, however long');

        // The host's page closes at 300; the guest's page and Arthur's go on
        $this->guestAloneUntil(300 + 170);
        self::assertSame('joined', $this->row($inviteId)['status'], 'a reload, a laptop asleep for a moment, a hidden tab polling once a minute');
        self::assertSame([], $this->takenOut());

        $this->guestAloneUntil(300 + 200);
        $row = $this->row($inviteId);
        self::assertSame('ended', $row['status']);
        self::assertNull($row['connection_lost_at'], 'not their connection that was lost');
        self::assertCount(1, $this->takenOut(), 'off air at once, like after a Thank you');
        self::assertSame(['inviteId' => $inviteId, 'status' => 'ended'], $this->guestSees());

        $this->guestAloneUntil(300 + 260);
        self::assertCount(1, $this->takenOut(), 'once');
    }

    public function testNoHostOnTheStudioPageYetIsAloneToo(): void
    {
        $inviteId = $this->onAir();

        $this->guestAloneUntil(170);
        self::assertSame('joined', $this->row($inviteId)['status'], 'counted from the Join');
        $this->guestAloneUntil(200);
        self::assertSame('ended', $this->row($inviteId)['status'], 'invited from the console, nobody in the studio');
    }

    public function testOurOwnSilenceEndsNoGuestAlone(): void
    {
        $inviteId = $this->onAir();
        $this->studioPageWatchesUntil(30);

        // Nobody's heartbeat reaches us (redis-state or the server stuck) - only the guest's stage reads
        for ($second = 60; $second <= 900; $second += 30) {
            $this->passTo($second);
            $this->readStage();
        }

        self::assertSame('joined', $this->row($inviteId)['status'], 'a silence of everybody is ours');
        self::assertSame([], $this->takenOut());

        // Heartbeats come back: everybody - the host's page too - has the whole time again
        $this->guestAloneUntil(900 + 170);
        self::assertSame('joined', $this->row($inviteId)['status']);
        $this->guestAloneUntil(900 + 200);
        self::assertSame('ended', $this->row($inviteId)['status']);
    }

    /**
     * docs/TODO.md `venue-devices` (walk of #1014): "Use only this device" / "Use this device instead" moves the entry to
     * another device - the device before must not stay on air in the studio with its key. Its connection ends (the
     * studio participant deleted, as after a Thank you); the invitation stays, so the device that holds the entry now goes
     * back on air with its own key ("Go back to the studio")
     */
    public function testAnotherDeviceTakingTheEntryEndsTheOldDevicesStudioKey(): void
    {
        $inviteId = $this->onAir();

        $this->deviceReady(self::PHONE);
        self::assertSame([], $this->takenOut(), 'the device on air said it is ready again: nothing moved');

        $this->deviceReady('the-laptop');
        self::assertCount(1, $this->takenOut(), 'the phone\'s studio connection ends');
        self::assertSame('joined', $this->row($inviteId)['status'], 'still their invitation');

        self::postJson($this->browser, self::api(OnlineRoundsFixture::TOKEN_CONNECTED, 'video-token'), ['deviceId' => 'the-laptop', 'room' => 'studio', 'role' => 'camera']);
        self::assertResponseIsSuccessful();
        self::assertSame('joined', $this->row($inviteId)['status']);

        $this->deviceReady('the-laptop');
        self::assertCount(1, $this->takenOut(), 'once');
    }

    public function testAGuestRealtimeKitCouldNotTakeOutIsTriedAgain(): void
    {
        $inviteId = $this->onAir();
        $retry = $this->endedWhileRealtimeKitIsDown($inviteId);
        self::assertCount(1, $this->takenOut(), 'refused');

        // Still down: the queue's retries go on
        RealtimeKitHttpMock::queue(RealtimeKitHttpMock::answer([], 500));

        try {
            $this->handle($retry);
            self::fail('The queue must hear of the failure.');
        } catch (HandlerFailedException $failed) {
            self::assertInstanceOf(RealtimeKitRequestFailed::class, $failed->getPrevious());
        }

        $this->handle($retry);
        self::assertCount(3, $this->takenOut());
        self::assertSame(0, $this->browser->getContainer()->get(Connection::class)->fetchOne('SELECT COUNT(*) FROM live_video_member'));

        $this->handle($retry);
        self::assertCount(3, $this->takenOut(), 'done');
    }

    public function testAGuestInvitedAgainMeanwhileIsNotTakenOut(): void
    {
        $retry = $this->endedWhileRealtimeKitIsDown($this->onAir());
        $inviteId = $this->onAir();

        $this->handle($retry);
        self::assertSame([], $this->takenOut());
        self::assertSame('joined', $this->row($inviteId)['status']);

        // ... unless they are banned now
        $this->browser->getContainer()->get(MessageBusInterface::class)->dispatch(new BanFromLiveVideo(Uuid::uuid7()->toString(), self::EVENT, self::OLIVIA, PlayerFixture::PLAYER_ADMIN, null));
        $this->handle($retry);
        self::assertCount(1, $this->takenOut());
    }

    public function testOneOfTwoDevicesIsEnough(): void
    {
        $inviteId = $this->onAir();

        // The phone goes after a tablet came, and comes back: somebody was there all the time
        $this->beatsUntil(300);
        $this->beat('tablet');
        $this->beatsUntil(420, 'tablet');
        $this->beatsUntil(435, self::PHONE);
        self::assertSame(['joined', null], $this->hostsSee($inviteId));

        $this->hostsWatchUntil(498);
        self::assertSame(['ended', $this->msAt(435)], $this->hostsSee($inviteId), 'neither of them');
    }

    public function testAPageInAnotherRoundIsAPageToo(): void
    {
        $inviteId = $this->onAir();

        for ($second = 15; $second <= 300; $second += 15) {
            $this->passTo($second);
            $this->presence()->seen(self::EVENT, self::OLIVIA, self::PHONE, $this->msAt($second));
        }

        self::assertSame(['joined', null], $this->hostsSee($inviteId));
    }

    public function testAPresenceStoreThatKnowsNothingEndsNobody(): void
    {
        $inviteId = $this->onAir(beats: false);

        $this->passTo(3600);
        self::assertSame(['joined', null], $this->hostsSee($inviteId), 'redis-state was restarted: unknown is not gone');
        $this->beat();
        self::assertSame(['joined', null], $this->hostsSee($inviteId), 'the first beat it knows is no return');
    }

    public function testAGuestOfYesterdayIsGoneThoughNobodyRemembersTheirBeats(): void
    {
        $inviteId = $this->onAir(beats: false);

        // A beat is kept for six hours
        $this->passTo(6 * 3600 + 1);
        self::assertSame('ended', $this->guestSees()['status'] ?? null);
        self::assertSame(['joined', null], $this->hostsSee($inviteId), 'the first look: they have their seconds to come back');
        $this->hostsWatchUntil(6 * 3600 + 64);
        self::assertSame(['ended', $this->msAt(6 * 3600 + 1)], $this->hostsSee($inviteId), 'the first moment anything is known of');
    }

    #[DataProvider('provideOurSilences')]
    public function testASilenceOfOursEndsNobody(bool $hostsAreAnswered, bool $emptied): void
    {
        $olivia = $this->onAir();
        $arthur = $this->onAir(participant: self::ARTHUR);
        $this->bothBeatUntil(30);

        // 90 s without a heartbeat of anybody, their video goes on
        if ($hostsAreAnswered) {
            $this->hostsWatchUntil(120);
        } else {
            $this->passTo(120);
        }

        if ($emptied) {
            $this->presence()->forgetEverything();
        }

        self::assertSame(['joined', null], $this->hostsSee($olivia));
        $this->beat();
        self::assertSame(['joined', null], $this->hostsSee($olivia));
        self::assertSame(['joined', null], $this->hostsSee($arthur), 'their page did not beat again yet');

        // ... Arthur's comes back half a minute later
        $this->beatsUntil(150);
        $this->beat(participant: self::ARTHUR);

        for ($second = 165; $second <= 255; $second += 15) {
            $this->bothBeatUntil($second);
            self::assertSame(['joined', null], $this->hostsSee($olivia));
            self::assertSame(['joined', null], $this->hostsSee($arthur));
        }

        self::assertSame([], $this->takenOut());
    }

    /**
     * @return iterable<string, array{bool, bool}>
     */
    public static function provideOurSilences(): iterable
    {
        yield 'the whole site is stuck' => [false, false];
        yield 'only the heartbeats are' => [true, false];
        yield 'redis-state was restarted' => [false, true];
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testWhoDoesNotComeBackAfterASilenceOfOursIsGone(bool $emptied): void
    {
        $olivia = $this->onAir();
        $arthur = $this->onAir(participant: self::ARTHUR);
        $this->bothBeatUntil(30);
        $this->passTo(120);

        if ($emptied) {
            $this->presence()->forgetEverything();
        }

        $this->beatsUntil(180);
        self::assertSame(['joined', null], $this->hostsSee($arthur));

        $this->beatsUntil(195);
        // Emptied: nothing is known of before - they were there until the outage at the least, not only when they joined
        self::assertSame(['ended', $emptied ? $this->msAt(120) : $this->msAt(30)], $this->hostsSee($arthur));
        self::assertSame($emptied ? $this->at(120) : $this->at(30), $this->row($arthur)['on_air_to']);
        self::assertSame(['joined', null], $this->hostsSee($olivia));
        self::assertCount(1, $this->takenOut());
    }

    /**
     * Nobody else of the event is there: no beat of anybody says that it is their silence - the hosts' console does
     */
    public function testBothGuestsOfAnEventAreGoneWithinTheSameMinute(): void
    {
        $olivia = $this->onAir();
        $arthur = $this->onAir(participant: self::ARTHUR);
        $this->bothBeatUntil(30);
        $this->passTo(40);
        $this->beat(participant: self::ARTHUR);

        $this->hostsWatchUntil(160);
        self::assertSame(['joined', null], $this->hostsSee($olivia));
        self::assertSame(['joined', null], $this->hostsSee($arthur));
        $this->hostsWatchUntil(190);
        self::assertSame(['ended', $this->msAt(30)], $this->hostsSee($olivia));
        self::assertSame(['ended', $this->msAt(40)], $this->hostsSee($arthur));
        self::assertCount(2, $this->takenOut());
    }

    public function testTwoSilencesOfOursInOneRound(): void
    {
        $olivia = $this->onAir();
        $this->bothBeatUntil(30);

        // Olivia's page missed the moment between them
        $this->passTo(80);
        $this->beat(participant: self::ARTHUR);
        $this->passTo(130);
        $this->beat(participant: self::ARTHUR);
        self::assertSame(['joined', null], $this->hostsSee($olivia));
        $this->passTo(150);
        $this->bothBeatUntil(300);

        self::assertSame(['joined', null], $this->hostsSee($olivia));
        $this->askForTheStudio();
        self::assertResponseIsSuccessful();
    }

    /**
     * The guest is invited, joins and gets their key - second 0
     */
    private function onAir(bool $beats = true, string $participant = self::OLIVIA): string
    {
        if ($beats) {
            $this->beat(participant: $participant);
        }

        self::assertSame(200, $this->invite($participant));
        $invite = ['id' => $this->lastInviteId];
        self::assertIsString($invite['id']);
        self::postJson($this->browser, self::api(self::tokenOf($participant), 'studio-invites/' . $invite['id']), ['answer' => 'join']);
        self::assertResponseIsSuccessful();
        $this->askForTheStudio($participant);
        self::assertResponseIsSuccessful();
        RealtimeKitHttpMock::reset();

        return $invite['id'];
    }

    /**
     * "Thank you" while RealtimeKit answers 500
     */
    private function endedWhileRealtimeKitIsDown(string $inviteId): RetryLiveVideoRemoval
    {
        RealtimeKitHttpMock::queue(RealtimeKitHttpMock::answer([], 500));
        $this->browser->request('POST', '/en/online-rounds/' . self::ROUND . '/studio-invites/' . $inviteId . '/end', server: self::JSON_REQUEST, content: '{}');
        self::assertResponseIsSuccessful();
        self::assertSame('ended', $this->row($inviteId)['status']);

        $queue = $this->browser->getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $queue);
        $retries = array_values(array_filter(array_map(static fn (Envelope $envelope): object => $envelope->getMessage(), $queue->getSent()), static fn (object $message): bool => $message instanceof RetryLiveVideoRemoval));
        self::assertCount(1, $retries);

        return $retries[0];
    }

    /**
     * As the worker does
     */
    private function handle(RetryLiveVideoRemoval $retry): void
    {
        $this->browser->getContainer()->get(MessageBusInterface::class)->dispatch(new Envelope($retry, [new ReceivedStamp('async')]));
    }

    /**
     * An invitation as the retired console's invite made one (OnlineStudioInviteController before
     * design/stage-and-broadcast.md §10 A3): a gone guest of the participant's latest one ended first, then InviteToStudio -
     * 200, or 409 for a refusal. Invitations of before the deploy still end this way
     */
    private function invite(string $participant = self::OLIVIA): int
    {
        $container = $this->browser->getContainer();
        $latest = $container->get(StudioInviteRepository::class)->latestOf(self::ROUND, $participant);

        if ($latest !== null) {
            $container->get(LostStudioGuests::class)->endIfLost($latest);
        }

        try {
            $invite = $container->get(MessageBusInterface::class)->dispatch(new InviteToStudio(
                competitionId: self::EVENT,
                roundId: self::ROUND,
                participantId: $participant,
                actingPlayerId: PlayerFixture::PLAYER_ADMIN,
            ))->last(HandledStamp::class)?->getResult();
        } catch (StudioInviteRefused) {
            return 409;
        } catch (HandlerFailedException $failed) {
            if ($failed->getPrevious() instanceof StudioInviteRefused) {
                return 409;
            }

            throw $failed;
        }

        self::assertInstanceOf(StudioInvite::class, $invite);
        $container->get(StudioLiveUpdates::class)->invited($invite);
        $this->lastInviteId = $invite->id->toString();

        return 200;
    }

    private function askForTheStudio(string $participant = self::OLIVIA): void
    {
        self::postJson($this->browser, self::api(self::tokenOf($participant), 'video-token'), [
            'deviceId' => self::PHONE,
            'room' => 'studio',
            // Arthur set no camera device up
            'role' => $participant === self::ARTHUR ? 'screen' : 'camera',
        ]);
    }

    /**
     * @return array{mixed, mixed} the invitation's status and since when its guest is lost, as the console reads it
     */
    private function hostsSee(string $inviteId): array
    {
        $this->browser->request('GET', self::STUDIO, server: ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseIsSuccessful();
        $invites = self::json($this->browser)['invites'] ?? null;
        self::assertIsArray($invites);
        $invite = array_column($invites, null, 'id')[$inviteId] ?? null;
        self::assertIsArray($invite);
        self::assertArrayHasKey('connectionLostAtMs', $invite, 'always said: the page keeps what it knew otherwise');

        return [$invite['status'], $invite['connectionLostAtMs']];
    }

    /**
     * @return array<mixed>
     */
    private function guestSees(): array
    {
        $this->browser->request('GET', self::api(OnlineRoundsFixture::TOKEN_CONNECTED, 'state'));
        self::assertResponseIsSuccessful();
        $studio = self::json($this->browser)['studio'] ?? null;
        self::assertIsArray($studio);

        return $studio;
    }

    private function beat(string $deviceId = self::PHONE, string $participant = self::OLIVIA): void
    {
        self::postJson($this->browser, self::api(self::tokenOf($participant), 'heartbeat'), ['deviceId' => $deviceId]);
        self::assertResponseIsSuccessful();
    }

    /**
     * A page beats every 15 s from now until then
     */
    private function beatsUntil(int $second, string $deviceId = self::PHONE): void
    {
        $this->beat($deviceId);

        for ($next = $this->second() + 15; $next <= $second; $next += 15) {
            $this->passTo($next);
            $this->beat($deviceId);
        }
    }

    private function bothBeatUntil(int $second): void
    {
        $this->beat();
        $this->beat(participant: self::ARTHUR);

        for ($next = $this->second() + 15; $next <= $second; $next += 15) {
            $this->passTo($next);
            $this->beat();
            $this->beat(participant: self::ARTHUR);
        }
    }

    /**
     * Arthur's page is open all the time: whose silence it is, is certain
     */
    private function somebodyElseUntil(int $second): void
    {
        do {
            $this->beat(participant: self::ARTHUR);
            $this->passTo(min($second, $this->second() + 15));
        } while ($this->second() < $second);

        $this->beat(participant: self::ARTHUR);
    }

    /**
     * The hosts' console reads the invitations - at its slowest, every 20 s (console_invites.js IDLE_POLL_MS)
     */
    private function hostsWatchUntil(int $second): void
    {
        while ($this->second() < $second) {
            $this->passTo(min($second, $this->second() + 20));
            $this->browser->request('GET', self::STUDIO, server: ['HTTP_ACCEPT' => 'application/json']);
            self::assertResponseIsSuccessful();
        }
    }

    /**
     * The host's studio page reads the invitations (its own address: `?page=studio`), the guest's page beats and reads the
     * stage, Arthur's page beats - every 15 s from now until then
     */
    private function studioPageWatchesUntil(int $second): void
    {
        while (true) {
            $this->browser->request('GET', self::STUDIO . '?page=studio', server: ['HTTP_ACCEPT' => 'application/json']);
            self::assertResponseIsSuccessful();
            $this->beat();
            $this->beat(participant: self::ARTHUR);
            $this->readStage();

            if ($this->second() >= $second) {
                return;
            }

            $this->passTo(min($second, $this->second() + 15));
        }
    }

    /**
     * No host's page: the guest's page beats and reads the stage, Arthur's page beats - every 15 s until then
     */
    private function guestAloneUntil(int $second): void
    {
        do {
            $this->passTo(min($second, $this->second() + 15));
            $this->beat();
            $this->beat(participant: self::ARTHUR);
            $this->readStage();
        } while ($this->second() < $second);
    }

    /**
     * The guest's stage panel reads the stage (every 30 s at the slowest, assets/online/stage_panel.js)
     */
    private function readStage(): void
    {
        $this->browser->request('GET', self::api(OnlineRoundsFixture::TOKEN_CONNECTED, 'stage'));
        self::assertResponseIsSuccessful();
    }

    private function deviceReady(string $deviceId): void
    {
        self::postJson($this->browser, self::api(OnlineRoundsFixture::TOKEN_CONNECTED, 'events'), [
            'deviceId' => $deviceId,
            'events' => [['id' => Uuid::uuid7()->toString(), 'type' => 'device.ready', 'clientMs' => RoundClock::milliseconds($this->clock()->now()), 'roundId' => self::ROUND, 'data' => (object) []]],
        ]);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('"refused":[]', (string) $this->browser->getResponse()->getContent());
    }

    private static function tokenOf(string $participant): string
    {
        return $participant === self::ARTHUR ? OnlineRoundsFixture::TOKEN_ANONYMOUS : OnlineRoundsFixture::TOKEN_CONNECTED;
    }

    private function passTo(int $second): void
    {
        $clock = $this->clock();
        self::assertInstanceOf(MockClock::class, $clock);
        $clock->modify('+' . ($second - $this->second()) . ' seconds');
    }

    private function clock(): ClockInterface
    {
        return $this->browser->getContainer()->get(ClockInterface::class);
    }

    private function second(): int
    {
        return intdiv(RoundClock::milliseconds($this->clock()->now()) - self::nowMs(), 1000);
    }

    private function msAt(int $second): int
    {
        return self::nowMs() + $second * 1000;
    }

    private function at(int $second): string
    {
        return TestClock::now()->modify('+' . $second . ' seconds')->format('Y-m-d H:i:s');
    }

    private function presence(): InMemoryOnlinePresence
    {
        return $this->browser->getContainer()->get(InMemoryOnlinePresence::class);
    }

    /**
     * @return list<string> the participants deleted at RealtimeKit
     */
    private function takenOut(): array
    {
        return array_values(array_map(
            static fn (array $request): string => $request['url'],
            array_filter(RealtimeKitHttpMock::requests(), static fn (array $request): bool => $request['method'] === 'DELETE'),
        ));
    }

    /**
     * @return list<mixed> oldest first
     */
    private function statuses(): array
    {
        return $this->browser->getContainer()->get(Connection::class)->fetchFirstColumn('SELECT status FROM studio_invite ORDER BY invited_at, id');
    }

    /**
     * @return array<string, mixed>
     */
    private function row(string $inviteId): array
    {
        $row = $this->browser->getContainer()->get(Connection::class)->fetchAssociative('SELECT * FROM studio_invite WHERE id = :id', ['id' => $inviteId]);
        self::assertIsArray($row);

        return $row;
    }
}
