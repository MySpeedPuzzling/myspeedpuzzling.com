<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\OnlineAdvance;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\NullLogger;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Controller\Compete\ApiVenueController;
use SpeedPuzzling\Web\Message\CheckInToVenue;
use SpeedPuzzling\Web\Message\ConfirmVenuePartners;
use SpeedPuzzling\Web\Entity\CompetitionParticipant;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Entity\OnlineRound;
use SpeedPuzzling\Web\Exceptions\LoungeRefused;
use SpeedPuzzling\Web\Exceptions\StudioInviteRefused;
use SpeedPuzzling\Web\MessageHandler\SignalAdvanceRunMovedHandler;
use SpeedPuzzling\Web\Message\AnswerAdvanceRequest;
use SpeedPuzzling\Web\Message\AnswerCompetitionJoinInvite;
use SpeedPuzzling\Web\Message\AnswerStudioInvite;
use SpeedPuzzling\Web\Message\AskToSolveInAdvance;
use SpeedPuzzling\Web\Message\ClaimParticipantByToken;
use SpeedPuzzling\Web\Message\ConnectCompetitionParticipant;
use SpeedPuzzling\Web\Message\DeletePlayer;
use SpeedPuzzling\Web\Message\DropAdvanceRun;
use SpeedPuzzling\Web\Message\EditCompetitionRound;
use SpeedPuzzling\Web\Message\EnableOnlineRound;
use SpeedPuzzling\Web\Message\HideLoungeCamera;
use SpeedPuzzling\Web\Message\InviteToStudio;
use SpeedPuzzling\Web\Message\RecordRoundResults;
use SpeedPuzzling\Web\Message\ReleaseAdvanceRuns;
use SpeedPuzzling\Web\Message\ShowLoungeCamera;
use SpeedPuzzling\Web\Message\SignalAdvanceRunMoved;
use SpeedPuzzling\Web\Query\GetEventsOfAdvanceRun;
use SpeedPuzzling\Web\Services\LiveVideo\StudioLiveUpdates;
use SpeedPuzzling\Web\Services\Lounge\LoungeAccess;
use SpeedPuzzling\Web\Services\Lounge\LoungeDays;
use SpeedPuzzling\Web\Services\Lounge\LoungeSignal;
use SpeedPuzzling\Web\Services\Lounge\LoungeVenue;
use SpeedPuzzling\Web\Repository\OnlineRoundRepository;
use SpeedPuzzling\Web\Services\Lounge\LoungeWall;
use SpeedPuzzling\Web\Services\OnlineAdvance\AdvanceCamera;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineAccess;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlinePeople;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlinePeopleDirectory;
use SpeedPuzzling\Web\Services\Stage\StageGuestActs;
use SpeedPuzzling\Web\Repository\CompetitionRoundRepository;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlinePresence;
use SpeedPuzzling\Web\Services\RoundResultChangesParser;
use SpeedPuzzling\Web\Services\RoundStopwatchLiveUpdates;
use SpeedPuzzling\Web\Tests\ConcurrentRequestsCache;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\LiveVideoTesting;
use SpeedPuzzling\Web\Tests\MessageHandler\ParticipantsSheet\SheetChangeSets;
use SpeedPuzzling\Web\Tests\OnlineTimelapse\OnlineTimelapseScene;
use SpeedPuzzling\Web\Tests\OnlineVenue\OnlineVenueScene;
use SpeedPuzzling\Web\Tests\OverridesFeatureFlagEnv;
use SpeedPuzzling\Web\Tests\TestDouble\NullMercureHub;
use SpeedPuzzling\Web\Tests\TestDouble\RealtimeKitHttpMock;
use SpeedPuzzling\Web\Value\LiveVideoScope;
use SpeedPuzzling\Web\Value\LoungeDay;
use SpeedPuzzling\Web\Value\OnlineAccessContext;
use SpeedPuzzling\Web\Value\OnlineAdvanceAccess;
use SpeedPuzzling\Web\Value\OnlineJoinMember;
use SpeedPuzzling\Web\Value\OnlineToken;
use SpeedPuzzling\Web\Value\RoundClock;
use SpeedPuzzling\Web\Value\RoundResultField;
use SpeedPuzzling\Web\Value\StudioInviteAnswer;
use SpeedPuzzling\Web\Value\VenueTeam;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * A solve recorded in advance and the cameras (venue-parts.md §7 "The camera"): from "Show my code" until the round has
 * ended nobody but the hosts sees the camera of whoever solves or solved it in advance - in no lounge, on no strip, on no
 * wall, whoever looks. It comes back by their own tap only. And who solved the round before it ran is not "still solving"
 * while it runs.
 *
 * Another online round of the event was this morning, so its lounge is open; the round solved in advance is three weeks
 * later. Olivia, Arthur and Nora sit in the lounge, their cameras on.
 */
final class AdvanceRunInLoungeTest extends KernelTestCase
{
    use BuildsAdvanceRunScene;
    use LiveVideoTesting;
    use OverridesFeatureFlagEnv;
    use SheetChangeSets;

    private const string EVENT = AdvanceRunScene::COMPETITION;
    private const string LATER = AdvanceRunScene::ROUND;
    private const string MORNING = '018d0050-0000-7000-8000-00000000a001';
    private const string ARTHUR = AdvanceRunScene::PERSON;
    private const string OLIVIA = OnlineRoundsFixture::PARTICIPANT_CONNECTED;
    private const string SOLVED_AHEAD = 'solved_ahead';
    private const string NORA = OnlineRoundsFixture::PARTICIPANT_WITHOUT_TOKEN;

    private AdvanceRunScene $scene;
    private Connection $database;

    protected function setUp(): void
    {
        foreach (OnlineTimelapseScene::env() as $name => $value) {
            $this->overrideFeatureFlagEnvValue($name, $value);
        }

        self::bootKernel();
        // The shared answers are really kept between two reads
        self::getContainer()->set('cache.app', new ConcurrentRequestsCache());
        $this->scene = $this->scene();
        $this->database = self::getContainer()->get(Connection::class);
        $this->database->executeStatement('UPDATE online_entry SET active_device_id = NULL');

        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $later = $entityManager->find(CompetitionRound::class, self::LATER);
        self::assertNotNull($later);
        $now = self::getContainer()->get(ClockInterface::class)->now();
        $morning = new CompetitionRound(id: Uuid::fromString(self::MORNING), competition: $later->competition, name: 'Morning', minutesLimit: 60, startsAt: $now->modify('-30 minutes'), category: $later->category);
        // Over before the test begins: it opened the day's lounge
        $morning->startStopwatch($now->modify('-30 minutes'));
        $morning->stopStopwatch($now->modify('-1 minute'));
        $entityManager->persist($morning);
        $entityManager->persist(new OnlineRound(Uuid::uuid7(), $morning, $now->modify('-7 days'), null));
        $entityManager->flush();

        // Each was in the day's hall before
        foreach ([self::OLIVIA, self::ARTHUR, self::NORA] as $participantId) {
            self::giveVideoNumber($this->database, $morning, $participantId, 'p:' . $participantId);
        }

        foreach ([self::OLIVIA, self::ARTHUR, self::NORA] as $participantId) {
            $this->enter($participantId, self::MORNING);
            $this->cameraOn($participantId);
        }

        self::resetLiveVideoDoubles();
        $this->scene->allow();
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        $this->restoreFeatureFlagEnv();
    }

    public function testTheCameraOfWhoSolvesAheadIsOffForEverybodyUntilTheRoundHasEnded(): void
    {
        self::assertSame([self::ARTHUR, self::NORA, self::OLIVIA], $this->cameras());
        $this->hub()->reset();
        $run = $this->scene->prepare();

        // Out at once - not when an answer of before has run out - and every page is told, nothing about why
        self::assertSame([self::NORA, self::OLIVIA], $this->cameras());
        self::assertSame(['online.people', 'online.venue'], $this->signalled());
        self::assertSame(self::SOLVED_AHEAD, $this->refusalOfCamera(self::ARTHUR));

        $run = $this->scene->start($run);
        self::assertSame('still_solving', $this->refusalOfCamera(self::ARTHUR), 'filming: not in the lounge at all');
        $this->scene->pass(70);
        $this->scene->done($run);
        $this->scene->pass(15);
        $this->hub()->reset();

        foreach (
            [
            'sent' => function () use (&$run): void {
                $run = $this->scene->send($run);
            },
            'refused' => function () use (&$run): void {
                $run = $this->scene->refuse($run);
            },
            'accepted' => function () use (&$run): void {
                $run = $this->scene->accept($run);
            },
            'the round runs' => fn () => $this->scene->roundRan(5),
            ] as $when => $happens
        ) {
            $happens();
            self::assertNotContains(self::ARTHUR, $this->cameras(), $when);
            self::assertSame(self::SOLVED_AHEAD, $this->refusalOfCamera(self::ARTHUR), $when);
            self::assertSame([], $this->signalled(), $when . ': nothing changes for anybody');
        }

        // Over: back by their own tap, never by itself
        $this->scene->roundRan(61);
        self::getContainer()->get(RoundStopwatchLiveUpdates::class)->stopwatchChanged(self::LATER);
        self::assertSame([self::NORA, self::OLIVIA], $this->cameras());
        self::assertNull($this->refusalOfCamera(self::ARTHUR));
        self::assertSame([self::ARTHUR, self::NORA, self::OLIVIA], $this->cameras());
    }

    /**
     * Nobody can compare two screens: it hangs on that person alone, not on who looks
     */
    public function testEverybodyGetsTheSameAnswer(): void
    {
        $this->scene->sent();
        $this->enter(self::NORA, self::LATER);
        $this->scene->pass(5);

        foreach ([null, self::OLIVIA, self::NORA, self::ARTHUR] as $viewer) {
            self::assertSame([self::NORA, self::OLIVIA], $this->cameras($viewer));
        }
    }

    /**
     * What another page is sent about them is what it is sent about somebody who turned their camera off, also on the strip
     * and the Puzzle wall: with no other round that day, one missing there would say why. Only the video id is not there - as of
     * anybody who has not been in the hall yet - so their evidence camera of a live round finds no name and no place
     */
    public function testOthersAreSentNoReason(): void
    {
        $this->database->executeStatement('UPDATE online_round SET video_enabled = true, participants_see_each_other = true WHERE round_id = :round', ['round' => self::MORNING]);
        $sent = function (): array {
            $this->cameras();
            $olivia = $this->oliviaAtTheMorning();
            $people = array_column(self::getContainer()->get(OnlinePeople::class)->forParticipant($olivia)['people'], null, 'id');
            $video = $people[self::ARTHUR]['video'];
            unset($people[self::ARTHUR]['video']);
            $venue = self::getContainer()->get(LoungeVenue::class)->forViewer($this->day(), [], self::OLIVIA, $olivia->round);
            unset($venue['builtAtMs']);

            return [$video, $people, $venue];
        };
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new HideLoungeCamera(self::EVENT, $this->day()->scope, self::ARTHUR));
        $this->scene->pass(4);
        $tapped = $sent();
        $this->scene->accept($this->scene->sent());
        $this->scene->pass(4);
        $ahead = $sent();

        self::assertSame(['p:' . self::ARTHUR, null], [$tapped[0], $ahead[0]]);
        self::assertTrue($ahead[1][self::ARTHUR]['strip'] ?? null);
        self::assertSame($tapped[1], $ahead[1]);
        self::assertSame($tapped[2], $ahead[2]);
    }

    /**
     * A code that was never used: after its half an hour the start needs a new one, and the camera is theirs again
     */
    public function testACodeNobodyUsedBlocksNobodyForGood(): void
    {
        $this->scene->prepare();
        $this->scene->pass(29 * 60);
        self::assertSame(self::SOLVED_AHEAD, $this->refusalOfCamera(self::ARTHUR));
        $this->scene->pass(2 * 60);
        self::assertSame([self::NORA, self::OLIVIA], $this->cameras(), 'not by itself');
        self::assertNull($this->refusalOfCamera(self::ARTHUR));
        self::assertContains(self::ARTHUR, $this->cameras());

        // A new code: off again
        $this->scene->prepare();
        self::assertNotContains(self::ARTHUR, $this->cameras());
    }

    /**
     * A run left behind is a run of a round that has not ended
     */
    public function testARunLeftBehindKeepsTheCameraOffToo(): void
    {
        $run = $this->scene->running();
        $this->scene->pass((int) ceil(((int) $run->endsAtMs - $this->scene->nowMs()) / 1000) + 1);
        self::assertSame([self::NORA, self::OLIVIA], $this->cameras());
        self::assertSame(self::SOLVED_AHEAD, $this->refusalOfCamera(self::ARTHUR));
    }

    /**
     * Put off and made official by hand: there is nothing left to wait for
     */
    public function testARunReleasedByHandBlocksNobody(): void
    {
        $this->scene->accept($this->scene->sent());
        $this->database->executeStatement("UPDATE competition_round SET starts_at = :past WHERE id = :round", ['past' => self::getContainer()->get(ClockInterface::class)->now()->modify('-1 day')->format('Y-m-d H:i:s'), 'round' => self::LATER]);
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        self::assertSame(self::SOLVED_AHEAD, $this->refusalOfCamera(self::ARTHUR));
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new ReleaseAdvanceRuns(self::EVENT, self::LATER, byHand: true), [new ReceivedStamp('async')]);
        self::assertNull($this->refusalOfCamera(self::ARTHUR));
    }

    /**
     * The same people in every place that lists cameras: Arthur solved a later round in advance and solves this one live,
     * his camera in the hall for the hosts; Nora and Olivia are there as ever
     */
    public function testNoPlaceShowsTheirCamera(): void
    {
        $this->database->executeStatement('UPDATE online_round SET video_enabled = true, participants_see_each_other = true, studio_enabled = true WHERE round_id = :round', ['round' => self::MORNING]);
        $this->database->executeStatement("UPDATE online_round SET camera_mode = 'required'");
        $this->database->executeStatement("UPDATE competition_round SET stopwatch_status = 'running', stopwatch_started_at = :at WHERE id = :round", ['at' => self::getContainer()->get(ClockInterface::class)->now()->modify('-5 minutes')->format('Y-m-d H:i:s'), 'round' => self::MORNING]);
        $this->database->executeStatement("INSERT INTO online_entry (id, entry_id, active_device_id, review_status, first_seen_at) SELECT gen_uuid_v7(), id, :device, 'pending', :at FROM competition_participant_round WHERE participant_id = :arthur AND round_id = :round", ['at' => self::getContainer()->get(ClockInterface::class)->now()->format('Y-m-d H:i:s'), 'device' => 'arthurs-phone', 'arthur' => self::ARTHUR, 'round' => self::MORNING]);
        // He solves this round live: the studio refuses him as anybody still solving (since 2026-12-20, venue-parts.md "As built: E2")
        self::assertSame(['drawn' => true, 'studio' => false, 'organiser' => true, 'hostsOnly' => null], $this->placesShowingArthur());
        self::assertContains(self::ARTHUR, $this->stageWallOfTheHosts());

        $this->scene->sent();

        self::assertSame(['drawn' => false, 'studio' => false, 'organiser' => true, 'hostsOnly' => $this->nameOf(self::LATER)], $this->placesShowingArthur());
        self::assertNotContains(self::ARTHUR, $this->cameras(self::OLIVIA));
        // The stage's Live scene shows everybody what its preview shows the hosts: never their camera (venue-parts.md §3 "As built: Live")
        self::assertNotContains(self::ARTHUR, $this->stageWallOfTheHosts());
        self::assertContains(self::NORA, $this->stageWallOfTheHosts());
    }

    /**
     * Their voice in the lounge is heard and named as anybody's: the page plays a voice by its id - with it goes that no
     * connection of theirs is their camera, so whatever camera is under that id is not shown
     */
    public function testTheirVoiceIsHeardWithoutACameraBesideIt(): void
    {
        $this->database->executeStatement('UPDATE online_round SET video_enabled = true, participants_see_each_other = true WHERE round_id = :round', ['round' => self::MORNING]);
        $this->scene->sent();
        $this->database->executeStatement(
            "INSERT INTO live_video_voice (id, competition_id, scope, participant_id, custom_participant_id, allowed_at) VALUES (gen_uuid_v7(), :event, :scope, :arthur, :identity, :at)",
            ['event' => self::EVENT, 'scope' => $this->day()->scope, 'arthur' => self::ARTHUR, 'identity' => 'p:' . self::ARTHUR, 'at' => self::getContainer()->get(ClockInterface::class)->now()->format('Y-m-d H:i:s')],
        );
        $olivia = $this->oliviaAtTheMorning();
        $arthur = array_column(self::getContainer()->get(OnlinePeople::class)->forParticipant($olivia)['people'], null, 'id')[self::ARTHUR];

        self::assertSame('p:' . self::ARTHUR, $arthur['video']);
        self::assertArrayHasKey('cameraConnection', $arthur);
        self::assertNull($arthur['cameraConnection']);
        self::assertTrue($arthur['strip'] ?? null);
    }

    public function testAPairIsFilmingTogether(): void
    {
        $team = Uuid::uuid7()->toString();
        $this->database->executeStatement("UPDATE competition_round SET category = 'duo', team_size = 2 WHERE id = :round", ['round' => self::LATER]);
        $this->database->executeStatement('INSERT INTO competition_team (id, round_id, name) VALUES (:id, :round, :name)', ['id' => $team, 'round' => self::LATER, 'name' => 'Two Corners']);
        $this->database->executeStatement('UPDATE competition_participant_round SET team_id = :team WHERE round_id = :round', ['team' => $team, 'round' => self::LATER]);
        $this->database->executeStatement('UPDATE competition_team SET online_captain_round_id = :captain WHERE id = :team', ['team' => $team, 'captain' => OnlineRoundsFixture::ENTRY_CONNECTED]);
        self::getContainer()->get(EntityManagerInterface::class)->clear();

        $this->scene->start($this->scene->prepare(self::OLIVIA), self::OLIVIA);

        self::assertSame([self::NORA], $this->cameras());
        $this->scene->pass(70 * 60);
        self::assertSame([self::NORA], $this->cameras());
    }

    /**
     * The same person in another event of the day: their account is what both know
     */
    public function testTheLoungeOfAnotherEventKnowsToo(): void
    {
        $round = $this->database->fetchAssociative("SELECT id, competition_id FROM competition_round WHERE competition_id <> :id AND category = 'solo' ORDER BY id LIMIT 1", ['id' => self::EVENT]);
        self::assertIsArray($round);
        self::assertIsString($round['id']);
        self::assertIsString($round['competition_id']);
        $other = strtolower($round['competition_id']);
        $this->database->executeStatement('UPDATE competition SET is_online = true WHERE id = :id', ['id' => $other]);
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new EnableOnlineRound($other, $round['id'], AdvanceRunScene::HOST));
        // Not only for whoever has finished, the preset of an event new to online timing
        $this->database->executeStatement('UPDATE competition SET online_lounge_opens = NULL WHERE id = :id', ['id' => $other]);
        $there = Uuid::uuid7()->toString();
        $this->database->executeStatement("INSERT INTO competition_participant (id, name, competition_id, player_id, source) VALUES (:id, 'Olivia Elsewhere', :event, :player, 'imported')", ['id' => $there, 'event' => $other, 'player' => PlayerFixture::PLAYER_REGULAR]);
        $known = static function () use ($other, $there): array {
            $row = array_find(self::getContainer()->get(OnlinePeopleDirectory::class)->of($other)['people'], static fn (array $row): bool => $row['id'] === $there);
            self::assertNotNull($row);

            return [$row['filmingUntilMs'], self::getContainer()->get(AdvanceCamera::class)->staysOffFor($row) !== null];
        };
        $this->database->executeStatement("UPDATE competition_round SET starts_at = :now, stopwatch_started_at = :now, stopwatch_stopped_at = :now, stopwatch_status = 'stopped' WHERE id = :id", ['now' => self::getContainer()->get(ClockInterface::class)->now()->format('Y-m-d H:i:s'), 'id' => $round['id']]);
        $this->cameraOn($there, $other, $round['id']);
        $inTheirLounge = function () use ($other, $there, $round): array {
            self::getContainer()->get(OnlinePresence::class)->seen($other, $there, 'laptop-' . $there, $this->scene->nowMs());

            return array_column(self::getContainer()->get(LoungeVenue::class)->of($this->day($round['id']))['cameras'], 'id');
        };
        // The people are one shared answer: read a moment before the start, it is not served after it
        self::assertSame([null, false], $known());
        self::assertSame([$there], $inTheirLounge());
        $run = $this->scene->start($this->scene->prepare(self::OLIVIA), self::OLIVIA);
        self::assertSame([$run->endsAtMs, true], $known());
        self::assertSame([], $inTheirLounge());
        // Until the round has ended there, whatever happens here
        $this->scene->pass(70 * 60);
        self::assertTrue($known()[1]);
        $this->scene->roundRan(61);
        $this->scene->pass(4);
        self::assertFalse($known()[1]);
    }

    /**
     * The account is deleted while its run is on: the run counts for nothing, the live round is no longer solved
     */
    public function testADeletedAccountHasSolvedNothingAhead(): void
    {
        $this->scene->start($this->scene->prepare(self::OLIVIA), self::OLIVIA);
        $advance = static fn (): array => array_map(
            static fn (array $ahead): array => array_column($ahead, 'round'),
            array_column(self::getContainer()->get(OnlinePeopleDirectory::class)->of(self::EVENT)['people'], 'ahead', 'id'),
        );
        self::assertSame([self::LATER], $advance()[self::OLIVIA]);
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new DeletePlayer(PlayerFixture::PLAYER_REGULAR));
        self::assertNotContains([self::LATER], $advance());
    }

    /**
     * Without a camera in a lounge, and never in the hall, nothing is told to anybody, and what others are sent about them stays as it was
     */
    public function testWithoutACameraNobodyCanTell(): void
    {
        $this->database->executeStatement('DELETE FROM online_lounge_camera WHERE participant_id = :id', ['id' => self::ARTHUR]);
        $this->database->executeStatement('DELETE FROM live_video_member WHERE participant_id = :id', ['id' => self::ARTHUR]);
        $this->hub()->reset();
        $run = $this->scene->accept($this->scene->sent());
        self::assertSame([], $this->signalled());

        $this->scene->roundRan(5);
        self::assertSame([self::ARTHUR => [self::LATER]], $this->access()->solvingRoundsAmong($this->day(), [self::ARTHUR]), 'on the strip like anybody who has not turned up');
        self::assertSame([], $this->access()->stillSolvingAmong($this->day(), [self::ARTHUR]), 'their own lounge knows better');
        self::assertTrue($run->isHeld());
    }

    /**
     * Their own recording is the round that switches a microphone off; the live one, which they never solve, does not - also
     * once their result is official
     */
    public function testAMicrophoneOpenedAfterTheirRecordingStaysOnThroughTheLiveRound(): void
    {
        $this->enter(self::NORA, self::LATER);
        $this->microphoneOn(self::ARTHUR);
        $this->scene->pass(5);
        $run = $this->scene->accept($this->scene->sent());
        self::assertSame([], $this->microphones(), 'opened before they recorded');

        $this->database->executeStatement('DELETE FROM live_video_voice');
        $this->microphoneOn(self::ARTHUR);
        $this->microphoneOn(self::NORA);
        self::assertSame([self::ARTHUR, self::NORA], $this->microphones());
        $this->scene->pass(400);
        $this->scene->roundRan(5);
        self::assertSame([self::ARTHUR], $this->microphones(), 'the live round');

        $this->scene->pass(3600);
        $this->database->executeStatement('UPDATE online_advance_run SET released_at = :now WHERE id = :id', ['now' => self::getContainer()->get(ClockInterface::class)->now()->format('Y-m-d H:i:s'), 'id' => $run->id->toString()]);
        self::getContainer()->get(OnlinePeopleDirectory::class)->forget(self::EVENT);
        self::assertSame([self::ARTHUR], $this->microphones(), 'official');
    }

    /**
     * @return list<string>
     */
    private function microphones(): array
    {
        foreach ([self::ARTHUR, self::NORA] as $participantId) {
            self::getContainer()->get(OnlinePresence::class)->seen(self::EVENT, $participantId, 'laptop-' . $participantId, $this->scene->nowMs());
        }

        self::getContainer()->get(EntityManagerInterface::class)->clear();

        return self::getContainer()->get(LoungeVenue::class)->compute($this->day())['voices'];
    }

    private function microphoneOn(string $participantId): void
    {
        $this->database->executeStatement(
            'INSERT INTO live_video_voice (id, competition_id, scope, participant_id, custom_participant_id, allowed_at, presence_round_id, presence_key) VALUES (gen_uuid_v7(), :event, :scope, :participant, :identity, :at, :round, :participant)',
            ['event' => self::EVENT, 'scope' => $this->day()->scope, 'participant' => $participantId, 'identity' => 'p:' . $participantId, 'at' => self::getContainer()->get(ClockInterface::class)->now()->format('Y-m-d H:i:s'), 'round' => self::MORNING],
        );
    }

    public function testWhoSolvedInAdvanceIsNotSolvingWhileTheRoundRuns(): void
    {
        $this->scene->accept($this->scene->sent());
        $this->scene->roundRan(5);

        // Olivia is solving now, Nora is not in the round - and Arthur solved it weeks ago: in the lounge, without a camera
        self::assertSame([self::NORA], $this->cameras());
        self::assertSame(self::SOLVED_AHEAD, $this->refusalOfCamera(self::ARTHUR));
        self::assertSame('still_solving', $this->refusalOfCamera(self::OLIVIA));
    }

    /**
     * The host dropped the run (no Done in it): the live round is theirs again, and they are solving it
     */
    public function testADroppedRunLeavesThemSolvingTheLiveRound(): void
    {
        $run = $this->scene->running();
        $this->scene->pass(31 * 60);
        $this->scene->roundRan(5);
        self::assertNotContains(self::ARTHUR, $this->cameras());
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new DropAdvanceRun(self::EVENT, self::LATER, $run->id->toString(), AdvanceRunScene::HOST, $run->status));

        self::assertSame([self::ARTHUR => true], $this->access()->stillSolvingAmong($this->day(), [self::ARTHUR]));
        self::assertNotContains(self::ARTHUR, $this->cameras());
    }

    /**
     * The host's yes puts somebody of the event into the round: the open pages are told, as by every other way in
     */
    public function testAYesThatEntersSomebodyOfTheEventIsTold(): void
    {
        $this->scene->allow(OnlineAdvanceAccess::Link);
        $request = Uuid::uuid7()->toString();
        $bus = self::getContainer()->get(MessageBusInterface::class);
        $bus->dispatch(new AskToSolveInAdvance($request, self::EVENT, self::LATER, 'Nora Notoken', null, OnlineToken::generate()));
        $this->hub()->reset();

        $bus->dispatch(new AnswerAdvanceRequest(self::EVENT, self::LATER, $request, AdvanceRunScene::HOST, true, self::NORA));

        self::assertSame(['online.board', 'online.people', 'online.venue'], $this->signalled());
    }

    /**
     * @return list<string> participant ids
     */
    private function stageWallOfTheHosts(): array
    {
        $container = self::getContainer();
        $container->get(EntityManagerInterface::class)->clear();
        $round = $container->get(EntityManagerInterface::class)->find(CompetitionRound::class, self::MORNING);
        self::assertInstanceOf(CompetitionRound::class, $round);

        return array_column($container->get(LoungeWall::class)->forHosts($round, $container->get(OnlineRoundRepository::class)->ofRound(self::MORNING)), 'id');
    }

    /**
     * @return array{drawn: bool, studio: bool, organiser: bool, hostsOnly: null|string}
     */
    private function placesShowingArthur(): array
    {
        $container = self::getContainer();
        $entityManager = $container->get(EntityManagerInterface::class);
        $entityManager->clear();
        $olivia = $container->get(OnlineAccess::class)->forToken(OnlineRoundsFixture::TOKEN_CONNECTED);
        self::assertSame(self::MORNING, $olivia->round?->id->toString());
        $people = $container->get(OnlinePeople::class);
        $seen = array_column($people->forParticipant($olivia)['people'], null, 'id');
        $loungeDay = $container->get(LoungeDays::class)->ofRound($olivia->round);
        self::assertNotNull($loungeDay);
        $wall = array_column($container->get(LoungeWall::class)->forViewer($olivia, $loungeDay, []), 'id');

        // On both lists at any time - nobody can tell by one who is missing; without a video id the page has nothing to draw
        foreach ([self::NORA, self::ARTHUR] as $participantId) {
            self::assertTrue($seen[$participantId]['strip'] ?? false);
            self::assertContains($participantId, $wall);
        }

        $drawn = $seen[self::ARTHUR]['video'] !== null;
        self::assertNotNull($seen[self::NORA]['video']);
        $organiser = array_column($people->forOrganiser($olivia->round)['people'], 'video', 'id');

        try {
            $container->get(MessageBusInterface::class)->dispatch(new InviteToStudio(self::EVENT, self::MORNING, self::ARTHUR, AdvanceRunScene::HOST));
            $studio = true;
            $this->database->executeStatement('DELETE FROM studio_invite');
        } catch (StudioInviteRefused $refused) {
            self::assertContains($refused->reason, [self::SOLVED_AHEAD, StudioInviteRefused::STILL_SOLVING]);
            $studio = false;
        }

        return [
            'drawn' => $drawn,
            'studio' => $studio,
            'organiser' => ($organiser[self::ARTHUR] ?? null) !== null,
            'hostsOnly' => $people->forParticipant($container->get(OnlineAccess::class)->forToken(AdvanceRunScene::TOKEN))['cameraHostsOnly'],
        ];
    }

    private function nameOf(string $roundId): string
    {
        $name = $this->database->fetchOne('SELECT name FROM competition_round WHERE id = :id', ['id' => $roundId]);
        self::assertIsString($name);

        return $name;
    }

    /**
     * On air when they ask for their code: off the air, as by the host's own "Thank you" - and their participant in the studio
     * is deleted at RealtimeKit, which ends their connection and every key they still have
     */
    public function testAGuestOnAirGoesOffTheAir(): void
    {
        $this->database->executeStatement('UPDATE online_round SET video_enabled = true, studio_enabled = true WHERE round_id = :round', ['round' => self::MORNING]);
        $this->onAir(self::ARTHUR);
        $this->inTheStudioOfRealtimeKit(self::ARTHUR, 'arthur-in-the-studio');
        self::assertSame([], $this->deletedAtRealtimeKit());

        $this->scene->prepare();

        self::assertSame('ended', $this->database->fetchOne('SELECT status FROM studio_invite'));
        self::assertSame(['arthur-in-the-studio'], $this->deletedAtRealtimeKit());
    }

    /**
     * On the stage when they ask for their code (venue-parts.md §3 "As built: E2"): they leave it as by a host's "Thank you" -
     * the invitation ends, off the spotlight - and the studio is left alone (a stage invitation is no studio invitation, so
     * ending it as one was refused and tried again for ever)
     */
    public function testAGuestOnTheStageLeavesIt(): void
    {
        $this->database->executeStatement('UPDATE online_round SET video_enabled = true, studio_enabled = true WHERE round_id = :round', ['round' => self::MORNING]);
        $invite = Uuid::uuid7()->toString();
        $this->database->insert('studio_invite', [
            'id' => $invite,
            'round_id' => self::MORNING,
            'participant_id' => self::ARTHUR,
            'invited_by_id' => AdvanceRunScene::HOST,
            'invited_at' => self::getContainer()->get(ClockInterface::class)->now()->modify('-1 minute')->format('Y-m-d H:i:s'),
            'answered_at' => self::getContainer()->get(ClockInterface::class)->now()->modify('-30 seconds')->format('Y-m-d H:i:s'),
            'status' => 'joined',
            'place' => 'stage',
        ]);

        $this->scene->prepare();

        self::assertSame('ended', $this->database->fetchOne('SELECT status FROM studio_invite WHERE id = :id', ['id' => $invite]));
        self::assertSame([], $this->deletedAtRealtimeKit(), 'nobody of the studio is touched');
    }

    /**
     * The round has ended, their camera is on again by their own tap, they are on air - and a host starts the round anew: the
     * camera is switched off for good, not only hidden until the next end
     */
    public function testAfterAResetOfTheEndedRoundOnlyTheirTapBringsTheCameraBack(): void
    {
        $this->database->executeStatement('UPDATE online_round SET video_enabled = true, studio_enabled = true WHERE round_id = :round', ['round' => self::MORNING]);
        $this->scene->sent();
        $this->scene->roundRan(61);
        $this->clockChanged();
        self::assertNull($this->refusalOfCamera(self::ARTHUR));
        self::assertContains(self::ARTHUR, $this->cameras());
        $invite = $this->onAir(self::ARTHUR);

        // Olivia is in that round: solving it now
        $this->scene->roundRan(1);
        $this->clockChanged();
        self::assertSame([self::NORA], $this->cameras());
        self::assertSame('ended', $this->database->fetchOne('SELECT status FROM studio_invite WHERE id = :id', ['id' => $invite]));

        $this->scene->roundRan(61);
        $this->clockChanged();
        $this->assertTheCameraStaysOffAfterTheEnd(self::ARTHUR);
        // Their own tap
        self::assertNull($this->refusalOfCamera(self::ARTHUR));
        self::assertContains(self::ARTHUR, $this->cameras());
    }

    /**
     * Told "your camera stays off until that round is over", nothing turns it on for them when it was: the page says that it
     * can be turned on again and they tap - also after the result became official, and on the next visit that day. A day
     * later their page behaves as anybody's.
     */
    public function testWhoRecordedTurnsTheCameraOnAgainByTheirOwnTap(): void
    {
        $this->database->executeStatement('DELETE FROM online_lounge_camera');
        $run = $this->scene->accept($this->scene->sent());
        $token = $this->linkOf(self::ARTHUR);
        $this->morningIsOver();
        self::assertSame(['off', false, false], $this->cameraOnTheirPage($token), 'their round is still to come');

        $this->scene->roundRan(61);
        $this->clockChanged();
        self::assertSame(['off', false, true], $this->cameraOnTheirPage($token));
        // Others: as it was
        self::assertSame(['off', true, false], $this->cameraOnTheirPage($this->linkOf(self::NORA)));

        $this->database->executeStatement('UPDATE online_advance_run SET released_at = :now WHERE id = :id', ['now' => self::getContainer()->get(ClockInterface::class)->now()->format('Y-m-d H:i:s'), 'id' => $run->id->toString()]);
        self::assertSame(['off', false, true], $this->cameraOnTheirPage($token), 'official');

        self::assertNull($this->refusalOfCamera(self::ARTHUR));
        self::assertSame(['on', false, false], $this->cameraOnTheirPage($token), 'their tap');
        $hide = fn (bool $byTheRule): mixed => self::getContainer()->get(MessageBusInterface::class)->dispatch(new HideLoungeCamera(self::EVENT, $this->day()->scope, self::ARTHUR, solvedInAdvance: $byTheRule));
        $hide(false);
        self::assertSame(['off', false, false], $this->cameraOnTheirPage($token), 'they turned it off: not said at every reload');
        // Switched off by the rule (the round ran again): nobody's tap, so it is said once more
        self::assertNull($this->refusalOfCamera(self::ARTHUR));
        $hide(true);
        self::assertSame(['off', false, true], $this->cameraOnTheirPage($token));

        $this->database->executeStatement('DELETE FROM online_lounge_camera');
        $this->database->executeStatement('UPDATE competition_round SET starts_at = :before, stopwatch_started_at = :before WHERE id = :round', ['before' => self::getContainer()->get(ClockInterface::class)->now()->modify('-1 day')->format('Y-m-d H:i:s'), 'round' => self::LATER]);
        self::assertSame(['off', true, false], $this->cameraOnTheirPage($token), 'a round of yesterday');
    }

    /**
     * ... as with a longer time limit saved after the end: the round runs again
     */
    public function testALongerTimeLimitAfterTheEndSwitchesTheCameraOff(): void
    {
        $this->scene->sent();
        $this->scene->roundRan(61);
        $this->clockChanged();
        self::assertNull($this->refusalOfCamera(self::ARTHUR));
        $round = self::getContainer()->get(EntityManagerInterface::class)->find(CompetitionRound::class, self::LATER);
        self::assertNotNull($round);

        self::getContainer()->get(MessageBusInterface::class)->dispatch(new EditCompetitionRound(
            roundId: self::LATER,
            competitionId: self::EVENT,
            name: $round->name,
            minutesLimit: 120,
            startsAt: $round->startsAt,
            timezone: $round->displayTimezone(),
            badgeBackgroundColor: null,
            badgeTextColor: null,
            category: $round->category,
        ));

        self::assertTrue($this->isSwitchedOff(self::ARTHUR));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function waysIntoALineUp(): iterable
    {
        yield 'a host puts them into the pair in the participants sheet' => ['sheet'];
        yield 'a host types the pair in at the results desk' => ['desk'];
        yield 'a host confirms the partner they named' => ['confirm'];
        yield 'a host confirms them while the round runs' => ['late'];
    }

    /**
     * Nora comes into a pair that has a recording, her camera on: the puzzle of that round may be on her table too
     */
    #[DataProvider('waysIntoALineUp')]
    public function testWhoComesIntoALineUpWithARecordingIsSwitchedOff(string $way): void
    {
        $team = null;
        $venueId = '';
        $atTheDoor = in_array($way, ['confirm', 'late'], true);

        if ($way === 'sheet' || $atTheDoor) {
            $this->roundOfPairs();
            $team = $this->pairOf(self::ARTHUR);
            $this->scene->sent();
        } else {
            // Recorded alone, then the round is made one of pairs
            $this->scene->sent();
            $this->roundOfPairs();
            $this->enter(self::NORA, self::LATER);
        }

        $bus = self::getContainer()->get(MessageBusInterface::class);
        $checkIn = Uuid::uuid7()->toString();

        if ($atTheDoor) {
            $this->enter(self::NORA, self::LATER);
            $venueId = OnlineVenueScene::build($this->database, $bus);
            self::getContainer()->get(EntityManagerInterface::class)->clear();
        }

        self::assertSame([self::NORA, self::OLIVIA], $this->cameras());

        if ($atTheDoor) {
            $bus->dispatch(new CheckInToVenue($checkIn, $venueId, self::EVENT, OnlineVenueScene::PASSCODE, null, 'Nora Notoken', null, 'the-form', teams: [new VenueTeam(self::LATER, [new OnlineJoinMember('Arthur Anonymous')])]));
            self::assertFalse($this->isSwitchedOff(self::NORA), 'Her word alone gets her into no pair with a recording');

            if ($way === 'late') {
                $this->scene->roundRan(1);
                self::getContainer()->get(EntityManagerInterface::class)->clear();
            }

            $bus->dispatch(new ConfirmVenuePartners(self::EVENT, $checkIn, true, partners: [self::LATER => [self::ARTHUR]]));
        } elseif ($team !== null) {
            $applied = $this->applySheetChanges([self::sheetGroup(self::placeChange(self::NORA, self::LATER, 'out', 'team:' . $team))], competitionId: self::EVENT);
            self::assertSame(['applied'], self::groupStatuses($applied));
        } else {
            self::getContainer()->get(MessageBusInterface::class)->dispatch(new RecordRoundResults(self::EVENT, self::LATER, AdvanceRunScene::HOST, RoundResultChangesParser::parse([[
                'clientChangeId' => Uuid::uuid7()->toString(),
                'newEntry' => ['clientEntryId' => Uuid::uuid7()->toString(), 'kind' => 'team', 'name' => 'Two Corners', 'members' => [['participantId' => self::ARTHUR], ['participantId' => self::NORA]]],
                'field' => RoundResultField::TableNumber->value,
                'from' => null,
                'to' => 12,
            ]])));
        }

        self::assertTrue($this->isSwitchedOff(self::NORA));
        // Olivia solves the round that runs: out of the lounge meanwhile
        self::assertSame($way === 'late' ? [] : [self::OLIVIA], $this->cameras());
        $this->scene->roundRan(61);
        $this->clockChanged();
        $this->assertTheCameraStaysOffAfterTheEnd(self::NORA);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function waysToAnAccount(): iterable
    {
        yield 'an invitation into the pair accepted' => ['invitation'];
        yield 'the claim link of the pair\'s member' => ['claim link'];
        yield 'the personal link of the pair\'s member, signed in' => ['personal link'];
    }

    /**
     * The pair's second one is only a name until their account says "that is me" - and that account sits in the lounge of
     * another event with the camera on
     */
    #[DataProvider('waysToAnAccount')]
    public function testAnAccountThatComesIntoALineUpWithARecordingIsSwitchedOffElsewhereToo(string $way): void
    {
        $player = PlayerFixture::PLAYER_WITH_FAVORITES;
        [$other, $round] = $this->anotherEventToday();
        $there = Uuid::uuid7()->toString();
        $this->database->executeStatement("INSERT INTO competition_participant (id, name, competition_id, player_id, source) VALUES (:id, 'Mia Elsewhere', :event, :player, 'imported')", ['id' => $there, 'event' => $other, 'player' => $player]);
        $this->cameraOn($there, $other, $round);
        $this->roundOfPairs();
        $team = $this->pairOf(self::ARTHUR);
        $member = Uuid::uuid7()->toString();
        $entry = Uuid::uuid7()->toString();
        $token = OnlineToken::generate();
        $this->database->executeStatement('UPDATE competition SET is_draft = false WHERE id = :id', ['id' => self::EVENT]);
        $this->database->executeStatement("INSERT INTO competition_participant (id, name, competition_id, source, claim_token) VALUES (:id, 'Mia', :event, 'join_link', :token)", ['id' => $member, 'event' => self::EVENT, 'token' => $token]);
        $this->database->executeStatement('INSERT INTO competition_participant_round (id, participant_id, round_id, team_id) VALUES (:id, :participant, :round, :team)', ['id' => $entry, 'participant' => $member, 'round' => self::LATER, 'team' => $team]);
        $invite = Uuid::uuid7()->toString();
        $this->database->executeStatement('INSERT INTO competition_join_invite (id, participant_round_id, invited_player_id, created_at) VALUES (:id, :entry, :player, :at)', ['id' => $invite, 'entry' => $entry, 'player' => $player, 'at' => self::getContainer()->get(ClockInterface::class)->now()->format('Y-m-d H:i:s')]);
        $this->scene->sent();
        self::assertFalse($this->isSwitchedOff($there));

        self::getContainer()->get(MessageBusInterface::class)->dispatch(match ($way) {
            'invitation' => new AnswerCompetitionJoinInvite(self::EVENT, $invite, $player, true),
            'claim link' => new ClaimParticipantByToken(self::EVENT, $token, $player),
            default => new ConnectCompetitionParticipant(self::EVENT, $player, $member),
        });

        self::assertTrue($this->isSwitchedOff($there));
    }

    /**
     * Long after the round: nobody's camera goes off because somebody is put into a pair
     */
    public function testARecordingOfAnEndedRoundSwitchesNobodyOff(): void
    {
        $this->roundOfPairs();
        $team = $this->pairOf(self::ARTHUR);
        $this->scene->sent();
        $this->scene->roundRan(61);
        $this->clockChanged();

        $this->applySheetChanges([self::sheetGroup(self::placeChange(self::NORA, self::LATER, 'out', 'team:' . $team))], competitionId: self::EVENT);

        self::assertFalse($this->isSwitchedOff(self::NORA));
        self::assertContains(self::NORA, $this->cameras());
    }

    /**
     * One camera cannot be switched off now: the others are - and it is tried again on the queue, where it fails for
     * everybody to see instead of in a line of a log
     */
    public function testACameraThatCouldNotBeSwitchedOffIsTriedAgain(): void
    {
        $this->roundOfPairs();
        $team = $this->pairOf(self::ARTHUR);
        $this->enter(self::NORA, self::LATER);
        $this->database->executeStatement('UPDATE competition_participant_round SET team_id = :team WHERE participant_id = :nora AND round_id = :round', ['team' => $team, 'nora' => self::NORA, 'round' => self::LATER]);
        $run = $this->scene->sent();
        $this->database->executeStatement('UPDATE online_lounge_camera SET turned_off_at = NULL');
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        $transport = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $transport);
        $transport->reset();

        $this->handlerFailingFor(self::ARTHUR)(new SignalAdvanceRunMoved($run->id->toString(), cameraGoes: true));

        self::assertSame([false, true], [$this->isSwitchedOff(self::ARTHUR), $this->isSwitchedOff(self::NORA)]);
        $again = array_values(array_filter(array_map(static fn (Envelope $envelope): object => $envelope->getMessage(), $transport->getSent()), static fn (object $message): bool => $message instanceof SignalAdvanceRunMoved));
        self::assertCount(1, $again);

        // On the queue: the failure is Messenger's, with its retries and the failed queue
        try {
            $this->handlerFailingFor(self::ARTHUR)($again[0]);
            self::fail('A failure on the queue must not be swallowed.');
        } catch (\RuntimeException $failed) {
            self::assertSame('The lounge is busy.', $failed->getMessage());
        }

        self::getContainer()->get(MessageBusInterface::class)->dispatch($again[0], [new ReceivedStamp('async')]);
        self::assertTrue($this->isSwitchedOff(self::ARTHUR));

        // Tried again only after the round's end: the camera they turned on since is theirs
        $this->scene->roundRan(61);
        $this->clockChanged();
        self::assertNull($this->refusalOfCamera(self::ARTHUR));
        self::getContainer()->get(MessageBusInterface::class)->dispatch($again[0], [new ReceivedStamp('async')]);
        self::assertFalse($this->isSwitchedOff(self::ARTHUR));
    }

    private function handlerFailingFor(string $participantId): SignalAdvanceRunMovedHandler
    {
        $container = self::getContainer();
        $bus = new class ($container->get(MessageBusInterface::class), $participantId) implements MessageBusInterface {
            public function __construct(private readonly MessageBusInterface $bus, private readonly string $participantId)
            {
            }

            public function dispatch(object $message, array $stamps = []): Envelope
            {
                if ($message instanceof HideLoungeCamera && $message->participantId === $this->participantId) {
                    throw new \RuntimeException('The lounge is busy.');
                }

                return $this->bus->dispatch($message, $stamps);
            }
        };

        return new SignalAdvanceRunMovedHandler(
            $container->get(OnlinePeopleDirectory::class),
            $container->get(GetEventsOfAdvanceRun::class),
            $container->get(AdvanceCamera::class),
            $container->get(LoungeDays::class),
            $container->get(StudioLiveUpdates::class),
            $container->get(CompetitionRoundRepository::class),
            $container->get(StageGuestActs::class),
            $bus,
            $container->get(ClockInterface::class),
            new NullLogger(),
        );
    }

    private function roundOfPairs(): void
    {
        $this->database->executeStatement("UPDATE competition_round SET category = 'duo', team_size = 2 WHERE id = :round", ['round' => self::LATER]);
        self::getContainer()->get(EntityManagerInterface::class)->clear();
    }

    private function pairOf(string $participantId): string
    {
        $team = Uuid::uuid7()->toString();
        $this->database->executeStatement('INSERT INTO competition_team (id, round_id, name) VALUES (:id, :round, :name)', ['id' => $team, 'round' => self::LATER, 'name' => 'Two Corners']);
        $this->database->executeStatement('UPDATE competition_participant_round SET team_id = :team WHERE round_id = :round AND participant_id = :participant', ['team' => $team, 'round' => self::LATER, 'participant' => $participantId]);
        $this->database->executeStatement('UPDATE competition_team SET online_captain_round_id = (SELECT id FROM competition_participant_round WHERE round_id = :round AND participant_id = :participant) WHERE id = :team', ['team' => $team, 'round' => self::LATER, 'participant' => $participantId]);
        self::getContainer()->get(EntityManagerInterface::class)->clear();

        return $team;
    }

    /**
     * @return array{string, string} event and round
     */
    private function anotherEventToday(): array
    {
        $round = $this->database->fetchAssociative("SELECT id, competition_id FROM competition_round WHERE competition_id <> :id AND category = 'solo' ORDER BY id LIMIT 1", ['id' => self::EVENT]);
        self::assertIsArray($round);
        self::assertIsString($round['id']);
        self::assertIsString($round['competition_id']);
        $this->database->executeStatement('UPDATE competition SET is_online = true WHERE id = :id', ['id' => $round['competition_id']]);
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        self::getContainer()->get(MessageBusInterface::class)->dispatch(new EnableOnlineRound($round['competition_id'], $round['id'], AdvanceRunScene::HOST));
        $this->database->executeStatement("UPDATE competition_round SET starts_at = :now, stopwatch_started_at = :now, stopwatch_stopped_at = :now, stopwatch_status = 'stopped' WHERE id = :id", ['now' => self::getContainer()->get(ClockInterface::class)->now()->format('Y-m-d H:i:s'), 'id' => $round['id']]);

        return [strtolower($round['competition_id']), $round['id']];
    }

    /**
     * As the controllers of the stopwatch do after their write
     */
    private function clockChanged(): void
    {
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        self::getContainer()->get(RoundStopwatchLiveUpdates::class)->stopwatchChanged(self::LATER);
        self::getContainer()->get(EntityManagerInterface::class)->clear();
    }

    private function morningIsOver(): void
    {
        $this->database->executeStatement("UPDATE competition_round SET stopwatch_status = 'stopped', stopwatch_started_at = :from, stopwatch_stopped_at = :to WHERE id = :round", ['from' => self::getContainer()->get(ClockInterface::class)->now()->modify('-30 minutes')->format('Y-m-d H:i:s'), 'to' => self::getContainer()->get(ClockInterface::class)->now()->modify('-1 minute')->format('Y-m-d H:i:s'), 'round' => self::MORNING]);
        self::getContainer()->get(EntityManagerInterface::class)->clear();
    }

    private function isSwitchedOff(string $participantId): bool
    {
        return $this->database->fetchOne('SELECT turned_off_at IS NOT NULL FROM online_lounge_camera WHERE participant_id = :id', ['id' => $participantId]) === true;
    }

    private function inTheStudioOfRealtimeKit(string $participantId, string $providerId): void
    {
        $room = Uuid::uuid7()->toString();
        $at = self::getContainer()->get(ClockInterface::class)->now()->format('Y-m-d H:i:s');
        $this->database->insert('live_video_room', ['id' => $room, 'competition_id' => self::EVENT, 'scope' => LiveVideoScope::studio(self::MORNING)->value, 'kind' => 'studio', 'provider_app_id' => 'test-app', 'provider_meeting_id' => 'studio-meeting', 'created_at' => $at]);
        $this->database->insert('live_video_member', ['id' => Uuid::uuid7()->toString(), 'room_id' => $room, 'custom_participant_id' => 'p:' . $participantId, 'provider_participant_id' => $providerId, 'role' => 'host', 'name_hash' => 'x', 'created_at' => $at, 'participant_id' => $participantId]);
    }

    /**
     * @return list<string>
     */
    private function deletedAtRealtimeKit(): array
    {
        return array_values(array_map(
            static fn (array $request): string => basename($request['url']),
            array_filter(RealtimeKitHttpMock::requests(), static fn (array $request): bool => $request['method'] === 'DELETE'),
        ));
    }

    private function onAir(string $participantId): string
    {
        $bus = self::getContainer()->get(MessageBusInterface::class);
        $bus->dispatch(new InviteToStudio(self::EVENT, self::MORNING, $participantId, AdvanceRunScene::HOST));
        $invite = $this->database->fetchOne('SELECT id FROM studio_invite');
        self::assertIsString($invite);
        $bus->dispatch(new AnswerStudioInvite($invite, $participantId, StudioInviteAnswer::Join));
        self::getContainer()->get(EntityManagerInterface::class)->clear();

        return $invite;
    }

    /**
     * The round has ended: off for everybody, and their own page never turns it on by itself ("Camera as it was") - not even
     * with nothing of the lounge known about their camera - it says that it can be turned on again. Without the recording
     * the page would.
     */
    private function assertTheCameraStaysOffAfterTheEnd(string $participantId): void
    {
        self::assertNotContains($participantId, $this->cameras());
        $token = $this->linkOf($participantId);
        // Whichever round their link is about
        $this->morningIsOver();
        // A page that told no device: only their own "off" stands in the way
        $this->database->executeStatement('UPDATE online_lounge_camera SET presence_key = NULL WHERE participant_id = :id', ['id' => $participantId]);
        self::assertSame(['off', false, true], $this->cameraOnTheirPage($token));
        $row = $this->database->fetchAssociative('SELECT * FROM online_lounge_camera WHERE participant_id = :id', ['id' => $participantId]);
        self::assertIsArray($row);
        $this->database->executeStatement('DELETE FROM online_lounge_camera WHERE participant_id = :id', ['id' => $participantId]);
        self::assertSame(['off', false, true], $this->cameraOnTheirPage($token));
        $status = $this->database->fetchOne('SELECT status FROM online_advance_run');
        self::assertIsString($status);
        $this->database->executeStatement("UPDATE online_advance_run SET status = 'dropped'");
        self::assertSame(['off', true, false], $this->cameraOnTheirPage($token), 'no test otherwise');
        $this->database->executeStatement('UPDATE online_advance_run SET status = :status', ['status' => $status]);
        $this->database->insert('online_lounge_camera', [...$row, 'presence_key' => 'laptop-' . $participantId]);
    }

    private function linkOf(string $participantId): string
    {
        $token = OnlineToken::generate();
        $this->database->executeStatement('UPDATE competition_participant SET online_token = :token WHERE id = :id', ['token' => $token, 'id' => $participantId]);

        return $token;
    }

    /**
     * @return array{mixed, mixed, mixed} the camera, may the page turn it on by itself, does it say it can be turned on again
     */
    private function cameraOnTheirPage(string $token): array
    {
        self::getContainer()->get(EntityManagerInterface::class)->clear();
        self::getContainer()->get(OnlinePeopleDirectory::class)->forget(self::EVENT);
        self::getContainer()->get(LoungeVenue::class)->forget($this->day()->scope);
        $response = self::getContainer()->get(ApiVenueController::class)->__invoke(Request::create('/'), $token);
        $answer = json_decode((string) $response->getContent(), true);
        self::assertIsArray($answer);
        self::assertIsArray($answer['me'] ?? null, (string) $response->getContent());

        return [$answer['me']['camera'], $answer['me']['cameraAsItWas'], $answer['me']['cameraAgain'] ?? null];
    }

    private function enter(string $participantId, string $roundId): void
    {
        $this->database->executeStatement('INSERT INTO competition_participant_round (id, participant_id, round_id) VALUES (gen_uuid_v7(), :participant, :round)', ['participant' => $participantId, 'round' => $roundId]);
    }

    private function cameraOn(string $participantId, string $event = self::EVENT, string $round = self::MORNING): void
    {
        $this->database->executeStatement(
            'INSERT INTO online_lounge_camera (id, competition_id, scope, participant_id, custom_participant_id, shown_at, presence_round_id, presence_key)
             VALUES (gen_uuid_v7(), :event, :scope, :participant, :video, :at, :round, :device)',
            ['event' => $event, 'scope' => $this->day($round)->scope, 'participant' => $participantId, 'video' => 'p:' . $participantId, 'at' => self::getContainer()->get(ClockInterface::class)->now()->format('Y-m-d H:i:s'), 'round' => $round, 'device' => 'laptop-' . $participantId],
        );
    }

    /**
     * @param null|string $viewer as this participant sees them - null: the shared answer
     * @return list<string>
     */
    private function cameras(null|string $viewer = null): array
    {
        // Their pages were there all the time, the test's clock leaps
        $this->database->executeStatement('UPDATE online_lounge_camera SET shown_at = :now', ['now' => self::getContainer()->get(ClockInterface::class)->now()->format('Y-m-d H:i:s')]);

        foreach ([self::OLIVIA, self::ARTHUR, self::NORA] as $participantId) {
            self::getContainer()->get(OnlinePresence::class)->seen(self::EVENT, $participantId, 'laptop-' . $participantId, $this->scene->nowMs());
        }

        $day = $this->day();
        $venue = self::getContainer()->get(LoungeVenue::class);
        $cameras = array_column(($viewer === null ? $venue->of($day) : $venue->forViewer($day, [], $viewer, $day->firstRound()))['cameras'], 'id');
        // By name: Arthur, Nora, Olivia
        $order = [self::ARTHUR, self::NORA, self::OLIVIA];
        usort($cameras, static fn (string $a, string $b): int => array_search($a, $order, true) <=> array_search($b, $order, true));

        return $cameras;
    }

    private function refusalOfCamera(string $participantId): null|string
    {
        try {
            self::getContainer()->get(MessageBusInterface::class)->dispatch(new ShowLoungeCamera(self::EVENT, $this->day()->scope, self::LATER, $participantId, 'p:' . $participantId, 'laptop-' . $participantId));
        } catch (HandlerFailedException $exception) {
            $refusal = $exception->getPrevious();
            self::assertInstanceOf(LoungeRefused::class, $refusal);

            return $refusal->reason;
        }

        // As the controller does
        self::getContainer()->get(LoungeSignal::class)->venueChanged($this->day());

        return null;
    }

    /**
     * Olivia's page while it stays with the Morning round that has just ended - her link alone would open her next round,
     * and that one is on another day, in another day's lounge
     */
    private function oliviaAtTheMorning(): OnlineAccessContext
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->clear();
        $participant = $entityManager->find(CompetitionParticipant::class, self::OLIVIA);
        $onlineRound = $entityManager->getRepository(OnlineRound::class)->findOneBy(['round' => self::MORNING]);
        self::assertNotNull($participant);
        self::assertNotNull($onlineRound);
        $now = self::getContainer()->get(ClockInterface::class)->now();

        return new OnlineAccessContext(
            participant: $participant,
            competition: $participant->competition,
            round: $onlineRound->round,
            onlineRound: $onlineRound,
            entry: null,
            clock: RoundClock::ofOnlineRound($onlineRound, $now),
            asOfMs: $this->scene->nowMs(),
        );
    }

    private function access(): LoungeAccess
    {
        return self::getContainer()->get(LoungeAccess::class);
    }

    private function day(string $round = self::MORNING): LoungeDay
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $entityManager->clear();
        $entity = $entityManager->find(CompetitionRound::class, $round);
        self::assertNotNull($entity);
        $day = self::getContainer()->get(LoungeDays::class)->ofRound($entity);
        self::assertNotNull($day);

        return $day;
    }

    /**
     * @return list<string> the types of the online signals, each once
     */
    private function signalled(): array
    {
        $types = [];

        foreach ($this->hub()->getPublishedUpdates() as $update) {
            $data = json_decode($update->getData(), true);

            if (is_array($data) && is_string($data['type'] ?? null) && str_starts_with($data['type'], 'online.')) {
                $types[$data['type']] = true;
            }
        }

        ksort($types);

        return array_keys($types);
    }

    private function hub(): NullMercureHub
    {
        $hub = self::getContainer()->get(NullMercureHub::class); // @phpstan-ignore symfonyContainer.serviceNotFound
        self::assertInstanceOf(NullMercureHub::class, $hub);

        return $hub;
    }
}
