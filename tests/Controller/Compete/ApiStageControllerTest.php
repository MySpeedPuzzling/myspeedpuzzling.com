<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\Controller\Compete;

use Doctrine\Bundle\DoctrineBundle\DataCollector\DoctrineDataCollector;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\ChangeOnlineLounge;
use SpeedPuzzling\Web\Message\SetOnlineStage;
use SpeedPuzzling\Web\Query\GetCompetitionPermissions;
use SpeedPuzzling\Web\Repository\CompetitionRepository;
use SpeedPuzzling\Web\Repository\CompetitionRoundRepository;
use SpeedPuzzling\Web\Repository\OnlineRoundRepository;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineBoard;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlinePeopleDirectory;
use SpeedPuzzling\Web\Services\Stage\OnlineStageView;
use SpeedPuzzling\Web\Services\Stage\StageAudience;
use SpeedPuzzling\Web\Services\Stage\StageDays;
use SpeedPuzzling\Web\Services\Stage\StageGuestActs;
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
use Symfony\Bridge\Doctrine\Middleware\Debug\DebugDataHolder;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpKernel\Profiler\Profile;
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
        // ... and for 3 s who is entered in which round: Nora was, in another test
        self::getContainer()->get(OnlinePeopleDirectory::class)->forget(OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP);
    }

    protected function tearDown(): void
    {
        $this->restoreLiveVideo();
        parent::tearDown();
    }

    public function testADraftEventsStageIsForItsHostsOnly(): void
    {
        $this->hostOnAir();

        // The Online Test Cup is a draft: its voices, and nothing else of the stage - no picture, no slide, no name
        $read = $this->read();
        unset($read['serverNowMs']);
        self::assertSame(['stage' => null, 'live' => true, 'voices' => [self::HALL_ID], 'changesAtMs' => TestClock::timestamp() * 1000 + StagePresence::GONE_AFTER_MS], $read);
        $this->publish();
        self::assertSame('host', $this->stage()['scene'] ?? null);
    }

    /**
     * An organiser's test run on a draft has the Stage, for the event's team only (venue-parts.md §3 "As built: A -
     * Stage", Jan 2026-12-25 - StageDraftTeam): a team member's own link reads it and is asked onto it; a stranger's link
     * (a player not of the team, a guest without a player) gets the voices alone, before and while solving (2026-12-29),
     * every public answer nothing, and nobody but the team can be asked onto it
     */
    public function testADraftEventsTeamRehearsesOnItsStageAndNobodyElseSeesIt(): void
    {
        // The lounge opens with the day: the round began half an hour ago, its clock not running - nobody solves
        $this->round("starts_at = '2026-10-14 11:30:00'");
        self::resetLiveVideoDoubles();
        self::turnRoundVideoOn($this->connection);
        $round = self::getContainer()->get(CompetitionRoundRepository::class)->get(OnlineRoundsFixture::ROUND_ONLINE_SOLO);
        self::giveVideoNumber($this->connection, $round, OnlineRoundsFixture::PARTICIPANT_CONNECTED, 'p:stageguest01');
        $this->hostOnAir();
        $day = self::getContainer()->get(StageDays::class)->ofScope(OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP, $this->scope);
        self::assertNotNull($day);
        self::cameraDeviceHere(self::getContainer(), OnlineRoundsFixture::PARTICIPANT_CONNECTED);
        $acts = self::getContainer()->get(StageGuestActs::class);

        // Olivia's player is nobody of the Online Test Cup's team (a draft): no stage, not to be asked onto it
        self::assertNull($this->read()['stage'], 'a stranger\'s link');
        self::assertSame('draft_team_only', $acts->ask($day, OnlineRoundsFixture::PARTICIPANT_CONNECTED, self::HOST));
        self::assertNull(self::at($this->read(), 'me', 'invite'), 'nothing asked');

        // Her player joins the team: her own link (proven - she opened it signed in) rehearses on the stage
        $this->connection->executeStatement(
            'INSERT INTO competition_maintainer (competition_id, player_id) VALUES (:competition, :player)',
            ['competition' => OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP, 'player' => PlayerFixture::PLAYER_REGULAR],
        );
        self::getContainer()->get(GetCompetitionPermissions::class)->reset();
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        self::getContainer()->get(OnlineStageView::class)->forget($this->scope);

        self::assertSame('host', $this->stage()['scene'] ?? null, 'the team\'s link has the draft\'s stage');
        self::assertSame([self::HALL_ID], $this->read()['voices'] ?? null);
        self::assertNull($this->read(OnlineRoundsFixture::TOKEN_ANONYMOUS)['stage'], 'a link without a player is never the team');
        self::assertNull($acts->ask($day, OnlineRoundsFixture::PARTICIPANT_CONNECTED, self::HOST), 'the team is asked onto it');
        self::getContainer()->get(OnlineStageView::class)->forget($this->scope);
        self::assertIsString(self::at($this->read(), 'me', 'invite'));
        self::assertSame('draft_team_only', $acts->ask($day, OnlineRoundsFixture::PARTICIPANT_ANONYMOUS, self::HOST), 'nobody else');
        // Who watches: the stranger's link that read above hears the stage, so it counts
        self::assertSame(1, self::at($this->read(), 'me', 'audience'), 'the link without a player hears it');

        // Never public: the spectators' answer of a draft stays empty
        $competition = self::getContainer()->get(CompetitionRepository::class)->get(OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP);
        self::assertNull(self::getContainer()->get(OnlineStageView::class)->forPublic($day, $competition));

        // Solving: the hosts are heard by every link of the test run
        $this->round("starts_at = '2026-10-14 11:50:00', stopwatch_status = 'running', stopwatch_started_at = '2026-10-14 11:50:00'");
        $heard = function (string $token): array {
            $read = $this->read($token, '?hear=1');

            return [$read['refused'] ?? null, $read['live'] ?? null, $read['voices'] ?? null];
        };
        self::assertSame(['still_solving', true, [self::HALL_ID]], $heard(OnlineRoundsFixture::TOKEN_CONNECTED));
        self::assertSame(['still_solving', true, [self::HALL_ID]], $heard(OnlineRoundsFixture::TOKEN_ANONYMOUS));
    }

    /**
     * What one stage read costs in Postgres (150 phones read it at every signal): the cold read (nothing cached), the
     * warm read of the next phone (the shared answer cached) - with a host on air and with a person on the stage
     */
    public function testAStageReadCostsFewStatements(): void
    {
        $this->publish();
        $this->hostOnAir();
        $counts = ['cold' => $this->countedRead(), 'warm' => $this->warmRead()];

        $this->round("starts_at = '2026-10-14 11:30:00'");
        self::resetLiveVideoDoubles();
        self::turnRoundVideoOn($this->connection);
        $round = self::getContainer()->get(CompetitionRoundRepository::class)->get(OnlineRoundsFixture::ROUND_ONLINE_SOLO);
        self::giveVideoNumber($this->connection, $round, OnlineRoundsFixture::PARTICIPANT_CONNECTED, 'p:stageguest02');
        $day = self::getContainer()->get(StageDays::class)->ofScope(OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP, $this->scope);
        self::assertNotNull($day);
        self::cameraDeviceHere(self::getContainer(), OnlineRoundsFixture::PARTICIPANT_CONNECTED);
        self::assertNull(self::getContainer()->get(StageGuestActs::class)->ask($day, OnlineRoundsFixture::PARTICIPANT_CONNECTED, self::HOST));
        $invite = self::at($this->read(), 'me', 'invite');
        self::assertIsString($invite);
        $this->postAsThePage('/api/compete/' . OnlineRoundsFixture::TOKEN_CONNECTED . '/stage/answer', ['inviteId' => $invite, 'answer' => 'join']);
        self::assertResponseIsSuccessful();
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        self::getContainer()->get(OnlineStageView::class)->forget($this->scope);
        $counts['guest_cold'] = $this->countedRead();
        $counts['guest_warm'] = $this->warmRead();

        // Measured 2026-12-20: every phone pays the warm read (its link, round, entry, the lounge's day, ban, relations -
        // the shared answer from the cache); the cold one is the build, at most once a second per day while phones read (TTL 1 s;
        // readers at once wait for one build - SharedAnswers). A guest on the stage: + the viewer's blockers (one statement).
        // 2026-12-24: standing is the joined invitation, not the voice - the cold build reads the invitations, and who of
        // them muted themselves reads the voices (StageMutedGuests, shared as the stage is): + 1 cold, warm unchanged
        $budget = ['cold' => 10, 'warm' => 7, 'guest_cold' => 16, 'guest_warm' => 8];

        foreach ($budget as $case => $max) {
            self::assertLessThanOrEqual($max, $counts[$case]['count'], $case . ":\n" . implode("\n", $counts[$case]['sql']));
        }
    }

    /**
     * The read of the next phone while the shared answer is kept - it lives a second of real time, which a loaded test
     * machine may pass between two reads: the fewest of three
     *
     * @return array{count: int, sql: list<string>}
     */
    private function warmRead(): array
    {
        $reads = [$this->countedRead(), $this->countedRead(), $this->countedRead()];
        usort($reads, static fn (array $a, array $b): int => $a['count'] <=> $b['count']);

        return $reads[0];
    }

    /**
     * @return array{count: int, sql: list<string>}
     */
    private function countedRead(): array
    {
        $this->browser->enableProfiler();
        /** @var DebugDataHolder $holder */
        $holder = $this->browser->getContainer()->get('doctrine.debug_data_holder');
        $holder->reset();
        $this->read();
        $profile = $this->browser->getProfile();
        self::assertInstanceOf(Profile::class, $profile);
        $collector = $profile->getCollector('db');
        self::assertInstanceOf(DoctrineDataCollector::class, $collector);
        $sql = [];

        foreach ($collector->getQueries() as $queries) {
            foreach (is_array($queries) ? $queries : [] as $query) {
                $text = is_array($query) && is_string($query['sql'] ?? null) ? $query['sql'] : '';
                $sql[] = substr(preg_replace('/\s+/', ' ', $text) ?? '', 0, 160);
            }
        }

        return ['count' => $collector->getQueryCount(), 'sql' => $sql];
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
        self::assertStringNotContainsString(self::HALL_ID, json_encode($stage, JSON_THROW_ON_ERROR), 'no picture: the stage never names the host');
        // ... and their voice stays: a host speaks for the event (the one-way rule, venue-parts.md §3 "As built: A - Stage")
        self::assertSame([self::HALL_ID], $this->read()['voices'] ?? null);
    }

    /**
     * The Stage's Off air is the host's Leave (venue-parts.md §3 "As built: A0"): nobody on it, nothing shown
     */
    public function testOffAirTheHostsAreQuietForEverybody(): void
    {
        $this->publish();
        $this->hostOnAir();
        $this->act(StageAct::Leave, 1);

        $stage = $this->stage();
        self::assertArrayHasKey('scene', $stage);
        self::assertNull($stage['scene'], 'nobody on the Stage is an empty stage');
        // `live` false = pages stop hearing every stage microphone at once (host_voices.js); who left is on no list
        self::assertSame(['call', false], [$stage['layout'] ?? null, $stage['live'] ?? null], 'pages stop hearing the host at once');
        self::assertSame([], $stage['cameras'] ?? null);
        self::assertSame([], $stage['quiet'] ?? null);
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
     * While solving (lounge_talk_panel.js): whether the stage is live and whose voices it has, nothing
     * else of it - a page that is not told hears nobody (host_voices.js). Here in a round whose camera is only for the photos,
     * Live video off (venue-parts.md §3 "As built: hosts are heard in every round")
     */
    public function testSomebodySolvingLearnsOnlyWhetherTheHostsAreOnAir(): void
    {
        self::assertTrue(self::getContainer()->get(OnlineRoundRepository::class)->get(OnlineRoundsFixture::ONLINE_ROUND_SOLO)->puzzlersOnlyListen());
        $this->hostOnAir();
        $this->round("starts_at = '2026-10-14 11:50:00', stopwatch_status = 'running', stopwatch_started_at = '2026-10-14 11:50:00'");
        $answer = function (): array {
            $read = $this->read();
            unset($read['serverNowMs']);

            return $read;
        };
        // `changesAtMs`: when to ask again - a host whose page died goes with nobody left to signal it
        $goneAtMs = TestClock::timestamp() * 1000 + StagePresence::GONE_AFTER_MS;
        self::assertSame(['stage' => null, 'refused' => 'still_solving', 'live' => true, 'voices' => [self::HALL_ID], 'changesAtMs' => $goneAtMs], $answer(), 'a draft event is heard too');
        $heard = $this->read(OnlineRoundsFixture::TOKEN_CONNECTED, '?hear=1');
        self::assertSame([true, [self::HALL_ID]], [$heard['live'] ?? null, $heard['voices'] ?? null], 'the same for the page that plays them');

        $this->publish();
        self::assertSame(['stage' => null, 'refused' => 'still_solving', 'live' => true, 'voices' => [self::HALL_ID], 'changesAtMs' => $goneAtMs], $answer());

        // The hosts' end and no other moment of the stage: neither a later one (a page open off the Stage), nor a sooner one
        // (that page reloads)
        $presence = self::getContainer()->get(StagePresence::class);
        $other = [OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP, '2026-10-14', PlayerFixture::PLAYER_WITH_STRIPE, true, false];
        $presence->beat(...$other, nowMs: TestClock::timestamp() * 1000 + 5000);
        $this->round("starts_at = '2026-10-14 11:50:00'");
        self::assertSame($goneAtMs, $answer()['changesAtMs'], 'a page off the Stage keeps nobody on it');
        $presence->away(...$other, nowMs: TestClock::timestamp() * 1000);
        $this->round("starts_at = '2026-10-14 11:50:00'");
        self::assertSame($goneAtMs, $answer()['changesAtMs'], 'a reload is the stage\'s business');
        $this->act(StageAct::Leave, 1);
        self::assertSame(['stage' => null, 'refused' => 'still_solving', 'live' => false, 'voices' => [], 'changesAtMs' => null], $answer());

        // Whoever may not be there at all is not told
        $this->round("starts_at = '2026-10-14 08:00:00', stopwatch_status = 'stopped', stopwatch_started_at = '2026-10-14 08:00:00', stopwatch_stopped_at = '2026-10-14 08:40:00'");
        self::assertSame(['stage' => null, 'refused' => 'closed'], $answer());
    }

    /**
     * Who watches (StageAudience - "Everyone watching sees and hears you · 23 watching"): every read that is not refused,
     * and a solver only while their page plays the stage (`?hear=1`) - the stage's ordinary read while solving counts nobody
     */
    public function testWhoWatchesIsEveryStageReaderAndASolverHearingTheStage(): void
    {
        $this->publish();
        $this->hostOnAir();
        $day = self::getContainer()->get(StageDays::class)->ofScope(OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP, $this->scope);
        self::assertNotNull($day);
        $audience = self::getContainer()->get(StageAudience::class);
        $nowMs = TestClock::timestamp() * 1000;
        $before = $audience->count($day, $nowMs);

        $this->round("starts_at = '2026-10-14 11:50:00', stopwatch_status = 'running', stopwatch_started_at = '2026-10-14 11:50:00'");
        self::assertSame('still_solving', $this->refused());
        self::assertSame($before, $audience->count($day, $nowMs), 'solving without hearing the hosts: not watching');
        $this->read(OnlineRoundsFixture::TOKEN_CONNECTED, '?hear=1');
        self::assertSame($before + 1, $audience->count($day, $nowMs));
        self::assertSame($before + 1, $audience->count($day, $nowMs + StageAudience::SEEN_FOR_MS));
        self::assertSame($before, $audience->count($day, $nowMs + StageAudience::SEEN_FOR_MS + 1), 'a page that stopped reading goes');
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
     * The Stage has no Live scene since A0 (venue-parts.md §3 "As built: A0" - the puzzle wall comes back with the
     * Broadcast, B): a finisher gets the hosts and nothing of the puzzle cameras, **nobody solving gets any of the
     * stage**, and the shared answer never carries a participant
     */
    public function testTheStageGivesAFinisherNoPuzzleWallAndNobodySolvingAnything(): void
    {
        $this->publish();
        $this->hostOnAir();
        $this->connection->executeStatement(
            "UPDATE online_round SET camera_mode = 'required', video_enabled = true, participants_see_each_other = true WHERE round_id = :id",
            ['id' => OnlineRoundsFixture::ROUND_ONLINE_SOLO],
        );
        $this->round("starts_at = '2026-10-14 11:50:00', stopwatch_status = 'running', stopwatch_started_at = '2026-10-14 11:50:00'");

        // Both entered people still solve: no stage - whose camera there is, nobody of them learns
        foreach ([OnlineRoundsFixture::TOKEN_CONNECTED, OnlineRoundsFixture::TOKEN_ANONYMOUS] as $token) {
            $read = $this->read($token);
            unset($read['serverNowMs']);
            self::assertSame(['stage' => null, 'refused' => 'still_solving', 'live' => true, 'voices' => [self::HALL_ID], 'changesAtMs' => TestClock::timestamp() * 1000 + StagePresence::GONE_AFTER_MS], $read, $token);
        }

        // Olivia's Done: the call, without a wall
        $this->send('finish.button', Uuid::uuid7()->toString(), []);
        $answer = $this->read();
        self::assertIsArray($answer['stage'] ?? null);
        self::assertSame(['host', 'call'], [$answer['stage']['scene'] ?? null, $answer['stage']['layout'] ?? null]);
        self::assertArrayNotHasKey('wall', $answer);
        self::assertStringNotContainsStringIgnoringCase(OnlineRoundsFixture::PARTICIPANT_ANONYMOUS, (string) $this->browser->getResponse()->getContent());
        self::assertSame('still_solving', $this->refused(OnlineRoundsFixture::TOKEN_ANONYMOUS));

        $day = self::getContainer()->get(StageDays::class)->ofScope(OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP, $this->scope);
        self::assertNotNull($day);
        self::assertStringNotContainsString(OnlineRoundsFixture::PARTICIPANT_ANONYMOUS, json_encode(self::getContainer()->get(OnlineStageView::class)->of($day), JSON_THROW_ON_ERROR));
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
     * A round without the box picture that is not over: a guest who has finished talks on the stage, their table is shown to
     * nobody - the finished puzzle is the picture (LoungeAccess::tablesKeptBackAmong())
     */
    public function testAGuestOfARoundWithoutTheBoxPictureIsHeardAndNotSeenBeforeItIsOver(): void
    {
        $this->publish();
        $this->round("starts_at = '2026-10-14 11:30:00', stopwatch_status = 'running', stopwatch_started_at = '2026-10-14 11:30:00', unboxed = true");
        $this->connection->executeStatement(
            'UPDATE competition_participant_round SET result_seconds = 600 WHERE participant_id = :id AND round_id = :round',
            ['id' => OnlineRoundsFixture::PARTICIPANT_CONNECTED, 'round' => OnlineRoundsFixture::ROUND_ONLINE_SOLO],
        );
        self::resetLiveVideoDoubles();
        self::turnRoundVideoOn($this->connection);
        $round = self::getContainer()->get(CompetitionRoundRepository::class)->get(OnlineRoundsFixture::ROUND_ONLINE_SOLO);
        self::giveVideoNumber($this->connection, $round, OnlineRoundsFixture::PARTICIPANT_CONNECTED, 'p:stageguest01');
        $this->hostOnAir();
        $day = self::getContainer()->get(StageDays::class)->ofScope(OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP, $this->scope);
        self::assertNotNull($day);
        self::cameraDeviceHere(self::getContainer(), OnlineRoundsFixture::PARTICIPANT_CONNECTED);
        self::assertNull(self::getContainer()->get(StageGuestActs::class)->ask($day, OnlineRoundsFixture::PARTICIPANT_CONNECTED, self::HOST));
        self::getContainer()->get(OnlineStageView::class)->forget($this->scope);
        $asked = $this->read();
        self::assertTrue(self::at($asked, 'me', 'cameraWaits'), 'the invitation does not say that they are seen');
        $this->postAsThePage('/api/compete/' . OnlineRoundsFixture::TOKEN_CONNECTED . '/stage/answer', ['inviteId' => self::at($asked, 'me', 'invite'), 'answer' => 'join']);
        self::assertResponseIsSuccessful();

        $answer = $this->read();
        self::assertTrue(self::at($answer, 'me', 'cameraWaits'));
        self::assertSame(
            [['kind' => 'participant', 'id' => OnlineRoundsFixture::PARTICIPANT_CONNECTED, 'video' => 'p:stageguest01', 'cameraOff' => true]],
            self::at($answer, 'stage', 'spotlight'),
        );
        self::assertSame([self::HALL_ID, 'p:stageguest01'], $answer['voices'] ?? null, 'the guest is heard');
        $day = self::getContainer()->get(StageDays::class)->ofScope(OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP, $this->scope);
        self::assertNotNull($day);
        $public = self::getContainer()->get(OnlineStageView::class)->forPublic($day, $round->competition);
        self::assertSame([['kind' => 'participant', 'video' => 'p:stageguest01', 'cameraOff' => true]], $public['spotlight'] ?? null, 'whoever takes part may open "Watch the stage" too');

        $this->round('unboxed = false');
        self::getContainer()->get(OnlineStageView::class)->forget($this->scope);
        self::assertSame(
            [['kind' => 'participant', 'id' => OnlineRoundsFixture::PARTICIPANT_CONNECTED, 'video' => 'p:stageguest01']],
            self::at($this->read(), 'stage', 'spotlight'),
        );
    }

    /**
     * People on the stage (venue-parts.md §3): the invitation reaches the person's page with the stage's read (no
     * statement - the cache), "Join" stands them on it - in the spotlight while on air, their id in `guests` - and a
     * viewer who blocked them gets neither their picture nor their id. "Leave the stage" from a page that knows no
     * invitation (a reload) takes them off.
     */
    public function testAGuestIsAskedJoinsFromTheirPageAndIsHiddenFromWhoBlockedThem(): void
    {
        $this->publish();
        // The lounge opens with the day: the round began half an hour ago, its clock not running - nobody solves
        $this->round("starts_at = '2026-10-14 11:30:00'");
        self::resetLiveVideoDoubles();
        self::turnRoundVideoOn($this->connection);
        $round = self::getContainer()->get(CompetitionRoundRepository::class)->get(OnlineRoundsFixture::ROUND_ONLINE_SOLO);
        self::giveVideoNumber($this->connection, $round, OnlineRoundsFixture::PARTICIPANT_CONNECTED, 'p:stageguest01');
        $this->hostOnAir();

        $day = self::getContainer()->get(StageDays::class)->ofScope(OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP, $this->scope);
        self::assertNotNull($day);
        self::cameraDeviceHere(self::getContainer(), OnlineRoundsFixture::PARTICIPANT_CONNECTED);
        self::assertNull(self::getContainer()->get(StageGuestActs::class)->ask($day, OnlineRoundsFixture::PARTICIPANT_CONNECTED, self::HOST));
        self::getContainer()->get(OnlineStageView::class)->forget($this->scope);

        $answer = $this->read();
        $invite = self::at($answer, 'me', 'invite');
        self::assertIsString($invite, 'the invitation reaches the page with the stage');
        self::assertSame([], self::at($answer, 'stage', 'guests'), 'asked is not on the stage yet');
        // The prompt tells the truth: how many others watch - this page is not one of them, another phone is
        self::assertSame(0, self::at($answer, 'me', 'audience'), 'only this page reads the stage: nobody else watches');
        $audience = self::getContainer()->get(StageAudience::class);
        $audience->seen($day, OnlineRoundsFixture::PARTICIPANT_ANONYMOUS, TestClock::timestamp() * 1000);
        self::assertSame(1, self::at($this->read(), 'me', 'audience'), 'another finisher reads the stage: one watching');
        self::assertSame([self::HALL_ID], $answer['voices'] ?? null);

        $this->postAsThePage('/api/compete/' . OnlineRoundsFixture::TOKEN_CONNECTED . '/stage/answer', ['inviteId' => $invite, 'answer' => 'join']);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('"joined"', (string) $this->browser->getResponse()->getContent());
        self::assertStringContainsString('"cameraWasOn":false', (string) $this->browser->getResponse()->getContent(), 'their lounge camera was off: the page turns it on for the stage and off again');
        self::assertTrue($this->signalledTheStage(), 'every page reads the stage again');

        $answer = $this->read();
        self::assertNull(self::at($answer, 'me', 'invite'), 'answered: the invitation is gone');
        self::assertSame([OnlineRoundsFixture::PARTICIPANT_CONNECTED], self::at($answer, 'stage', 'guests'));
        self::assertSame([['kind' => 'participant', 'id' => OnlineRoundsFixture::PARTICIPANT_CONNECTED, 'video' => 'p:stageguest01']], self::at($answer, 'stage', 'spotlight'), 'on air: in the spotlight, no player id');
        self::assertStringNotContainsString(PlayerFixture::PLAYER_REGULAR, (string) $this->browser->getResponse()->getContent());
        self::assertSame([self::HALL_ID, 'p:stageguest01'], $answer['voices'] ?? null, 'the guest is heard with the hosts');
        self::assertSame(1, self::at($answer, 'me', 'audience'), 'standing: still told how many others watch');
        self::assertFalse(self::at($answer, 'me', 'muted'));
        self::assertSame([], $answer['muted'] ?? null);

        // Their own microphone off (Mute on the guest line = the lounge's Microphone off): still on the stage, muted - not
        // heard, "Muted" on their tile, their page publishes the camera alone; the stage's pages read it at once
        $this->postAsThePage('/api/compete/' . OnlineRoundsFixture::TOKEN_CONNECTED . '/lounge/voice', ['action' => 'stop']);
        self::assertResponseIsSuccessful();
        self::assertTrue($this->signalledTheStage(), 'a guest\'s mute moves the stage');
        $answer = $this->read();
        self::assertSame([OnlineRoundsFixture::PARTICIPANT_CONNECTED], self::at($answer, 'stage', 'guests'), 'muting is no way off the stage');
        self::assertSame([self::HALL_ID], $answer['voices'] ?? null, 'nobody hears them');
        self::assertSame(['p:stageguest01'], $answer['muted'] ?? null);
        self::assertTrue(self::at($answer, 'me', 'muted'));

        $this->postAsThePage('/api/compete/' . OnlineRoundsFixture::TOKEN_CONNECTED . '/lounge/voice', ['action' => 'open']);
        self::assertStringContainsString('"status":"open"', (string) $this->browser->getResponse()->getContent());
        $answer = $this->read();
        self::assertSame([self::HALL_ID, 'p:stageguest01'], $answer['voices'] ?? null, 'Unmute: heard again');
        self::assertSame([], $answer['muted'] ?? null);

        // Whoever blocked the guest (here: the guest's own player, the only link at hand) sees nothing of them
        $competition = self::getContainer()->get(CompetitionRepository::class)->get(OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP);
        $forBlocker = self::getContainer()->get(OnlineStageView::class)->forViewer($day, $competition, [PlayerFixture::PLAYER_REGULAR]);
        self::assertNotNull($forBlocker);
        self::assertSame([], $forBlocker['spotlight']);
        self::assertSame([], $forBlocker['guests']);
        self::assertStringNotContainsString(OnlineRoundsFixture::PARTICIPANT_CONNECTED, json_encode($forBlocker, JSON_THROW_ON_ERROR));

        $this->postAsThePage('/api/compete/' . OnlineRoundsFixture::TOKEN_CONNECTED . '/stage/answer', ['inviteId' => '', 'answer' => 'leave']);
        self::assertResponseIsSuccessful();
        self::assertSame([], self::at($this->read(), 'stage', 'guests'));
    }

    /**
     * A guest on the stage takes their Done back (undo, "Keep puzzling") and taps Done again: they are not back on the
     * stage by themselves - never after a Done without a tap of theirs (the invitation ends with the undo: voice taken
     * back, off the spotlight)
     */
    public function testAGuestWhoTakesTheirDoneBackIsNotOnTheStageAgainByItself(): void
    {
        $this->publish();
        $this->round("starts_at = '2026-10-14 11:50:00', stopwatch_status = 'running', stopwatch_started_at = '2026-10-14 11:50:00'");
        self::resetLiveVideoDoubles();
        self::turnRoundVideoOn($this->connection);
        $round = self::getContainer()->get(CompetitionRoundRepository::class)->get(OnlineRoundsFixture::ROUND_ONLINE_SOLO);
        self::giveVideoNumber($this->connection, $round, OnlineRoundsFixture::PARTICIPANT_CONNECTED, 'p:stageguest01');
        $this->hostOnAir();
        $tapId = Uuid::uuid7()->toString();
        $this->send('finish.button', $tapId, []);

        $day = self::getContainer()->get(StageDays::class)->ofScope(OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP, $this->scope);
        self::assertNotNull($day);
        self::cameraDeviceHere(self::getContainer(), OnlineRoundsFixture::PARTICIPANT_CONNECTED);
        self::assertNull(self::getContainer()->get(StageGuestActs::class)->ask($day, OnlineRoundsFixture::PARTICIPANT_CONNECTED, self::HOST));
        self::getContainer()->get(OnlineStageView::class)->forget($this->scope);
        $invite = self::at($this->read(), 'me', 'invite');
        self::assertIsString($invite);
        $this->postAsThePage('/api/compete/' . OnlineRoundsFixture::TOKEN_CONNECTED . '/stage/answer', ['inviteId' => $invite, 'answer' => 'join']);
        self::assertResponseIsSuccessful();
        self::assertSame([OnlineRoundsFixture::PARTICIPANT_CONNECTED], self::at($this->read(), 'stage', 'guests'));

        $this->send('finish.button.undone', Uuid::uuid7()->toString(), ['eventId' => $tapId]);
        self::assertSame('still_solving', $this->refused());
        $this->send('finish.button', Uuid::uuid7()->toString(), []);
        self::getContainer()->get(OnlineStageView::class)->forget($this->scope);

        self::assertSame([], self::at($this->read(), 'stage', 'guests'), 'back on the stage without a tap');
        self::assertSame('ended', $this->connection->fetchOne('SELECT status FROM studio_invite WHERE id = :id', ['id' => $invite]));
        self::assertSame(0, $this->connection->fetchOne('SELECT COUNT(*) FROM live_video_voice WHERE participant_id = :id', ['id' => OnlineRoundsFixture::PARTICIPANT_CONNECTED]));
    }

    /**
     * "Remove from video" (the studio's button, `online_live_video_ban`) ends the person's open invitations at once - the
     * stage's through StageGuestLeaves (off the spotlight, their voice back), the studio's as a Thank you - so neither
     * list shows them as joined or "lost" until LostStudioGuests notices them gone
     */
    public function testRemovedFromTheVideoEndsTheirInvitationsToTheStageAndTheStudio(): void
    {
        $this->publish();
        $this->round("starts_at = '2026-10-14 11:30:00'");
        self::resetLiveVideoDoubles();
        self::turnRoundVideoOn($this->connection);
        $round = self::getContainer()->get(CompetitionRoundRepository::class)->get(OnlineRoundsFixture::ROUND_ONLINE_SOLO);
        self::giveVideoNumber($this->connection, $round, OnlineRoundsFixture::PARTICIPANT_CONNECTED, 'p:stageguest01');
        $this->hostOnAir();

        $day = self::getContainer()->get(StageDays::class)->ofScope(OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP, $this->scope);
        self::assertNotNull($day);
        self::cameraDeviceHere(self::getContainer(), OnlineRoundsFixture::PARTICIPANT_CONNECTED);
        self::assertNull(self::getContainer()->get(StageGuestActs::class)->ask($day, OnlineRoundsFixture::PARTICIPANT_CONNECTED, self::HOST));
        self::getContainer()->get(OnlineStageView::class)->forget($this->scope);
        $invite = self::at($this->read(), 'me', 'invite');
        self::assertIsString($invite);
        $this->postAsThePage('/api/compete/' . OnlineRoundsFixture::TOKEN_CONNECTED . '/stage/answer', ['inviteId' => $invite, 'answer' => 'join']);
        self::assertResponseIsSuccessful();
        self::assertSame([OnlineRoundsFixture::PARTICIPANT_CONNECTED], self::at($this->read(), 'stage', 'guests'));

        // Asked to the round's studio as well (an older invitation, waiting for an answer)
        $studioInvite = Uuid::uuid7()->toString();
        $this->connection->executeStatement(
            "INSERT INTO studio_invite (id, round_id, participant_id, invited_by_id, status, place, invited_at)
             VALUES (:id, :round, :participant, :host, 'invited', 'studio', '2026-10-14 11:59:30')",
            ['id' => $studioInvite, 'round' => OnlineRoundsFixture::ROUND_ONLINE_SOLO, 'participant' => OnlineRoundsFixture::PARTICIPANT_CONNECTED, 'host' => self::HOST],
        );

        TestingLogin::asPlayer($this->browser, self::HOST);
        $this->postAsThePage('/en/online-rounds/' . OnlineRoundsFixture::ROUND_ONLINE_SOLO . '/live-video/ban', ['participantId' => OnlineRoundsFixture::PARTICIPANT_CONNECTED]);
        self::assertResponseIsSuccessful();

        self::assertSame('ended', $this->connection->fetchOne('SELECT status FROM studio_invite WHERE id = :id', ['id' => $invite]), 'off the stage');
        self::assertSame('ended', $this->connection->fetchOne('SELECT status FROM studio_invite WHERE id = :id', ['id' => $studioInvite]), 'the studio\'s invitation withdrawn');
        self::assertSame(0, $this->connection->fetchOne('SELECT COUNT(*) FROM live_video_voice WHERE participant_id = :id', ['id' => OnlineRoundsFixture::PARTICIPANT_CONNECTED]));
        self::getContainer()->get(OnlineStageView::class)->forget($this->scope);
        self::assertSame([], self::getContainer()->get(OnlineStageView::class)->compute($day)['guests'] ?? null);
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
        // Joining is going on air: the Stage has no Go live (venue-parts.md §3 "As built: A0")
        $this->act(StageAct::Join, 0);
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
     * @param array<string, mixed> $answer
     */
    private static function at(array $answer, string $part, string $key): mixed
    {
        $inner = $answer[$part] ?? null;

        return is_array($inner) ? ($inner[$key] ?? null) : null;
    }

    /**
     * @return array<string, mixed>
     */
    private function read(string $token = OnlineRoundsFixture::TOKEN_CONNECTED, string $query = ''): array
    {
        $this->browser->request('GET', '/api/compete/' . $token . '/stage' . $query);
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
