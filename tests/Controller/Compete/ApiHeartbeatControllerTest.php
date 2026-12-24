<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Compete;

use SpeedPuzzling\Web\Tests\TestClock;
use Doctrine\ORM\EntityManagerInterface;
use SpeedPuzzling\Web\Entity\CompetitionParticipant;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Message\ScheduleRoundStart;
use SpeedPuzzling\Web\Message\UpdateOnlineRoundSettings;
use SpeedPuzzling\Web\Repository\OnlineRoundRepository;
use SpeedPuzzling\Web\Services\OnlineRounds\InMemoryOnlinePresence;
use SpeedPuzzling\Web\Services\RoundStopwatchLiveUpdates;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineAccessLight;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineRoundPuzzle;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineRoundSettingsLiveUpdates;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\LiveVideoTesting;
use SpeedPuzzling\Web\Tests\OnlineAccessLightOnItsOwnCache;
use SpeedPuzzling\Web\Tests\QueryCountAssertions;
use SpeedPuzzling\Web\Tests\TestDouble\InMemoryStudioInviteSignal;
use SpeedPuzzling\Web\Value\OnlineDetectionMode;
use SpeedPuzzling\Web\Value\OnlineMissingPieceRule;
use SpeedPuzzling\Web\Value\OnlineParticipantSettings;
use SpeedPuzzling\Web\Value\OnlineUnfinishedMeasure;
use SpeedPuzzling\Web\Value\RoundClock;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Contracts\Cache\CacheInterface;

/**
 * `POST /api/compete/{token}/heartbeat` - presence, a clock sample, the hint to fetch the state again, the takeover
 * (README §5.3, §5.4, §5.6) and, while live video is available, the open invitation to the studio (contract
 * phase-1b.md §4). The hint has two hashes: the round clock's and the round's online timing settings' (stream SP) - a
 * saved change shows in the next beat. Never Postgres once the link is cached.
 */
final class ApiHeartbeatControllerTest extends WebTestCase
{
    use CompeteApiRequests;
    use LiveVideoTesting;
    use OnlineAccessLightOnItsOwnCache;
    use QueryCountAssertions;

    private const string NOT_ENTERED_TOKEN = 'NoraNotEnteredToken222';

    private KernelBrowser $browser;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        self::forgetCachedAccess($this->browser, self::NOT_ENTERED_TOKEN);
        self::resetLiveVideoDoubles();
    }

    protected function tearDown(): void
    {
        $this->restoreLiveVideo();

        parent::tearDown();
    }

    public function testABeatIsThePresenceOfTheParticipantInTheirRound(): void
    {
        $before = self::nowMs();
        self::postJson($this->browser, self::api(OnlineRoundsFixture::TOKEN_CONNECTED, 'heartbeat'), self::beat(OnlineRoundsFixture::DEVICE_CONNECTED));

        self::assertResponseIsSuccessful();
        self::assertPrivateNoStore($this->browser);
        self::assertNoCookie($this->browser);

        $answer = self::json($this->browser);
        self::assertSame(['serverNowMs', 'stateHash', 'settingsHash', 'roundId', 'takenOverBy', 'clock', 'studioInviteId'], array_keys($answer));
        self::assertIsInt($answer['serverNowMs']);
        self::assertSame($before, $answer['serverNowMs']);
        self::assertSame($this->roundStateHash(), $answer['stateHash']);
        self::assertSame($this->settingsHash(), $answer['settingsHash']);
        self::assertSame(OnlineRoundsFixture::ROUND_ONLINE_SOLO, $answer['roundId']);
        // The device holding the entry itself
        self::assertNull($answer['takenOverBy']);
        // Not invited to the studio
        self::assertNull($answer['studioInviteId']);

        $presence = $this->presence();
        self::assertSame([OnlineRoundsFixture::PARTICIPANT_CONNECTED], array_keys($presence));
        $beat = $presence[OnlineRoundsFixture::PARTICIPANT_CONNECTED];
        self::assertSame(OnlineRoundsFixture::DEVICE_CONNECTED, $beat['deviceId']);
        self::assertSame(['ok' => true, 'w' => 1920, 'h' => 1080, 'fps' => 30.0], $beat['camera']);
        self::assertSame(['offsetMs' => -12.5, 'rttMs' => 38.0], $beat['clock']);
        self::assertSame(['events' => 0, 'media' => 2], $beat['outbox']);
        self::assertIsInt($beat['lastSeenMs']);
        self::assertSame($before, $beat['lastSeenMs']);
    }

    public function testAnotherDeviceHearsWhichOneHoldsTheEntry(): void
    {
        self::postJson($this->browser, self::api(OnlineRoundsFixture::TOKEN_CONNECTED, 'heartbeat'), self::beat('laptop-second-screen'));

        self::assertResponseIsSuccessful();
        self::assertSame(OnlineRoundsFixture::DEVICE_CONNECTED, self::json($this->browser)['takenOverBy']);
    }

    /**
     * The control room shows the device holding the entry: a beat of another device on the same link (a laptop that
     * never got ready, with its camera off) is kept apart - it never overwrites the holder's presence
     */
    public function testABeatOfAnotherDeviceNeverOverwritesTheHoldersPresence(): void
    {
        // One kernel for both phones - the presence double lives in it
        $this->browser->disableReboot();
        self::postJson($this->browser, self::api(OnlineRoundsFixture::TOKEN_CONNECTED, 'heartbeat'), self::beat(OnlineRoundsFixture::DEVICE_CONNECTED));
        $holder = $this->presence()[OnlineRoundsFixture::PARTICIPANT_CONNECTED];

        self::postJson($this->browser, self::api(OnlineRoundsFixture::TOKEN_CONNECTED, 'heartbeat'), [
            ...self::beat('laptop-second-screen'),
            'visible' => false,
            'camera' => ['ok' => false, 'w' => null, 'h' => null, 'fps' => null],
        ]);
        self::assertResponseIsSuccessful();
        self::assertSame(OnlineRoundsFixture::DEVICE_CONNECTED, self::json($this->browser)['takenOverBy']);

        $beat = $this->presence()[OnlineRoundsFixture::PARTICIPANT_CONNECTED];
        $otherDevice = $beat['otherDevice'] ?? null;
        unset($beat['otherDevice']);
        self::assertSame($holder, $beat, 'the holder\'s camera, visibility and last beat as they were');
        self::assertIsArray($otherDevice);
        self::assertSame('laptop-second-screen', $otherDevice['deviceId']);
        self::assertIsInt($otherDevice['lastSeenMs']);
    }

    public function testAPhoneBeforeItsFirstEventIsHeldByNobody(): void
    {
        self::postJson($this->browser, self::api(OnlineRoundsFixture::TOKEN_ANONYMOUS, 'heartbeat'), self::beat('phone-a'));

        self::assertResponseIsSuccessful();
        $answer = self::json($this->browser);
        self::assertNull($answer['takenOverBy']);
        self::assertSame(OnlineRoundsFixture::ROUND_ONLINE_SOLO, $answer['roundId']);
        self::assertArrayHasKey(OnlineRoundsFixture::PARTICIPANT_ANONYMOUS, $this->presence());
    }

    /**
     * A participant not entered in the round is nobody the round's control room waits for - the answer still helps
     */
    public function testAParticipantNotEnteredInTheRoundLeavesNoPresence(): void
    {
        $entityManager = $this->browser->getContainer()->get(EntityManagerInterface::class);
        $participant = $entityManager->find(CompetitionParticipant::class, OnlineRoundsFixture::PARTICIPANT_WITHOUT_TOKEN);
        self::assertNotNull($participant);
        $participant->assignOnlineToken(self::NOT_ENTERED_TOKEN, TestClock::now());
        $entityManager->flush();

        self::postJson($this->browser, self::api(self::NOT_ENTERED_TOKEN, 'heartbeat'), self::beat('phone-n'));

        self::assertResponseIsSuccessful();
        $answer = self::json($this->browser);
        self::assertSame(OnlineRoundsFixture::ROUND_ONLINE_SOLO, $answer['roundId']);
        self::assertSame($this->roundStateHash(), $answer['stateHash']);
        self::assertSame([], $this->presence());
        // The event still knows their page is open: a camera or a voice of theirs in the lounge stays
        self::assertSame(
            ['phone-n'],
            array_keys($this->browser->getContainer()->get(InMemoryOnlinePresence::class)->devicesOfPeople(
                OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP,
                [OnlineRoundsFixture::PARTICIPANT_WITHOUT_TOKEN],
            )[OnlineRoundsFixture::PARTICIPANT_WITHOUT_TOKEN] ?? []),
        );
    }

    /**
     * A start reaches a phone with its next beat even when the push was lost: the answer carries the round's clock, told
     * right after the commit (RoundStopwatchLiveUpdates) - no cache is waited for (start-precision.md)
     */
    public function testTheNextBeatAfterAStartCarriesIt(): void
    {
        $this->browser->disableReboot();
        self::postJson($this->browser, self::api(OnlineRoundsFixture::TOKEN_ANONYMOUS, 'heartbeat'), self::beat('phone-a'));
        $before = self::json($this->browser);
        self::assertIsArray($before['clock']);
        self::assertNull($before['clock']['startedAtMs']);

        $container = $this->browser->getContainer();
        $startsAt = TestClock::now()->modify('+10 seconds');
        $container->get(MessageBusInterface::class)->dispatch(new ScheduleRoundStart(OnlineRoundsFixture::ROUND_ONLINE_SOLO, $startsAt, PlayerFixture::PLAYER_ADMIN));
        $container->get(RoundStopwatchLiveUpdates::class)->stopwatchChanged(OnlineRoundsFixture::ROUND_ONLINE_SOLO);

        self::postJson($this->browser, self::api(OnlineRoundsFixture::TOKEN_ANONYMOUS, 'heartbeat'), self::beat('phone-a'));
        $after = self::json($this->browser);
        self::assertNotSame($before['stateHash'], $after['stateHash']);
        self::assertIsArray($after['clock']);
        self::assertSame(OnlineRoundsFixture::ROUND_ONLINE_SOLO, $after['clock']['roundId']);
        self::assertSame($startsAt->getTimestamp() * 1000, $after['clock']['startedAtMs']);
        self::assertSame(self::nowMs(), $after['clock']['asOfMs']);
    }

    public function testTheHashFollowsTheRoundsClock(): void
    {
        self::postJson($this->browser, self::api(OnlineRoundsFixture::TOKEN_ANONYMOUS, 'heartbeat'), self::beat('phone-a'));
        $waiting = self::json($this->browser)['stateHash'];

        $entityManager = $this->browser->getContainer()->get(EntityManagerInterface::class);
        $round = $entityManager->find(CompetitionRound::class, OnlineRoundsFixture::ROUND_ONLINE_SOLO);
        self::assertNotNull($round);
        $round->startStopwatch(TestClock::now()->modify('+10 seconds'));
        $entityManager->flush();
        // The round's hash is shared for ROUND_HASH_TTL_SECONDS - not waited for here
        $this->browser->getContainer()->get(CacheInterface::class)->delete(OnlineAccessLight::ROUND_HASH_KEY_PREFIX . OnlineRoundsFixture::ROUND_ONLINE_SOLO);

        self::postJson($this->browser, self::api(OnlineRoundsFixture::TOKEN_ANONYMOUS, 'heartbeat'), self::beat('phone-a'));

        $scheduled = self::json($this->browser)['stateHash'];
        self::assertNotSame($waiting, $scheduled);
        self::assertSame($this->participantHash($round), $scheduled);
    }

    /**
     * The organiser saves the round's online timing settings: once the save is told (OnlineRoundSettingsLiveUpdates,
     * after the commit) the next beat names the new settings hash - the one the state carries - and the clock's hash
     * stays. A setting no phone uses changes nothing.
     */
    public function testTheSettingsHashFollowsASavedChange(): void
    {
        $this->browser->disableReboot();
        self::postJson($this->browser, self::api(OnlineRoundsFixture::TOKEN_ANONYMOUS, 'heartbeat'), self::beat('phone-a'));
        $before = self::json($this->browser);

        $this->saveSettings(videoEnabled: true, detectionMode: OnlineDetectionMode::Shadow);
        self::postJson($this->browser, self::api(OnlineRoundsFixture::TOKEN_ANONYMOUS, 'heartbeat'), self::beat('phone-a'));
        $after = self::json($this->browser);

        self::assertSame($before['stateHash'], $after['stateHash'], 'the clock did not change');
        self::assertIsString($after['settingsHash']);
        self::assertNotSame($before['settingsHash'], $after['settingsHash']);

        $this->browser->request('GET', self::api(OnlineRoundsFixture::TOKEN_ANONYMOUS, 'state'));
        $round = self::json($this->browser)['round'];
        self::assertIsArray($round);
        self::assertSame($after['settingsHash'], $round['settingsHash'], 'the phone that fetched its state holds the same hash');

        // The missing-piece rule: nothing a phone shows - the same hash
        $this->saveSettings(videoEnabled: true, detectionMode: OnlineDetectionMode::Shadow, missingPieceRule: OnlineMissingPieceRule::PenaltyFiveSeconds);
        self::postJson($this->browser, self::api(OnlineRoundsFixture::TOKEN_ANONYMOUS, 'heartbeat'), self::beat('phone-a'));
        self::assertSame($after['settingsHash'], self::json($this->browser)['settingsHash']);
    }

    /**
     * Postgres is asked once a minute per link at most - a heartbeat of a cached link costs no statement, with an
     * invitation to the studio open too (its signal is in redis-state)
     */
    public function testAHeartbeatCostsNoStatementOnceTheLinkIsKnown(): void
    {
        $this->browser = self::clientWithLightOnItsOwnCache();
        (new InMemoryStudioInviteSignal())->raise(OnlineRoundsFixture::ROUND_ONLINE_SOLO, OnlineRoundsFixture::PARTICIPANT_CONNECTED, '018d0060-0000-7000-8000-000000000001', 120);
        $this->startCountingQueries($this->browser);
        self::postJson($this->browser, self::api(OnlineRoundsFixture::TOKEN_CONNECTED, 'heartbeat'), self::beat(OnlineRoundsFixture::DEVICE_CONNECTED));
        self::assertResponseIsSuccessful();
        // The link, the competition's online rounds (the round's clock comes with them), the entry, the online entry - and
        // the round's puzzle as the public sees it, for the state hash (the puzzle at GO, join-link.md §3.5) - and the
        // event's "Allow spectators" for the settings hash (the phone's link to "Watch the stage", venue-parts.md §3 "As built: S")
        self::assertCount(6, $this->executedSql($this->browser), 'A heartbeat of a link not cached yet');

        $this->startCountingQueries($this->browser);
        self::postJson($this->browser, self::api(OnlineRoundsFixture::TOKEN_CONNECTED, 'heartbeat'), [...self::beat(OnlineRoundsFixture::DEVICE_CONNECTED), 'connection' => ['id' => 'hall-1', 'sinceMs' => 5_000]]);
        self::assertResponseIsSuccessful();
        self::assertSame(
            'hall-1',
            $this->browser->getContainer()->get(InMemoryOnlinePresence::class)->devicesOfPeople(
                OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP,
                [OnlineRoundsFixture::PARTICIPANT_CONNECTED],
            )[OnlineRoundsFixture::PARTICIPANT_CONNECTED][OnlineRoundsFixture::DEVICE_CONNECTED]['connection'] ?? null,
            'kept beside its device',
        );
        self::assertSame([], $this->executedSql($this->browser), 'A heartbeat of a cached link never touches Postgres');
        self::assertSame('018d0060-0000-7000-8000-000000000001', self::json($this->browser)['studioInviteId']);
    }

    /**
     * A data message the phone missed costs nothing: its next beat names the invitation waiting for its answer - only
     * its own, only while it waits
     */
    public function testTheBeatCarriesTheOpenInvitationToTheStudio(): void
    {
        $signal = new InMemoryStudioInviteSignal();
        $signal->raise(OnlineRoundsFixture::ROUND_ONLINE_SOLO, OnlineRoundsFixture::PARTICIPANT_CONNECTED, '018d0060-0000-7000-8000-000000000001', 120);

        self::postJson($this->browser, self::api(OnlineRoundsFixture::TOKEN_CONNECTED, 'heartbeat'), self::beat(OnlineRoundsFixture::DEVICE_CONNECTED));
        self::assertSame('018d0060-0000-7000-8000-000000000001', self::json($this->browser)['studioInviteId']);

        // Arthur has none
        self::postJson($this->browser, self::api(OnlineRoundsFixture::TOKEN_ANONYMOUS, 'heartbeat'), self::beat('phone-a'));
        self::assertNull(self::json($this->browser)['studioInviteId']);

        // Answered or ended: gone
        $signal->clear(OnlineRoundsFixture::ROUND_ONLINE_SOLO, OnlineRoundsFixture::PARTICIPANT_CONNECTED, '018d0060-0000-7000-8000-000000000001');
        self::postJson($this->browser, self::api(OnlineRoundsFixture::TOKEN_CONNECTED, 'heartbeat'), self::beat(OnlineRoundsFixture::DEVICE_CONNECTED));
        self::assertNull(self::json($this->browser)['studioInviteId']);
    }

    /**
     * No media server (production until it has one): the answer is exactly what it was before live video
     */
    public function testWithoutAMediaServerTheBeatIsAsBeforeLiveVideo(): void
    {
        self::ensureKernelShutdown();
        $this->turnLiveVideoOff();
        $this->browser = self::createClient();
        (new InMemoryStudioInviteSignal())->raise(OnlineRoundsFixture::ROUND_ONLINE_SOLO, OnlineRoundsFixture::PARTICIPANT_CONNECTED, '018d0060-0000-7000-8000-000000000001', 120);

        self::postJson($this->browser, self::api(OnlineRoundsFixture::TOKEN_CONNECTED, 'heartbeat'), self::beat(OnlineRoundsFixture::DEVICE_CONNECTED));

        self::assertResponseIsSuccessful();
        self::assertSame(['serverNowMs', 'stateHash', 'settingsHash', 'roundId', 'takenOverBy', 'clock'], array_keys(self::json($this->browser)));
    }

    public function testRefusals(): void
    {
        self::postJson($this->browser, self::api('NoSuchLinkAnywhere2222', 'heartbeat'), self::beat('phone-a'));
        self::assertRefused($this->browser, 404, 'unknown_link');

        self::postJson($this->browser, self::api(OnlineRoundsFixture::TOKEN_CONNECTED, 'heartbeat'), ['visible' => true]);
        self::assertRefused($this->browser, 422, 'invalid_fields');

        self::postJson($this->browser, self::api(OnlineRoundsFixture::TOKEN_CONNECTED, 'heartbeat'), [1, 2, 3]);
        self::assertRefused($this->browser, 400, 'invalid_json');

        $this->browser->request('POST', self::api(OnlineRoundsFixture::TOKEN_CONNECTED, 'heartbeat'), content: '{"deviceId": ');
        self::assertRefused($this->browser, 400, 'invalid_json');
    }

    /**
     * A client whose OnlineAccessLight keeps its own entries in a cache of the test's own (OnlineAccessLightOnItsOwnCache):
     * on the shared one on disk the round's hashes are kept for 2 s counted in whole seconds, and now and then they had
     * ended before the next beat - which then read the round again. The client keeps its kernel, so every request of the
     * test uses this one.
     */
    private static function clientWithLightOnItsOwnCache(): KernelBrowser
    {
        self::ensureKernelShutdown();
        $browser = self::createClient();
        $container = $browser->getContainer();
        $container->set(OnlineAccessLight::class, self::lightOn($container, self::lightCache($container)));
        self::forgetCachedAccess($browser, self::NOT_ENTERED_TOKEN);

        return $browser;
    }

    /**
     * @return array<string, mixed>
     */
    private static function beat(string $deviceId): array
    {
        return [
            'deviceId' => $deviceId,
            'roundId' => OnlineRoundsFixture::ROUND_ONLINE_SOLO,
            'visible' => true,
            'camera' => ['ok' => true, 'w' => 1920, 'h' => 1080, 'fps' => 30],
            'detector' => ['ok' => false, 'fps' => null, 'mode' => 'off'],
            'clock' => ['offsetMs' => -12.5, 'rttMs' => 38],
            'outbox' => ['events' => 0, 'media' => 2],
        ];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function presence(): array
    {
        $presence = $this->browser->getContainer()->get(InMemoryOnlinePresence::class);

        return $presence->forRound(OnlineRoundsFixture::ROUND_ONLINE_SOLO);
    }

    private function saveSettings(bool $videoEnabled, OnlineDetectionMode $detectionMode, OnlineMissingPieceRule $missingPieceRule = OnlineMissingPieceRule::CompleteRequired): void
    {
        $container = $this->browser->getContainer();
        $container->get(MessageBusInterface::class)->dispatch(new UpdateOnlineRoundSettings(
            roundId: OnlineRoundsFixture::ROUND_ONLINE_SOLO,
            detectionMode: $detectionMode,
            videoEnabled: $videoEnabled,
            participantsSeeEachOther: false,
            studioEnabled: false,
            recordingEnabled: false,
            unfinishedMeasure: OnlineUnfinishedMeasure::PiecesLeft,
            missingPieceRule: $missingPieceRule,
        ));
        // What the settings page does once the dispatch returned
        $container->get(OnlineRoundSettingsLiveUpdates::class)->settingsChanged(OnlineRoundsFixture::ROUND_ONLINE_SOLO);
    }

    private function settingsHash(): string
    {
        return OnlineParticipantSettings::of($this->browser->getContainer()->get(OnlineRoundRepository::class)->get(OnlineRoundsFixture::ONLINE_ROUND_SOLO))->hash();
    }

    private function roundStateHash(): string
    {
        $round = $this->browser->getContainer()->get(EntityManagerInterface::class)->find(CompetitionRound::class, OnlineRoundsFixture::ROUND_ONLINE_SOLO);
        self::assertNotNull($round);

        return $this->participantHash($round);
    }

    /**
     * The clock's hash with the round's shown puzzle folded in (the puzzle at GO, join-link.md §3.5 - the fixture round
     * shows its one puzzle)
     */
    private function participantHash(CompetitionRound $round): string
    {
        $now = TestClock::now();

        return $this->browser->getContainer()->get(OnlineRoundPuzzle::class)
            ->forRound($round->id->toString(), $now)
            ->stateHash(RoundClock::fromRound($round, $now)->stateHash());
    }
}
