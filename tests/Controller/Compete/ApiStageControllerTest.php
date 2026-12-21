<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Compete;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\ChangeOnlineLounge;
use SpeedPuzzling\Web\Message\SetOnlineStage;
use SpeedPuzzling\Web\Repository\CompetitionRoundRepository;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineBoard;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlinePeopleDirectory;
use SpeedPuzzling\Web\Services\Stage\OnlineStageView;
use SpeedPuzzling\Web\Services\Stage\StageDays;
use SpeedPuzzling\Web\Services\Stage\StagePresence;
use SpeedPuzzling\Web\Services\Stage\StageSignal;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\LiveVideoTesting;
use SpeedPuzzling\Web\Tests\QueryCountAssertions;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Tests\TestDouble\NullMercureHub;
use SpeedPuzzling\Web\Tests\TestingLogin;
use SpeedPuzzling\Web\Value\LiveVideoScope;
use SpeedPuzzling\Web\Value\OnlineModerationActionType;
use SpeedPuzzling\Web\Value\StageAct;
use SpeedPuzzling\Web\Value\StageScene;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Mercure\Update;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The stage a participant's page reads (`GET /api/compete/{token}/stage`, venue-parts.md §3): nothing of a draft event,
 * hosts by their random hall id only - never a player id - and a host the link's player blocked keeps no picture.
 */
final class ApiStageControllerTest extends WebTestCase
{
    use LiveVideoTesting;
    use QueryCountAssertions;

    private const string HOST = PlayerFixture::PLAYER_ADMIN;
    private const string HALL_ID = 'h:stagehost0001';
    // Nora's link (given in the Live test): in the event, not entered in the round
    private const string TOKEN_NOT_ENTERED = 'NotEnteredTestCupToken';

    private KernelBrowser $browser;
    private Connection $connection;
    private string $scope;

    protected function setUp(): void
    {
        $this->browser = self::createClient();
        $this->browser->disableReboot();
        $this->connection = self::getContainer()->get(Connection::class);
        $this->connection->executeStatement(
            "UPDATE competition_round SET starts_at = '2026-10-14 13:00:00', stopwatch_status = NULL, stopwatch_started_at = NULL, stopwatch_stopped_at = NULL WHERE id = :id",
            ['id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO],
        );
        $this->scope = LiveVideoScope::hall(self::getContainer()->get(CompetitionRoundRepository::class)->get(OnlineRoundsFixture::ROUND_ONLINE_SOLO))->value;
        // Cached for 2 s outside the database: the board of the test before, with Olivia finished on it
        self::getContainer()->get(OnlineBoard::class)->forget(OnlineRoundsFixture::ROUND_ONLINE_SOLO);
    }

    protected function tearDown(): void
    {
        $this->restoreLiveVideo();
        parent::tearDown();
    }

    public function testADraftEventsStageIsForItsHostsOnly(): void
    {
        $this->hostOnAir();

        self::assertNull($this->read()['stage'], 'the Online Test Cup is a draft');
        $this->publish();
        self::assertSame('host', $this->stage()['scene'] ?? null);
    }

    public function testNoStageYetIsNoStage(): void
    {
        $this->publish();
        self::assertNull($this->read()['stage']);
    }

    public function testAHostIsTheirHallIdNeverTheirPlayer(): void
    {
        $this->publish();
        $this->hostOnAir();

        $stage = $this->stage();
        self::assertSame(['kind' => 'host', 'video' => self::HALL_ID], $stage['speaker'] ?? null);
        self::assertSame([['kind' => 'host', 'video' => self::HALL_ID]], $stage['cameras'] ?? null);
        $raw = (string) $this->browser->getResponse()->getContent();
        self::assertStringNotContainsStringIgnoringCase(self::HOST, $raw);
        self::assertStringNotContainsString('_player', $raw);
    }

    public function testAHostTheViewerBlockedHasNoPicture(): void
    {
        $this->publish();
        $this->hostOnAir();
        // Olivia (the link's player) blocks the host
        $this->connection->executeStatement(
            "INSERT INTO user_block (id, blocker_id, blocked_id, blocked_at, source) VALUES (:id, :blocker, :blocked, " . TestClock::SQL_NOW . ", 'self')",
            ['id' => Uuid::uuid7()->toString(), 'blocker' => PlayerFixture::PLAYER_REGULAR, 'blocked' => self::HOST],
        );

        $stage = $this->stage();
        $hidden = ['kind' => 'host', 'video' => null, 'hidden' => true];
        self::assertSame($hidden, $stage['speaker'] ?? null);
        self::assertSame([$hidden], $stage['cameras'] ?? null);
        self::assertStringNotContainsString(self::HALL_ID, (string) $this->browser->getResponse()->getContent());
    }

    public function testOffAirTheHostsAreQuietForEverybody(): void
    {
        $this->publish();
        $this->hostOnAir();
        $this->act(StageAct::OffAir, 2);

        $stage = $this->stage();
        self::assertArrayHasKey('scene', $stage);
        self::assertNull($stage['scene'], 'the Host scene off air is an empty stage');
        self::assertSame([], $stage['cameras'] ?? null);
        self::assertSame([self::HALL_ID], $stage['quiet'] ?? null, 'pages stop hearing the host at once');
        self::assertArrayHasKey('changesAtMs', $stage);
        self::assertNull($stage['changesAtMs'], 'off air nothing of the stage waits for a host to go');
    }

    /**
     * The page reads the stage at once after the server took its Done, and after the undo (stage_panel.js saved()):
     * that one read must already say so - nothing cached from before, no other signal brings it sooner than 30 s
     */
    public function testTheReadRightAfterADoneGivesTheStageAndAfterItsUndoTakesItAway(): void
    {
        $this->publish();
        $this->hostOnAir();
        $this->round("starts_at = '2026-10-14 11:50:00', stopwatch_status = 'running', stopwatch_started_at = '2026-10-14 11:50:00'");
        self::assertSame('still_solving', $this->refused());

        $tapId = Uuid::uuid7()->toString();
        $this->send('finish.button', $tapId, []);
        self::assertSame('host', $this->stage()['scene'] ?? null);
        $this->send('finish.button.undone', Uuid::uuid7()->toString(), ['eventId' => $tapId]);
        self::assertSame('still_solving', $this->refused());
    }

    /**
     * "Hear the talk" while solving (lounge_talk_panel.js): whether the hosts are on air, and nothing else of the stage -
     * a page that is not told hears nobody (host_voices.js)
     */
    public function testSomebodySolvingLearnsOnlyWhetherTheHostsAreOnAir(): void
    {
        $this->hostOnAir();
        $this->round("starts_at = '2026-10-14 11:50:00', stopwatch_status = 'running', stopwatch_started_at = '2026-10-14 11:50:00'");
        $answer = function (): array {
            $read = $this->read();
            unset($read['serverNowMs']);

            return $read;
        };
        self::assertSame(['stage' => null, 'refused' => 'still_solving', 'live' => false], $answer(), 'a draft event');

        $this->publish();
        self::assertSame(['stage' => null, 'refused' => 'still_solving', 'live' => true], $answer());
        $this->act(StageAct::OffAir, 2);
        self::assertSame(['stage' => null, 'refused' => 'still_solving', 'live' => false], $answer());

        // Whoever may not be there at all is not told
        $this->round("starts_at = '2026-10-14 08:00:00', stopwatch_status = 'stopped', stopwatch_started_at = '2026-10-14 08:00:00', stopwatch_stopped_at = '2026-10-14 08:40:00'");
        self::assertSame(['stage' => null, 'refused' => 'closed'], $answer());
    }

    /**
     * When the last host goes nobody is left to signal it - the answer says when to look again, and a beat that only
     * moves that moment is no change (no signal to 150 pages every 10 s)
     */
    public function testTheAnswerSaysWhenTheLastHostCountsAsGone(): void
    {
        $this->publish();
        $this->hostOnAir();
        $seenMs = TestClock::timestamp() * 1000;
        self::assertSame($seenMs + StagePresence::GONE_AFTER_MS, $this->stage()['changesAtMs'] ?? null);

        $view = self::getContainer()->get(OnlineStageView::class);
        $day = self::getContainer()->get(StageDays::class)->ofScope(OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP, $this->scope);
        self::assertNotNull($day);
        $before = $view->fingerprint($day);
        $this->beat($seenMs + StagePresence::BEAT_MS, camera: true);
        self::assertSame($before, $view->fingerprint($day));
        $view->forget($this->scope);
        self::assertSame($seenMs + StagePresence::BEAT_MS + StagePresence::GONE_AFTER_MS, $this->stage()['changesAtMs'] ?? null);
        $this->beat($seenMs + StagePresence::BEAT_MS, camera: false);
        self::assertNotSame($before, $view->fingerprint($day), 'the camera went off: that is one');
    }

    /**
     * The scene Live (venue-parts.md §3 "As built: Live"): a finisher gets the puzzle cameras of those still solving -
     * the lounge's Puzzle wall, its rule exactly -; **nobody solving gets any of them** (no stage, no wall), nor does a
     * link not entered in the round, and the shared answer never carries the wall
     */
    public function testLiveGivesAFinisherThePuzzleWallAndNobodySolvingAnything(): void
    {
        $this->publish();
        $this->hostOnAir();
        $this->act(StageAct::Scene, 2, StageScene::Live);
        $this->connection->executeStatement(
            "UPDATE online_round SET camera_mode = 'required', video_enabled = true, participants_see_each_other = true WHERE round_id = :id",
            ['id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO],
        );
        $this->round("starts_at = '2026-10-14 11:50:00', stopwatch_status = 'running', stopwatch_started_at = '2026-10-14 11:50:00'");
        // Nora: in the event, not entered in the round - she sees the hosts and the results, never a puzzle camera
        $this->connection->executeStatement('UPDATE competition_participant SET online_token = :token, online_token_created_at = ' . TestClock::SQL_NOW . ' WHERE id = :id', ['token' => self::TOKEN_NOT_ENTERED, 'id' => OnlineRoundsFixture::PARTICIPANT_WITHOUT_TOKEN]);

        // Both entered people still solve: no stage, no wall - whose camera there is, nobody of them learns
        foreach ([OnlineRoundsFixture::TOKEN_CONNECTED, OnlineRoundsFixture::TOKEN_ANONYMOUS] as $token) {
            $read = $this->read($token);
            unset($read['serverNowMs']);
            self::assertSame(['stage' => null, 'refused' => 'still_solving', 'live' => true], $read, $token);
        }

        // Olivia's Done: the scene, with Arthur (still solving) on her wall
        $this->send('finish.button', Uuid::uuid7()->toString(), []);
        $answer = $this->read();
        self::assertIsArray($answer['stage'] ?? null);
        self::assertSame('live', $answer['stage']['scene'] ?? null);
        self::assertSame([['kind' => 'participant', 'id' => OnlineRoundsFixture::PARTICIPANT_ANONYMOUS]], $answer['wall'] ?? null);
        $raw = (string) $this->browser->getResponse()->getContent();
        self::assertStringNotContainsStringIgnoringCase(OnlineRoundsFixture::PARTICIPANT_CONNECTED, $raw, 'never oneself');
        // ... Arthur, still solving, gets nothing of it
        self::assertSame('still_solving', $this->refused(OnlineRoundsFixture::TOKEN_ANONYMOUS));

        // The hosts go Off air with Live chosen: no puzzle camera until they are back on air (Jan's review, 12-21)
        $this->act(StageAct::OffAir, 3);
        $offAir = $this->read();
        self::assertIsArray($offAir['stage'] ?? null);
        self::assertSame(['live', false], [$offAir['stage']['scene'] ?? null, $offAir['stage']['live'] ?? null], 'Live shown, Off air');
        self::assertSame([], $offAir['wall'] ?? null, 'Off air: nothing of the wall');
        $this->act(StageAct::GoLive, 4);
        self::assertSame([['kind' => 'participant', 'id' => OnlineRoundsFixture::PARTICIPANT_ANONYMOUS]], $this->read()['wall'] ?? null, 'back on air: the wall again');

        $notEntered = $this->read(self::TOKEN_NOT_ENTERED);
        self::assertIsArray($notEntered['stage'] ?? null);
        self::assertSame('live', $notEntered['stage']['scene'] ?? null, 'the hosts and the results');
        self::assertSame([], $notEntered['wall'] ?? null, 'not entered: no puzzle camera');

        // ... nor once she is entered in a later round of the day, waiting for it: its wall, not this round's
        $later = '018d0050-0000-7000-8000-00000000a101';
        $this->connection->executeStatement(
            "INSERT INTO competition_round SELECT (jsonb_populate_record(NULL::competition_round, to_jsonb(r) || jsonb_build_object('id', CAST(:later AS text), 'slug', 'later-round', 'starts_at', '2026-10-14 14:00:00', 'stopwatch_status', null, 'stopwatch_started_at', null, 'stopwatch_first_started_at', null))).* FROM competition_round r WHERE r.id = :id",
            ['later' => $later, 'id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO],
        );
        $this->connection->executeStatement(
            "INSERT INTO online_round SELECT (jsonb_populate_record(NULL::online_round, to_jsonb(o) || jsonb_build_object('id', CAST(:onlineId AS text), 'round_id', CAST(:later AS text),'advance_token', null))).* FROM online_round o WHERE o.round_id = :id",
            ['onlineId' => '018d0050-0000-7000-8000-00000000a151', 'later' => $later, 'id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO],
        );
        $this->connection->executeStatement(
            'INSERT INTO competition_participant_round (id, participant_id, round_id) VALUES (:id, :participant, :later)',
            ['id' => '018d0050-0000-7000-8000-00000000a301', 'participant' => OnlineRoundsFixture::PARTICIPANT_WITHOUT_TOKEN, 'later' => $later],
        );
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $waiting = $this->read(self::TOKEN_NOT_ENTERED);
        self::assertSame('live', is_array($waiting['stage'] ?? null) ? ($waiting['stage']['scene'] ?? null) : null, 'waiting for a later round: the hosts and the results');
        self::assertSame([], $waiting['wall'] ?? null, 'waiting for a later round: no puzzle camera');

        // The shared answer of the day never holds the wall (one answer for everybody)
        $day = self::getContainer()->get(StageDays::class)->ofScope(OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP, $this->scope);
        self::assertNotNull($day);
        self::assertStringNotContainsString(OnlineRoundsFixture::PARTICIPANT_ANONYMOUS, json_encode(self::getContainer()->get(OnlineStageView::class)->of($day), JSON_THROW_ON_ERROR));

        // "Participants see each other" off: the scene without puzzle cameras
        $this->connection->executeStatement('UPDATE online_round SET participants_see_each_other = false WHERE round_id = :id', ['id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO]);
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        self::assertSame([], $this->read()['wall'] ?? null);

        // What the wall costs: a warm read of Live against a warm read of Results. The board and the people are answers
        // shared by the event's pages (measured 2026-12-21: 7 statements both, warm). Their cache expires on the real clock
        // (2-3 s), so a slow run may rebuild them inside the counted read - once for the whole event, never per person
        $this->connection->executeStatement('UPDATE online_round SET participants_see_each_other = true WHERE round_id = :id', ['id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO]);
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $this->read();
        $this->startCountingQueries($this->browser);
        $wall = $this->read()['wall'] ?? null;
        $live = $this->queryCount($this->browser);
        self::assertIsArray($wall);
        self::assertCount(1, $wall);
        // The request that rebuilds both shared answers (measured: 7 more), once per 2-3 s for the whole event
        self::getContainer()->get(OnlineBoard::class)->forget(OnlineRoundsFixture::ROUND_ONLINE_SOLO);
        self::getContainer()->get(OnlinePeopleDirectory::class)->forget(OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP);
        $this->startCountingQueries($this->browser);
        $this->read();
        self::assertLessThanOrEqual($live + 7, $this->queryCount($this->browser), 'rebuilding the board and the people');

        // Another scene: no wall at all
        $this->act(StageAct::Scene, 5, StageScene::Results);
        self::assertArrayNotHasKey('wall', $this->read());
        $this->startCountingQueries($this->browser);
        $this->read();
        $results = $this->queryCount($this->browser);
        self::assertLessThanOrEqual($results + 7, $live, "Live {$live} statements, Results {$results}");
    }

    public function testEveryReadDecidesStillSolvingTakenOutAndTheDaysEndSeeNoStageAClosedLoungeDoes(): void
    {
        $this->publish();
        $this->hostOnAir();
        self::assertSame('host', $this->stage()['scene'] ?? null, 'before the first start the stage is in the lobby');

        // "During the round: no picture" (§3) - Olivia is entered and solving
        $this->round("starts_at = '2026-10-14 11:50:00', stopwatch_status = 'running', stopwatch_started_at = '2026-10-14 11:50:00'");
        self::assertSame('still_solving', $this->refused());

        // The round ended: the stage again
        $this->round("stopwatch_status = 'stopped', stopwatch_stopped_at = '2026-10-14 11:58:00'");
        self::assertSame('host', $this->stage()['scene'] ?? null);

        // Banned from the control room: the pages are told at once (online.stage), the banned link gets no stage
        TestingLogin::asPlayer($this->browser, self::HOST);
        $this->postAsThePage('/en/online-rounds/' . OnlineRoundsFixture::ROUND_ONLINE_SOLO . '/live-video/ban', ['participantId' => OnlineRoundsFixture::PARTICIPANT_CONNECTED]);
        self::assertResponseIsSuccessful();
        self::assertTrue($this->signalledTheStage());
        self::assertSame('taken_out', $this->refused());
        $this->connection->executeStatement('DELETE FROM live_video_ban WHERE participant_id = :participant', ['participant' => OnlineRoundsFixture::PARTICIPANT_CONNECTED]);

        // A host closed the lounge: its chat, voices and cameras end, the stage runs on (Jan 2026-12-19 - winners, goodbye)
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new ChangeOnlineLounge(OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP, $this->scope, OnlineModerationActionType::CloseLounge, self::HOST));
        self::assertSame('host', $this->stage()['scene'] ?? null);

        // The day is over (2 h after its last round ended): no stage
        $this->round("starts_at = '2026-10-14 08:00:00', stopwatch_started_at = '2026-10-14 08:00:00', stopwatch_stopped_at = '2026-10-14 08:40:00'");
        self::assertSame('closed', $this->refused());
    }

    /**
     * Why the read gave no stage - its `stage` present and null
     */
    private function refused(string $token = OnlineRoundsFixture::TOKEN_CONNECTED): null|string
    {
        $answer = $this->read($token);
        self::assertArrayHasKey('stage', $answer);
        self::assertNull($answer['stage']);
        $refused = $answer['refused'] ?? null;
        self::assertTrue($refused === null || is_string($refused));

        return $refused;
    }

    /**
     * Whether the last request published a stage signal
     */
    private function signalledTheStage(): bool
    {
        $hub = self::getContainer()->get(NullMercureHub::class); // @phpstan-ignore symfonyContainer.serviceNotFound
        self::assertInstanceOf(NullMercureHub::class, $hub);

        return array_filter($hub->getPublishedUpdates(), static fn (Update $update): bool => str_contains($update->getData(), '"' . StageSignal::TYPE . '"')) !== [];
    }

    private function round(string $set): void
    {
        $this->connection->executeStatement('UPDATE competition_round SET ' . $set . ' WHERE id = :id', ['id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO]);
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        self::getContainer()->get(OnlineStageView::class)->forget($this->scope);
    }

    private function hostOnAir(): void
    {
        $this->connection->executeStatement(
            'INSERT INTO live_video_host (id, competition_id, player_id, public_id, created_at) VALUES (:id, :competition, :player, :public, ' . TestClock::SQL_NOW . ')',
            ['id' => Uuid::uuid7()->toString(), 'competition' => OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP, 'player' => self::HOST, 'public' => substr(self::HALL_ID, 2)],
        );
        $this->act(StageAct::Join, 0);
        $this->act(StageAct::GoLive, 1);
        $this->beat(TestClock::timestamp() * 1000, camera: true);
        self::getContainer()->get(OnlineStageView::class)->forget($this->scope);
    }

    /**
     * @param array<string, mixed> $body
     */
    private function postAsThePage(string $url, array $body): void
    {
        $this->browser->request('POST', $url, server: [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_ORIGIN' => 'http://localhost',
            'HTTP_REFERER' => 'http://localhost/',
            'HTTP_X_CSRF_TOKEN' => 'csrf-token',
        ], content: json_encode($body, JSON_THROW_ON_ERROR));
    }

    /**
     * An event of the participant's page, as it posts it
     *
     * @param array<string, mixed> $data
     */
    private function send(string $type, string $id, array $data): void
    {
        $this->postAsThePage('/api/compete/' . OnlineRoundsFixture::TOKEN_CONNECTED . '/events', [
            'deviceId' => OnlineRoundsFixture::DEVICE_CONNECTED,
            'events' => [[
                'id' => $id,
                'type' => $type,
                'clientMs' => TestClock::timestamp() * 1000 - 1000,
                'perfMs' => 2_832_345.5,
                'offsetMs' => -25.5,
                'rttMs' => 41,
                'data' => $data,
                'roundId' => OnlineRoundsFixture::ROUND_ONLINE_SOLO,
            ]],
        ]);
        self::assertResponseIsSuccessful();
    }

    private function beat(int $nowMs, bool $camera): void
    {
        self::getContainer()->get(StagePresence::class)->beat(OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP, '2026-10-14', self::HOST, $camera, false, $nowMs);
    }

    private function act(StageAct $act, int $version, StageScene $scene = StageScene::Host): void
    {
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new SetOnlineStage(OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP, $this->scope, self::HOST, $act, $version, $act === StageAct::Scene ? $scene : null));
        self::getContainer()->get(OnlineStageView::class)->forget($this->scope);
    }

    private function publish(): void
    {
        $this->connection->executeStatement('UPDATE competition SET is_draft = false WHERE id = :id', ['id' => OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP]);
        // The next request reads the event again, as a new one would
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        self::getContainer()->get(OnlineStageView::class)->forget($this->scope);
    }

    /**
     * @return array<string, mixed>
     */
    private function read(string $token = OnlineRoundsFixture::TOKEN_CONNECTED): array
    {
        $this->browser->request('GET', '/api/compete/' . $token . '/stage');
        self::assertResponseIsSuccessful();
        $answer = json_decode((string) $this->browser->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($answer);

        /** @var array<string, mixed> $answer */
        return $answer;
    }

    /**
     * @return array<string, mixed>
     */
    private function stage(): array
    {
        $stage = $this->read()['stage'] ?? null;
        self::assertIsArray($stage);

        /** @var array<string, mixed> $stage */
        return $stage;
    }
}
