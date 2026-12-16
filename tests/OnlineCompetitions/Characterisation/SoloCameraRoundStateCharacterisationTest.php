<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\OnlineCompetitions\Characterisation;

use Doctrine\DBAL\Connection;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Tests\Controller\Compete\CompeteApiRequests;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\LiveVideoTesting;
use SpeedPuzzling\Web\Tests\OnlineReviewSeeding;
use SpeedPuzzling\Web\Value\RoundClock;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * CHARACTERISATION - pins today (2026-12-09, before the join link streams A-D of docs/features/online-competitions/
 * join-link.md) and must stay UNCHANGED through every later stream ("existing tests are never edited to make a change
 * pass", contract §5). A failure here means a stream changed what a solo round in camera mode already does.
 *
 * The participant's state JSON (`GET /api/compete/{token}/state`) of the fixture's solo round in camera mode - waiting,
 * running, after a Finished tap - and the heartbeat answer. Later streams ADD keys (`puzzle`, `team`,
 * `round.settings.camera`, `round.settings.autoConfirm` - contract §3.1, §3.3, §3.5), so every key that exists today is
 * pinned with its value or type, never the key set - except the heartbeat answer's key set (contract: unchanged) and
 * the values of today's `round.settings` keys of a camera-mode round. The hashes are pinned by type and by agreement
 * between the state and the heartbeat, never by value (the contract extends both).
 */
final class SoloCameraRoundStateCharacterisationTest extends WebTestCase
{
    use CompeteApiRequests;
    use LiveVideoTesting;
    use OnlineReviewSeeding;

    private const string TOKEN = OnlineRoundsFixture::TOKEN_CONNECTED;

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

    public function testTheStateOfAWaitingRound(): void
    {
        $state = $this->state();

        foreach (['serverNowMs', 'asOfMs', 'participant', 'competition', 'round', 'entry', 'mercure'] as $key) {
            self::assertArrayHasKey($key, $state, $key);
        }

        self::assertIsInt($state['serverNowMs']);
        self::assertIsInt($state['asOfMs']);

        $participant = self::object($state['participant']);
        self::assertSame(OnlineRoundsFixture::PARTICIPANT_CONNECTED, $participant['id'] ?? null);
        self::assertSame('Olivia Online', $participant['name'] ?? null);
        self::assertArrayHasKey('connectedPlayer', $participant);
        self::assertSame(['id' => PlayerFixture::PLAYER_REGULAR, 'name' => PlayerFixture::PLAYER_REGULAR_NAME, 'code' => 'player1'], $participant['connectedPlayer']);

        $competition = self::object($state['competition']);
        self::assertSame(OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP, $competition['id'] ?? null);
        self::assertSame('Online Test Cup', $competition['name'] ?? null);

        $round = self::object($state['round']);
        self::assertSame(OnlineRoundsFixture::ROUND_ONLINE_SOLO, $round['id'] ?? null);
        self::assertSame('Online Round', $round['name'] ?? null);
        self::assertSame(60, $round['minutesLimit'] ?? null);
        self::assertSame(3000, $round['piecesTotal'] ?? null);
        self::assertSame(RoundClock::WAITING, $round['status'] ?? null);
        foreach (['startedAtMs', 'stoppedAtMs', 'endsAtMs'] as $key) {
            self::assertArrayHasKey($key, $round, $key);
            self::assertNull($round[$key], $key);
        }
        self::assertIsString($round['stateHash'] ?? null);
        self::assertIsString($round['settingsHash'] ?? null);
        self::assertCameraRoundSettings($round);

        self::assertEntry($state, taps: 0);

        $mercure = self::object($state['mercure']);
        self::assertSame(['/round-stopwatch/' . OnlineRoundsFixture::ROUND_ONLINE_SOLO], $mercure['topics'] ?? null);
        self::assertIsString($mercure['url'] ?? null);
        self::assertIsString($mercure['token'] ?? null);
        self::assertIsString($mercure['expiresAt'] ?? null);
        self::assertIsInt($mercure['expiresIn'] ?? null);
    }

    /**
     * The fixture round was enabled before the join link existed: the migration's defaults keep it a camera-mode
     * round confirmed by review, with joining closed (join-link.md D3 - rounds enabled before keep `required`).
     */
    public function testTheFixtureRoundKeepsTodaysTimingModeInTheNewColumns(): void
    {
        $row = self::getContainer()->get(Connection::class)->fetchAssociative(
            'SELECT join_open, join_closes, camera_mode, confirmation FROM online_round WHERE round_id = :round',
            ['round' => OnlineRoundsFixture::ROUND_ONLINE_SOLO],
        );

        self::assertSame(['join_open' => false, 'join_closes' => 'at_start', 'camera_mode' => 'required', 'confirmation' => 'review'], $row);
    }

    public function testTheHeartbeatAnswerAndItsHashesAgreeWithTheState(): void
    {
        $round = self::object($this->state()['round']);

        self::postJson($this->browser, self::api(self::TOKEN, 'heartbeat'), self::beat());

        self::assertResponseIsSuccessful();
        $answer = self::json($this->browser);
        // The heartbeat's key set is exact (contract: unchanged)
        self::assertSame(['serverNowMs', 'stateHash', 'settingsHash', 'roundId', 'takenOverBy', 'clock', 'studioInviteId'], array_keys($answer));
        self::assertIsInt($answer['serverNowMs']);
        self::assertSame($round['stateHash'], $answer['stateHash']);
        self::assertSame($round['settingsHash'], $answer['settingsHash']);
        self::assertSame(OnlineRoundsFixture::ROUND_ONLINE_SOLO, $answer['roundId']);
        self::assertNull($answer['takenOverBy']);
        self::assertNull($answer['studioInviteId']);
    }

    /**
     * Without a media server (production today) the heartbeat answer has no studio invitation key
     */
    public function testWithoutLiveVideoTheHeartbeatAnswerHasNoStudioKey(): void
    {
        self::ensureKernelShutdown();
        $this->turnLiveVideoOff();
        $this->browser = self::createClient();

        self::postJson($this->browser, self::api(self::TOKEN, 'heartbeat'), self::beat());

        self::assertResponseIsSuccessful();
        self::assertSame(['serverNowMs', 'stateHash', 'settingsHash', 'roundId', 'takenOverBy', 'clock'], array_keys(self::json($this->browser)));
    }

    public function testTheStateOfARunningRound(): void
    {
        $waitingHash = self::object($this->state()['round'])['stateHash'] ?? null;

        $startMs = $this->startOnlineRound(600);
        self::forgetCachedAccess($this->browser);

        $state = $this->state();
        $round = self::object($state['round']);
        self::assertSame(RoundClock::RUNNING, $round['status'] ?? null);
        self::assertSame($startMs, $round['startedAtMs'] ?? null);
        self::assertArrayHasKey('stoppedAtMs', $round);
        self::assertNull($round['stoppedAtMs']);
        self::assertSame($startMs + 3_600_000, $round['endsAtMs'] ?? null);
        self::assertSame(60, $round['minutesLimit'] ?? null);
        self::assertSame(3000, $round['piecesTotal'] ?? null);
        self::assertIsString($round['stateHash'] ?? null);
        self::assertNotSame($waitingHash, $round['stateHash'], 'a start is a write - another hash');
        self::assertCameraRoundSettings($round);
        self::assertEntry($state, taps: 0);

        // The heartbeat names the running round's hash
        self::postJson($this->browser, self::api(self::TOKEN, 'heartbeat'), self::beat());
        self::assertSame($round['stateHash'], self::json($this->browser)['stateHash']);
    }

    public function testTheStateAfterAFinishedTap(): void
    {
        $startMs = $this->startOnlineRound(600);
        self::forgetCachedAccess($this->browser);
        $tapMs = $startMs + 540_000;

        $tapId = Uuid::uuid7()->toString();
        self::postJson($this->browser, self::api(self::TOKEN, 'events'), ['deviceId' => OnlineRoundsFixture::DEVICE_CONNECTED, 'events' => [[
            'id' => $tapId,
            'type' => 'finish.button',
            'clientMs' => $tapMs,
            'perfMs' => 2_832_345.5,
            'offsetMs' => -12.5,
            'rttMs' => 38,
            'data' => [],
            'roundId' => OnlineRoundsFixture::ROUND_ONLINE_SOLO,
        ]]]);
        self::assertResponseIsSuccessful();
        self::assertSame([$tapId], self::json($this->browser)['acks'] ?? null);

        $state = $this->state();
        $round = self::object($state['round']);
        self::assertSame(RoundClock::RUNNING, $round['status'] ?? null, 'a tap never ends the round');
        self::assertCameraRoundSettings($round);
        // Recorded, waiting for the organiser's review - nothing confirmed by itself
        self::assertEntry($state, taps: 1);
    }

    /**
     * Today's settings of a camera-mode round - exact values of every key that exists today (the fixture's defaults)
     *
     * @param array<mixed> $round
     */
    private static function assertCameraRoundSettings(array $round): void
    {
        $settings = self::object($round['settings'] ?? null);

        self::assertSame('off', $settings['detection'] ?? null);
        self::assertArrayHasKey('video', $settings);
        self::assertFalse($settings['video']);
        self::assertArrayHasKey('seeEachOther', $settings);
        self::assertFalse($settings['seeEachOther']);
        self::assertArrayHasKey('studio', $settings);
        self::assertFalse($settings['studio']);
        self::assertSame('left', $settings['unfinishedMeasure'] ?? null);
    }

    /**
     * @param array<string, mixed> $state
     */
    private static function assertEntry(array $state, int $taps): void
    {
        $entry = self::object($state['entry']);

        self::assertArrayHasKey('confirmedMomentMs', $entry);
        self::assertNull($entry['confirmedMomentMs']);
        self::assertSame(0, $entry['candidates'] ?? null);
        self::assertSame($taps, $entry['taps'] ?? null);
        self::assertArrayHasKey('reportedPieces', $entry);
        self::assertNull($entry['reportedPieces']);
        self::assertSame('pending', $entry['review'] ?? null);
    }

    /**
     * @return array<string, mixed>
     */
    private function state(): array
    {
        $this->browser->request('GET', self::api(self::TOKEN, 'state'));
        self::assertResponseIsSuccessful();

        return self::json($this->browser);
    }

    /**
     * @return array<mixed>
     */
    private static function object(mixed $value): array
    {
        self::assertIsArray($value);

        return $value;
    }

    /**
     * @return array<string, mixed>
     */
    private static function beat(): array
    {
        return [
            'deviceId' => OnlineRoundsFixture::DEVICE_CONNECTED,
            'roundId' => OnlineRoundsFixture::ROUND_ONLINE_SOLO,
            'visible' => true,
            'camera' => ['ok' => true, 'w' => 1920, 'h' => 1080, 'fps' => 30],
            'detector' => ['ok' => false, 'fps' => null, 'mode' => 'off'],
            'clock' => ['offsetMs' => -12.5, 'rttMs' => 38],
            'outbox' => ['events' => 0, 'media' => 0],
        ];
    }
}
