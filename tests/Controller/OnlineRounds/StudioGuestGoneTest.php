<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\OnlineRounds;

use Doctrine\DBAL\Connection;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Message\EndLostStudioGuests;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlinePresence;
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
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * A studio guest who closed the page, lost the network or whose phone died (venue.md §2.6 "A guest who is gone"): off air
 * by themselves once no device of their link beat for OnlinePresence::GONE_AFTER_MS - whoever looks next ends it (the
 * hosts' read, the next invitation, the guest's own key) -, and back only with a new invitation. A short drop changes
 * nothing. Moments are seconds after the guest joined.
 */
final class StudioGuestGoneTest extends WebTestCase
{
    use CompeteApiRequests;
    use LiveVideoTesting;

    private const string EVENT = OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP;
    private const string ROUND = OnlineRoundsFixture::ROUND_ONLINE_SOLO;
    private const string OLIVIA = OnlineRoundsFixture::PARTICIPANT_CONNECTED;
    private const string PHONE = OnlineRoundsFixture::DEVICE_CONNECTED;
    private const string STUDIO = '/en/online-rounds/' . self::ROUND . '/studio';

    private KernelBrowser $browser;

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
        $this->passTo(90);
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

    public function testAGuestWhoIsGoneEndsOnceAHostLooks(): void
    {
        $inviteId = $this->onAir();
        $this->beatsUntil(30);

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
        $this->passTo(300);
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
        $this->passTo(120);
        $this->beatsUntil(150);

        self::assertSame(['ended', $this->msAt(30)], $this->hostsSee($inviteId));
        self::assertCount(1, $this->takenOut());
    }

    public function testTheHostInvitesAgainAtOnce(): void
    {
        $gone = $this->onAir();
        $this->passTo(63);

        self::assertSame(200, $this->invite());

        self::assertSame(['ended', 'invited'], $this->statuses());
        self::assertSame('ended', $this->row($gone)['status']);
        self::assertCount(1, $this->takenOut(), 'before the new invitation is out');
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

        $this->passTo(498);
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

        $other = $this->onAirAgain();
        $this->passTo(3600 + 7 * 3600);
        self::assertSame('ended', $this->hostsSee($other)[0], 'nothing for hours: gone');
    }

    private function onAirAgain(): string
    {
        self::assertSame('joined', $this->statuses()[0]);
        $id = $this->browser->getContainer()->get(Connection::class)->fetchOne('SELECT id FROM studio_invite');
        self::assertIsString($id);

        return $id;
    }

    /**
     * Olivia is invited, joins and gets her key - second 0
     */
    private function onAir(bool $beats = true): string
    {
        if ($beats) {
            $this->beat();
        }

        self::assertSame(200, $this->invite());
        $invite = self::json($this->browser)['invite'] ?? null;
        self::assertIsArray($invite);
        self::assertIsString($invite['id']);
        self::postJson($this->browser, self::api(OnlineRoundsFixture::TOKEN_CONNECTED, 'studio-invites/' . $invite['id']), ['answer' => 'join']);
        self::assertResponseIsSuccessful();
        $this->askForTheStudio();
        self::assertResponseIsSuccessful();
        RealtimeKitHttpMock::reset();

        return $invite['id'];
    }

    private function invite(): int
    {
        $this->browser->request('POST', '/en/online-rounds/' . self::ROUND . '/studio-invites', server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_ORIGIN' => 'http://localhost',
            'HTTP_REFERER' => 'http://localhost/',
            'HTTP_X_CSRF_TOKEN' => 'csrf-token',
        ], content: json_encode(['participantId' => self::OLIVIA], JSON_THROW_ON_ERROR));

        return $this->browser->getResponse()->getStatusCode();
    }

    private function askForTheStudio(): void
    {
        self::postJson($this->browser, self::api(OnlineRoundsFixture::TOKEN_CONNECTED, 'video-token'), ['deviceId' => self::PHONE, 'room' => 'studio']);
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
        self::assertCount(1, $invites);
        self::assertIsArray($invites[0]);
        self::assertSame($inviteId, $invites[0]['id']);
        self::assertArrayHasKey('connectionLostAtMs', $invites[0], 'always said: the page keeps what it knew otherwise');

        return [$invites[0]['status'], $invites[0]['connectionLostAtMs']];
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

    private function beat(string $deviceId = self::PHONE): void
    {
        self::postJson($this->browser, self::api(OnlineRoundsFixture::TOKEN_CONNECTED, 'heartbeat'), ['deviceId' => $deviceId]);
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

    private function presence(): OnlinePresence
    {
        return $this->browser->getContainer()->get(OnlinePresence::class);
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
