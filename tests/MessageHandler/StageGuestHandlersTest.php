<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Competition;
use SpeedPuzzling\Web\Entity\CompetitionParticipant;
use SpeedPuzzling\Web\Entity\StudioInvite;
use SpeedPuzzling\Web\Exceptions\StudioInviteNotFound;
use SpeedPuzzling\Web\Exceptions\LoungeRefused;
use SpeedPuzzling\Web\Exceptions\StudioInviteRefused;
use SpeedPuzzling\Web\Message\AnswerStageInvite;
use SpeedPuzzling\Web\Message\AskToSpeak;
use SpeedPuzzling\Web\Message\AskToStage;
use SpeedPuzzling\Web\Message\AllowLiveVideoVoice;
use SpeedPuzzling\Web\Message\ChangeLoungeOpens;
use SpeedPuzzling\Web\Message\ChangeOnlineLounge;
use SpeedPuzzling\Web\Message\EndStageGuest;
use SpeedPuzzling\Web\Message\ShowLoungeCamera;
use SpeedPuzzling\Web\Message\StopLiveVideoVoice;
use SpeedPuzzling\Web\Message\StopSpeaking;
use SpeedPuzzling\Web\Query\GetStudioInvites;
use SpeedPuzzling\Web\Repository\CompetitionRoundRepository;
use SpeedPuzzling\Web\Repository\OnlineLoungeCameraRepository;
use SpeedPuzzling\Web\Repository\StudioInviteRepository;
use SpeedPuzzling\Web\Results\LoungeVoiceAnswer;
use SpeedPuzzling\Web\Services\Lounge\LoungeDays;
use SpeedPuzzling\Web\Services\Lounge\LoungeVenue;
use SpeedPuzzling\Web\Services\Stage\OnlineStageView;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineBoard;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlinePresence;
use SpeedPuzzling\Web\Services\Stage\RemovedGuestsLeave;
use SpeedPuzzling\Web\Services\Stage\StageGuestRules;
use SpeedPuzzling\Web\Services\Stage\StageGuests;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\LiveVideoTesting;
use SpeedPuzzling\Web\Tests\SharedAnswersOnTheirOwnCache;
use SpeedPuzzling\Web\Value\RoundClock;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Value\LiveVideoScope;
use SpeedPuzzling\Web\Value\LoungeDay;
use SpeedPuzzling\Web\Value\LoungeOpens;
use SpeedPuzzling\Web\Value\OnlineModerationActionType;
use SpeedPuzzling\Web\Value\OnlineVideoConnection;
use SpeedPuzzling\Web\Value\StageKind;
use SpeedPuzzling\Web\Value\ParticipantSource;
use SpeedPuzzling\Web\Value\StageGuestAnswer;
use SpeedPuzzling\Web\Value\StudioInviteStatus;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * "Ask to the stage" (docs/features/online-competitions/venue-parts.md §3 "People on the stage", "As built: E2"): a host
 * asks, the guest joins - their voice is let in and they stand in the spotlight -, "Leave the stage" or "Thank you" takes
 * both back. Nobody still solving is asked or shown, at most StageGuests::MAX stand there, and a stage invitation is
 * never the studio's (no studio key, no studio row on the host's list).
 *
 * The fixture's round is moved to "started half an hour ago" (TestClock: 2026-10-14 12:00 UTC), its clock not running -
 * so the lounge is open and nobody is still solving, unless a test starts it.
 */
final class StageGuestHandlersTest extends KernelTestCase
{
    use LiveVideoTesting;
    use SharedAnswersOnTheirOwnCache;

    private const string COMPETITION = OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP;
    private const string ROUND = OnlineRoundsFixture::ROUND_ONLINE_SOLO;
    private const string OLIVIA = OnlineRoundsFixture::PARTICIPANT_CONNECTED;
    private const string ARTHUR = OnlineRoundsFixture::PARTICIPANT_ANONYMOUS;
    private const string HOST = PlayerFixture::PLAYER_ADMIN;

    private MessageBusInterface $bus;
    private Connection $connection;
    private EntityManagerInterface $entityManager;
    private ClockInterface $clock;
    private LoungeDay $day;

    protected function setUp(): void
    {
        self::bootKernel();
        // Never the people or the board an earlier test of this worker left in the on-disk cache (SharedAnswersOnTheirOwnCache)
        self::giveSharedAnswersTheirOwnCache();
        $this->bus = self::getContainer()->get(MessageBusInterface::class);
        $this->connection = self::getContainer()->get(Connection::class);
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->clock = self::getContainer()->get(ClockInterface::class);

        $this->connection->executeStatement(
            "UPDATE competition_round SET starts_at = '2026-10-14 11:30:00', stopwatch_status = 'stopped', stopwatch_started_at = '2026-10-14 11:30:00', stopwatch_stopped_at = '2026-10-14 11:40:00' WHERE id = :id",
            ['id' => self::ROUND],
        );
        // A published event: a draft's stage is its team's alone (StageDraftTeam - ApiStageControllerTest has that case)
        $this->connection->executeStatement('UPDATE competition SET is_draft = false WHERE id = :id', ['id' => self::COMPETITION]);
        $this->entityManager->clear();

        $round = self::getContainer()->get(CompetitionRoundRepository::class)->get(self::ROUND);
        $day = self::getContainer()->get(LoungeDays::class)->ofScope(self::COMPETITION, LiveVideoScope::hall($round)->value);
        self::assertNotNull($day, 'the fixture round makes a lounge day');
        $this->day = $day;
    }

    public function testAGuestJoinsIsHeardAndShownThenLeavesAndBothGo(): void
    {
        $invite = $this->ask(self::OLIVIA);
        self::assertSame(StudioInviteStatus::Invited, $invite->statusAt($this->clock->now()));
        self::assertSame([], $this->shown(), 'asked is not on the stage yet');

        $this->answer($invite, self::OLIVIA, StageGuestAnswer::Join);

        self::assertSame([self::OLIVIA], $this->shown(), 'joined: on the stage');
        self::assertSame(1, $this->voicesOf(self::OLIVIA), 'their voice is let in');
        self::assertSame(['let_speak'], $this->logged(), 'logged as the asking host\'s Let speak');
        $stage = self::getContainer()->get(OnlineStageView::class)->compute($this->day);
        self::assertNotNull($stage);
        self::assertSame([self::OLIVIA], $stage['guests']);
        // No host there: the Stage still shows the guest who stands on it (venue-parts.md §3 "As built: A0")
        self::assertTrue($stage['live']);
        // ... in the old words too: phones of before and the control room's tile (console_invites.js) read `scene`
        self::assertSame('host', $stage['scene']);
        self::assertSame('call', $stage['layout']);
        self::assertSame([['participant', self::OLIVIA]], array_map(static fn (array $ref): array => [$ref['kind'], $ref['id'] ?? null], $stage['spotlight']));

        // The answer of a page without a viewer (S's "Watch the stage", B's program): the guest stands there by the video
        // id only - no participant or player id anywhere; nothing at all of a draft event
        $views = self::getContainer()->get(OnlineStageView::class);
        $competition = $this->entityManager->find(Competition::class, self::COMPETITION) ?? self::fail('no competition');
        $competition->isDraft = true;
        $whileDraft = $views->forPublic($this->day, $competition);
        $competition->isDraft = false;
        $public = $views->forPublic($this->day, $competition, StageKind::Stage);
        self::assertNull($whileDraft, 'a draft event: no public stage');
        self::assertNotNull($public);
        self::assertSame([], $public['guests']);
        self::assertCount(1, $public['spotlight']);
        $publicJson = json_encode($public, JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString(self::OLIVIA, $publicJson);
        self::assertStringNotContainsString('_player', $publicJson);

        // A double tap answers the same
        $this->answer($invite, self::OLIVIA, StageGuestAnswer::Join);
        self::assertSame(1, $this->voicesOf(self::OLIVIA));

        $this->answer($invite, self::OLIVIA, StageGuestAnswer::Leave);

        self::assertSame([], $this->shown(), 'left: off the stage');
        self::assertSame(0, $this->voicesOf(self::OLIVIA), 'their voice taken back');
        self::assertSame(['let_speak'], $this->logged(), 'not a host\'s mute');
        self::assertSame([], $this->spotlightIds(), 'the stored spotlight is empty again');
    }

    /**
     * Their own microphone was open in the lounge before the Join: the stage leaves it as it was - Leave and Thank you take
     * back only a voice the stage opened
     */
    public function testAVoiceTheyHadBeforeTheJoinStaysAfterTheStage(): void
    {
        $this->dispatch(new AllowLiveVideoVoice(self::COMPETITION, $this->day->scope, 'p:' . self::OLIVIA, null, self::OLIVIA, self::ROUND, self::OLIVIA));
        $this->advance('+20 seconds');

        foreach ([StageGuestAnswer::Leave, null] as $end) {
            $invite = $this->ask(self::OLIVIA);
            $this->answer($invite, self::OLIVIA, StageGuestAnswer::Join);
            self::assertSame([self::OLIVIA], $this->shown());

            if ($end === null) {
                $this->dispatch(new EndStageGuest(self::COMPETITION, $this->day->scope, $invite->id->toString(), self::HOST));
            } else {
                $this->answer($invite, self::OLIVIA, $end);
            }

            self::assertSame(1, $this->voicesOf(self::OLIVIA), 'their own microphone stays open');
            self::assertSame([], self::getContainer()->get(OnlineStageView::class)->compute($this->day)['guests'] ?? null, 'off the stage');
            $this->advance('+5 seconds');
        }
    }

    /**
     * The Stage is not the Lounge (venue-parts.md §3 "As built: A - Stage"): a host closing the Lounge or muting
     * everybody there leaves whoever stands on the Stage heard and shown, and somebody may still be asked up and join -
     * until the day ends. A host's own Mute of that one guest still takes them off.
     */
    public function testTheLoungesSwitchesLeaveTheStageAlone(): void
    {
        $invite = $this->ask(self::OLIVIA);
        $this->answer($invite, self::OLIVIA, StageGuestAnswer::Join);

        $this->dispatch(new ChangeOnlineLounge(self::COMPETITION, $this->day->scope, OnlineModerationActionType::MuteEveryone, self::HOST));
        self::assertSame(1, $this->voicesOf(self::OLIVIA), 'Mute everyone is the Lounge\'s');
        $this->dispatch(new ChangeOnlineLounge(self::COMPETITION, $this->day->scope, OnlineModerationActionType::CloseLounge, self::HOST));
        self::assertSame(1, $this->voicesOf(self::OLIVIA), 'a closed Lounge: the guest on the Stage is still heard');
        self::assertSame([self::OLIVIA], $this->shown());

        $day = self::getContainer()->get(LoungeDays::class)->ofScope(self::COMPETITION, $this->day->scope);
        self::assertNotNull($day);
        self::assertFalse($day->isOpenAt($this->clock->now()), 'the Lounge is closed');
        $this->day = $day;
        $arthur = $this->ask(self::ARTHUR);
        $this->answer($arthur, self::ARTHUR, StageGuestAnswer::Join);
        self::assertSame([self::OLIVIA, self::ARTHUR], $this->shown(), 'asked up and joined with the Lounge closed');
        self::assertSame(1, $this->voicesOf(self::ARTHUR));

        $this->hostMutes(self::ARTHUR);
        self::assertSame([self::OLIVIA], $this->shown(), 'the host\'s Mute of that one guest still takes them off');
        $this->dispatch(new EndStageGuest(self::COMPETITION, $this->day->scope, $invite->id->toString(), self::HOST));
        self::assertSame([], $this->shown());
        self::assertSame(0, $this->voicesOf(self::OLIVIA));
    }

    /**
     * Neither is "The lounge opens" the Stage's: with no lounge at all the guest is still heard there, and somebody whom the
     * lounge would not let in before they finish may be asked up
     */
    public function testAnEventWithoutALoungeHasItsStage(): void
    {
        $this->answer($this->ask(self::OLIVIA), self::OLIVIA, StageGuestAnswer::Join);

        foreach ([LoungeOpens::Finished, LoungeOpens::Nobody] as $opens) {
            $this->dispatch(new ChangeLoungeOpens(self::COMPETITION, $opens));
            self::assertSame(1, $this->voicesOf(self::OLIVIA), $opens->value);
            self::assertSame([self::OLIVIA], $this->shown(), $opens->value);
        }

        $day = self::getContainer()->get(LoungeDays::class)->ofScope(self::COMPETITION, $this->day->scope);
        self::assertNotNull($day);
        self::assertFalse($day->isOpenAt($this->clock->now()));
        $this->day = $day;
        $this->answer($this->ask(self::ARTHUR), self::ARTHUR, StageGuestAnswer::Join);
        self::assertSame([self::OLIVIA, self::ARTHUR], $this->shown());
    }

    public function testAHostsThankYouTakesTheGuestOff(): void
    {
        $invite = $this->ask(self::OLIVIA);
        $this->answer($invite, self::OLIVIA, StageGuestAnswer::Join);

        $this->dispatch(new EndStageGuest(self::COMPETITION, $this->day->scope, $invite->id->toString(), self::HOST));

        self::assertSame([], $this->shown());
        self::assertSame(0, $this->voicesOf(self::OLIVIA));
        self::assertSame(StudioInviteStatus::Ended, $this->invite($invite)->statusAt($this->clock->now()));

        // A stale second "Thank you" changes nothing
        $this->dispatch(new EndStageGuest(self::COMPETITION, $this->day->scope, $invite->id->toString(), self::HOST));
        self::assertSame(StudioInviteStatus::Ended, $this->invite($invite)->statusAt($this->clock->now()));
    }

    public function testSomebodyStillSolvingIsNeitherAskedNorShown(): void
    {
        $invite = $this->ask(self::OLIVIA);
        $this->answer($invite, self::OLIVIA, StageGuestAnswer::Join);
        self::assertSame([self::OLIVIA], $this->shown());

        // The round's clock runs: Olivia solves again - off the stage at once, nothing written
        $this->startTheClock();
        self::assertSame([], $this->shown(), 'solving = not shown');
        $stage = self::getContainer()->get(OnlineStageView::class)->compute($this->day);
        self::assertNotNull($stage);
        self::assertSame([], $stage['guests']);

        $this->assertRefused('still_solving', fn () => $this->ask(self::ARTHUR), 'the server refuses to ask somebody solving');
    }

    /**
     * Extra time (extra-time.md): the round "ended" at its limit, but whoever is not done keeps going until the extra time
     * ends - still solving for the stage (StageGuestRules::stillSolvingInExtraTime()), as the control room's tile has it
     */
    public function testSomebodyPuzzlingInTheExtraTimeIsNotAskedUntilItEnds(): void
    {
        // The 60-minute limit passed 2 minutes ago (TestClock 12:00), the clock never stopped
        $this->connection->executeStatement(
            "UPDATE competition_round SET stopwatch_status = 'running', stopwatch_started_at = '2026-10-14 10:58:00' WHERE id = :id",
            ['id' => self::ROUND],
        );

        // Without extra time the round is over for everybody: asked
        $this->connection->executeStatement('UPDATE online_round SET extra_minutes = NULL WHERE round_id = :id', ['id' => self::ROUND]);
        $this->roundWritten();
        $this->dispatch(new EndStageGuest(self::COMPETITION, $this->day->scope, $this->ask(self::OLIVIA)->id->toString(), self::HOST));

        // 5 minutes of extra time: Olivia, not done, keeps going until 12:03
        $this->connection->executeStatement('UPDATE online_round SET extra_minutes = 5 WHERE round_id = :id', ['id' => self::ROUND]);
        $this->roundWritten();
        $this->assertRefused('still_solving', fn () => $this->ask(self::OLIVIA), 'still puzzling in the extra time');

        // The extra time over: asked
        $this->advance('+3 minutes 1 second');
        self::assertSame(StudioInviteStatus::Invited, $this->ask(self::OLIVIA)->statusAt($this->clock->now()));
    }

    public function testAJoinIsRefusedWhenTheGuestSolvesMeanwhile(): void
    {
        $invite = $this->ask(self::OLIVIA);
        $this->startTheClock();

        $this->assertRefused('still_solving', fn () => $this->answer($invite, self::OLIVIA, StageGuestAnswer::Join));
        self::assertSame(0, $this->voicesOf(self::OLIVIA));
    }

    public function testAtMostFourStandOnTheStageOrAreAsked(): void
    {
        $people = [];

        for ($i = 1; $i <= StageGuests::MAX + 1; $i++) {
            $people[] = $this->participant('Stage Guest ' . $i);
        }

        $first = $this->ask($people[0]);
        $this->answer($first, $people[0], StageGuestAnswer::Join);

        for ($i = 1; $i < StageGuests::MAX; $i++) {
            $this->ask($people[$i]);
        }

        $this->assertRefused(StudioInviteRefused::STAGE_FULL, fn () => $this->ask($people[StageGuests::MAX]), '1 on the stage + 3 asked = full');

        // The first leaves: a place is free again
        $this->answer($first, $people[0], StageGuestAnswer::Leave);
        $this->ask($people[StageGuests::MAX]);

        // A place of a guest gone off the stage by a host's mute frees too
        self::assertCount(StageGuests::MAX, $this->openInvites());
    }

    public function testAGuestMutedByAHostFreesThePlace(): void
    {
        $invite = $this->ask(self::OLIVIA);
        $this->answer($invite, self::OLIVIA, StageGuestAnswer::Join);

        $this->hostMutes(self::OLIVIA);
        self::assertSame([], $this->shown(), 'muted by a host = not on the stage');

        // Asked again: the old joined invitation is over, not "already invited"
        $again = $this->ask(self::OLIVIA);
        self::assertSame(StudioInviteStatus::Ended, $this->invite($invite)->statusAt($this->clock->now()));
        self::assertSame(StudioInviteStatus::Invited, $again->statusAt($this->clock->now()));
    }

    public function testOneOpenInvitationPerPersonAndAnExpiredOneCannotBeAnswered(): void
    {
        $invite = $this->ask(self::OLIVIA);
        $this->assertRefused(StudioInviteRefused::ALREADY_INVITED, fn () => $this->ask(self::OLIVIA));

        $this->advance('+' . (StudioInvite::EXPIRES_AFTER_SECONDS + 1) . ' seconds');
        $this->assertRefused(StudioInviteRefused::EXPIRED, fn () => $this->answer($invite, self::OLIVIA, StageGuestAnswer::Join));

        // Somebody else's invitation is not found for this link
        $other = $this->ask(self::OLIVIA);

        try {
            $this->answer($other, self::ARTHUR, StageGuestAnswer::Join);
            self::fail('another participant cannot answer it');
        } catch (StudioInviteNotFound) {
            $this->entityManager->clear();
        }
    }

    public function testNobodyOutsideTheHallIsAsked(): void
    {
        $this->assertRefused('not_in_room', fn () => $this->ask(self::OLIVIA, identity: null));
    }

    /**
     * A device that can go on air must be here (StageGuestRules `camera_not_ready`): never "I'm ready" on a device
     * (Arthur's entry has no online entry, a lounge visitor is in no round), or the phone that got ready went silent -
     * nobody would see or hear them. Asked once it beats again; the Join asks the same.
     */
    public function testNobodyWhoseCameraCannotGoOnAirIsAskedOrJoins(): void
    {
        $this->assertRefused(StageGuestRules::CAMERA_NOT_READY, fn () => $this->ask(self::ARTHUR, cameraHere: false), 'never ready on any device');
        $this->assertRefused(StageGuestRules::CAMERA_NOT_READY, fn () => $this->ask($this->participant('Lounge Visitor'), cameraHere: false), 'in no round of the day');

        $clock = $this->clock;
        assert($clock instanceof MockClock);
        // Olivia's phone got ready (the fixture) and beat - then went quiet for longer than a gone device
        self::getContainer()->get(OnlinePresence::class)->seen(self::COMPETITION, self::OLIVIA, OnlineRoundsFixture::DEVICE_CONNECTED, RoundClock::milliseconds($clock->now()));
        $invite = $this->ask(self::OLIVIA, cameraHere: false);
        $clock->sleep((OnlinePresence::GONE_AFTER_MS + 1_000) / 1000);
        $this->assertRefused(StageGuestRules::CAMERA_NOT_READY, fn () => $this->answer($invite, self::OLIVIA, StageGuestAnswer::Join), 'the phone went silent: the Join is refused too');
        self::assertSame([], $this->shown());

        // It beats again: the Join goes through
        self::getContainer()->get(OnlinePresence::class)->seen(self::COMPETITION, self::OLIVIA, OnlineRoundsFixture::DEVICE_CONNECTED, RoundClock::milliseconds($clock->now()));
        $this->answer($invite, self::OLIVIA, StageGuestAnswer::Join);
        self::assertSame([self::OLIVIA], $this->shown());
    }

    /**
     * A simple-timer round (venue-parts.md §3 "As built: A4"): "I'm ready" opens no camera there, so their ready phone
     * beating proves nothing - a real camera is their Lounge camera, turned on by their own tap, going out in the hall
     * from the device it was turned on from (its heartbeat reports a connection). Without it: `camera_not_ready` for the
     * ask and the Join; with it they stand, and a host's Thank you leaves the camera they had on.
     */
    public function testASimpleTimerGuestNeedsTheirOwnCameraGoingOut(): void
    {
        $this->connection->executeStatement("UPDATE online_round SET camera_mode = 'none', video_enabled = false WHERE round_id = :id", ['id' => self::ROUND]);
        $this->entityManager->clear();
        $clock = $this->clock;
        assert($clock instanceof MockClock);
        $presence = self::getContainer()->get(OnlinePresence::class);
        $beat = fn (bool $withConnection) => $presence->seen(
            self::COMPETITION,
            self::OLIVIA,
            OnlineRoundsFixture::DEVICE_CONNECTED,
            RoundClock::milliseconds($clock->now()),
            $withConnection ? OnlineVideoConnection::read(['id' => 'connection-1', 'sinceMs' => RoundClock::milliseconds($clock->now())]) : null,
        );

        $beat(false);
        $this->assertRefused(StageGuestRules::CAMERA_NOT_READY, fn () => $this->ask(self::OLIVIA), 'a ready phone that beats is no camera here');

        $this->dispatch(new ShowLoungeCamera(self::COMPETITION, $this->day->scope, self::ROUND, self::OLIVIA, 'p:' . self::OLIVIA, OnlineRoundsFixture::DEVICE_CONNECTED));
        self::assertTrue($this->loungeCameraShown(self::OLIVIA));
        $this->assertRefused(StageGuestRules::CAMERA_NOT_READY, fn () => $this->ask(self::OLIVIA), 'shown, but nothing goes out from the device yet');

        $beat(true);
        $invite = $this->ask(self::OLIVIA);

        // The page closed its camera and said so (`cameraOff`, a beat at once): refused from that beat on
        $presence->seen(self::COMPETITION, self::OLIVIA, OnlineRoundsFixture::DEVICE_CONNECTED, RoundClock::milliseconds($clock->now()), null, true);
        $this->assertRefused(StageGuestRules::CAMERA_NOT_READY, fn () => $this->answer($invite, self::OLIVIA, StageGuestAnswer::Join), 'no wait for the report to age');
        $beat(true);

        // The phone beats on, but its camera stopped going out (the lens closed, a reload): refused once the last report
        // of it is older than a gone device - presence keeps the connection, not its freshness
        $clock->sleep(30);
        $beat(false);
        $clock->sleep(40);
        $beat(false);
        $this->assertRefused(StageGuestRules::CAMERA_NOT_READY, fn () => $this->answer($invite, self::OLIVIA, StageGuestAnswer::Join));

        // It goes out again: the Join goes through
        $beat(true);
        $this->answer($invite, self::OLIVIA, StageGuestAnswer::Join);
        self::assertSame([self::OLIVIA], $this->shown());

        $this->dispatch(new EndStageGuest(self::COMPETITION, $this->day->scope, $invite->id->toString(), self::HOST));
        self::assertSame([], $this->shown());
        self::assertTrue($this->loungeCameraShown(self::OLIVIA), 'the camera they turned on stays theirs');
    }

    /**
     * A stage invitation lives in the studio's table: none of the studio's readers may take it for theirs - no studio
     * key (latestOf), no "joined the studio" (isJoinedNow), no row on the host's studio list
     */
    public function testAStageInvitationIsNeverTheStudios(): void
    {
        $invite = $this->ask(self::OLIVIA);
        $this->answer($invite, self::OLIVIA, StageGuestAnswer::Join);

        $repository = self::getContainer()->get(StudioInviteRepository::class);
        self::assertNull($repository->latestOf(self::ROUND, self::OLIVIA), 'no studio key for a stage guest');
        self::assertFalse($repository->isJoinedNow(self::ROUND, self::OLIVIA));
        self::assertSame([], self::getContainer()->get(GetStudioInvites::class)->latestOfRound(self::ROUND, $this->clock->now()));
    }

    /**
     * The guest's page turns the lounge camera on for the stage; a host's Thank you turns it off again on the server -
     * also with their page closed (a page opened later shows the lounge nothing they did not choose there). A camera
     * they had on before the stage stays theirs.
     */
    public function testTheLoungeCameraTheStageTurnedOnGoesOffWithItOneTheyHadStays(): void
    {
        $people = [];

        foreach ([false, true] as $hadItBefore) {
            $participantId = $this->participant($hadItBefore ? 'Camera Already' : 'Camera For Stage');
            $people[$hadItBefore ? 'own' : 'stage'] = $participantId;
            $cameraOn = fn (): mixed => $this->dispatch(new ShowLoungeCamera(self::COMPETITION, $this->day->scope, self::ROUND, $participantId, 'p:' . $participantId, 'phone-' . $participantId));

            if ($hadItBefore) {
                $cameraOn();
            }

            $invite = $this->ask($participantId);
            $this->answer($invite, $participantId, StageGuestAnswer::Join);
            $cameraOn();
            self::assertTrue($this->loungeCameraShown($participantId), 'on for the stage');

            $this->dispatch(new EndStageGuest(self::COMPETITION, $this->day->scope, $invite->id->toString(), self::HOST));

            self::assertSame($hadItBefore, $this->loungeCameraShown($participantId), $hadItBefore ? 'their own camera stays' : 'the stage\'s camera goes with it');
        }

        // The stage's camera is off as their own "off": a page opened later never turns it on by itself ("camera as it was")
        $camera = self::getContainer()->get(OnlineLoungeCameraRepository::class)->of($this->day->scope, $people['stage']);
        self::assertNotNull($camera, 'kept, not forgotten');
        self::assertNotNull($camera->turnedOffAt);
        self::assertContains($people['stage'], self::getContainer()->get(LoungeVenue::class)->turnedOffOf($this->day));
    }

    /**
     * Their own microphone off (the lounge's Microphone, or Mute on the guest line - both StopSpeaking) is no way off the
     * stage (2026-12-24: muting to cough threw them off): they stand, muted - nobody hears them, the pages say so - and
     * their Microphone opens the voice again at once, with the Lounge closed too. Only "Leave the stage" (or a host's
     * Thank you, Mute, a ban, their round) ends it.
     */
    public function testAGuestWhoMutesThemselvesStaysOnTheStageAndLeaveEndsIt(): void
    {
        $invite = $this->ask(self::OLIVIA);
        $this->answer($invite, self::OLIVIA, StageGuestAnswer::Join);
        $guests = self::getContainer()->get(StageGuests::class);
        self::assertSame([], $guests->mutedAmong($this->day, [self::OLIVIA]), 'heard after the Join');

        $this->dispatch(new StopSpeaking(self::COMPETITION, $this->day->scope, self::OLIVIA));
        self::assertSame(0, $this->voicesOf(self::OLIVIA), 'nobody hears them');
        self::assertSame([self::OLIVIA], $this->shown(), 'still on the stage');
        self::assertSame([self::OLIVIA], $guests->mutedAmong($this->day, [self::OLIVIA]), 'muted');
        self::assertSame(StudioInviteStatus::Joined, $this->invite($invite)->statusAt($this->clock->now()));

        // The Lounge closed meanwhile: their Microphone still opens the voice (the stage is its own room)
        $this->dispatch(new ChangeOnlineLounge(self::COMPETITION, $this->day->scope, OnlineModerationActionType::CloseLounge, self::HOST));
        $day = self::getContainer()->get(LoungeDays::class)->ofScope(self::COMPETITION, $this->day->scope);
        self::assertNotNull($day);
        $this->day = $day;
        $answer = $this->dispatch(new AskToSpeak(self::COMPETITION, $this->day->scope, self::ROUND, self::OLIVIA, 'p:' . self::OLIVIA, self::OLIVIA, false));
        self::assertInstanceOf(LoungeVoiceAnswer::class, $answer);
        self::assertSame(LoungeVoiceAnswer::OPEN, $answer->toArray()['status']);
        self::assertSame(1, $this->voicesOf(self::OLIVIA), 'heard again');
        self::assertSame([], $guests->mutedAmong($this->day, [self::OLIVIA]));

        // Somebody not on the stage gets the closed Lounge's answer as ever
        $this->assertLoungeRefused('closed', fn () => $this->dispatch(new AskToSpeak(self::COMPETITION, $this->day->scope, self::ROUND, self::ARTHUR, 'p:' . self::ARTHUR, self::ARTHUR, false)));

        // Muted again, then "Leave the stage": off it, the invitation over
        $this->dispatch(new StopSpeaking(self::COMPETITION, $this->day->scope, self::OLIVIA));
        $this->answer($invite, self::OLIVIA, StageGuestAnswer::Leave);
        self::assertSame([], $this->shown(), 'Leave ends it');
        self::assertSame(StudioInviteStatus::Ended, $this->invite($invite)->statusAt($this->clock->now()));
    }

    /**
     * A guest whose page closed: no beat of theirs for 62 s - off the stage by the read rule, the invitation stays joined -
     * the next Ask ends it as a host's Thank you would, so the lounge camera the stage turned on goes off with it (kept as
     * their own "off")
     */
    public function testAGuestGoneFromTheStageIsEndedByTheNextAskWithTheStagesCamera(): void
    {
        $gone = $this->participant('Page Closed');
        $invite = $this->ask($gone);
        $this->answer($invite, $gone, StageGuestAnswer::Join);
        $this->dispatch(new ShowLoungeCamera(self::COMPETITION, $this->day->scope, self::ROUND, $gone, 'p:' . $gone, 'phone-' . $gone));
        self::assertTrue($this->loungeCameraShown($gone));

        // Their page is gone: no beat for longer than GONE_AFTER_MS (LiveVideoVoices::pagesAreGone()) - off the stage by the
        // read rule
        $this->advance('+' . (OnlinePresence::GONE_AFTER_MS / 1000 + 2) . ' seconds');
        self::assertNotContains($gone, $this->shown());

        $this->ask(self::OLIVIA);

        self::assertSame('ended', $this->invite($invite)->status->value);
        self::assertFalse($this->loungeCameraShown($gone), 'the stage\'s camera went with the invitation');
        self::assertNotNull(self::getContainer()->get(OnlineLoungeCameraRepository::class)->of($this->day->scope, $gone)?->turnedOffAt);
    }

    private function loungeCameraShown(string $participantId): bool
    {
        $this->entityManager->clear();

        return self::getContainer()->get(OnlineLoungeCameraRepository::class)->of($this->day->scope, $participantId)?->isShown() === true;
    }

    private function ask(string $participantId, null|string $identity = 'default', bool $cameraHere = true): StudioInvite
    {
        // Their phone got ready and beats: a device that can go on air is here (StageGuestRules `camera_not_ready`)
        if ($cameraHere) {
            self::cameraDeviceHere(self::getContainer(), $participantId, self::ROUND);
        }

        $invite = $this->dispatch(new AskToStage(
            inviteId: Uuid::uuid7()->toString(),
            competitionId: self::COMPETITION,
            scope: $this->day->scope,
            roundId: self::ROUND,
            participantId: $participantId,
            identity: $identity === 'default' ? 'p:' . $participantId : $identity,
            hostPlayerId: self::HOST,
        ));
        self::assertInstanceOf(StudioInvite::class, $invite);

        return $invite;
    }

    private function answer(StudioInvite $invite, string $participantId, StageGuestAnswer $answer): void
    {
        $this->dispatch(new AnswerStageInvite(
            competitionId: self::COMPETITION,
            scope: $this->day->scope,
            inviteId: $invite->id->toString(),
            participantId: $participantId,
            answer: $answer,
            identity: 'p:' . $participantId,
            presenceRoundId: self::ROUND,
            presenceKey: $participantId,
        ));
    }

    private function invite(StudioInvite $invite): StudioInvite
    {
        return self::getContainer()->get(StudioInviteRepository::class)->get($invite->id->toString());
    }

    /**
     * @return list<StudioInvite>
     */
    private function openInvites(): array
    {
        return array_values(array_filter(
            self::getContainer()->get(StudioInviteRepository::class)->openOnStage($this->day->roundIds()),
            fn (StudioInvite $invite): bool => $invite->isOpenAt($this->clock->now()),
        ));
    }

    /**
     * @return list<string>
     */
    private function shown(): array
    {
        return self::getContainer()->get(StageGuests::class)->shownAmong($this->day, [self::OLIVIA, self::ARTHUR]);
    }

    /**
     * @return list<string>
     */
    private function spotlightIds(): array
    {
        $spotlight = $this->connection->fetchOne('SELECT spotlight FROM online_stage WHERE competition_id = :id', ['id' => self::COMPETITION]);
        $decoded = is_string($spotlight) ? json_decode($spotlight, true) : [];
        self::assertIsArray($decoded);

        return array_values(array_map(static fn (mixed $ref): string => is_array($ref) && is_string($ref['id'] ?? null) ? $ref['id'] : '', $decoded));
    }

    private function voicesOf(string $participantId): int
    {
        $count = $this->connection->fetchOne('SELECT COUNT(*) FROM live_video_voice WHERE participant_id = :id', ['id' => $participantId]);

        return is_numeric($count) ? (int) $count : -1;
    }

    /**
     * @return list<string>
     */
    private function logged(): array
    {
        /** @var list<string> $actions */
        $actions = $this->connection->fetchFirstColumn('SELECT action FROM online_moderation_action ORDER BY happened_at, id');

        return $actions;
    }

    private function startTheClock(): void
    {
        $this->connection->executeStatement(
            "UPDATE competition_round SET stopwatch_status = 'running', stopwatch_started_at = '2026-10-14 11:59:00' WHERE id = :id",
            ['id' => self::ROUND],
        );
        $this->roundWritten();
        // The day holds its rounds as read: read it again, as the next request would
        $day = self::getContainer()->get(LoungeDays::class)->ofScope(self::COMPETITION, $this->day->scope);
        self::assertNotNull($day);
        $this->day = $day;
    }

    /**
     * The round's row written by SQL: the next read sees it, as one more than OnlineBoard::TTL_SECONDS later would - the
     * test's own cache keeps an answer on the standing clock for good (SharedAnswersOnTheirOwnCache)
     */
    private function roundWritten(): void
    {
        $this->entityManager->clear();
        self::getContainer()->get(OnlineBoard::class)->forget(self::ROUND);
    }

    private function advance(string $modifier): void
    {
        self::assertInstanceOf(MockClock::class, $this->clock);
        $this->clock->modify($modifier);
    }

    private function dispatch(object $message): mixed
    {
        $envelope = $this->bus->dispatch($message);
        $this->entityManager->clear();

        return $envelope->last(HandledStamp::class)?->getResult();
    }

    private function assertRefused(string $reason, callable $action, string $why = ''): void
    {
        try {
            $action();
            self::fail('Expected the refusal ' . $reason . ($why === '' ? '' : ' - ' . $why));
        } catch (StudioInviteRefused $refusal) {
            self::assertSame($reason, $refusal->reason, $why);
        } finally {
            $this->entityManager->clear();
        }
    }

    private function assertLoungeRefused(string $reason, callable $action): void
    {
        try {
            $action();
            self::fail('Expected the lounge\'s refusal ' . $reason);
        } catch (LoungeRefused $refusal) {
            self::assertSame($reason, $refusal->reason);
        } catch (HandlerFailedException $failed) {
            $refusal = $failed->getPrevious();
            self::assertInstanceOf(LoungeRefused::class, $refusal);
            self::assertSame($reason, $refusal->reason);
        } finally {
            $this->entityManager->clear();
        }
    }

    /**
     * A host's Mute, as the moderation page and the control room do it: the voice, then off the stage (after the commit -
     * standing is the invitation, never the voice)
     */
    private function hostMutes(string $participantId): void
    {
        $this->dispatch(new StopLiveVideoVoice($this->day->scope, 'p:' . $participantId, self::COMPETITION, self::HOST, $participantId));
        self::getContainer()->get(RemovedGuestsLeave::class)->leave(self::COMPETITION, $participantId, self::HOST, stageOnly: true);
        $this->entityManager->clear();
    }

    private function participant(string $name): string
    {
        $participant = new CompetitionParticipant(
            id: Uuid::uuid7(),
            name: $name,
            country: 'cz',
            competition: $this->entityManager->find(Competition::class, self::COMPETITION) ?? self::fail('no competition'),
            source: ParticipantSource::Imported,
        );

        $this->entityManager->persist($participant);
        $this->entityManager->flush();
        $this->entityManager->clear();

        return $participant->id->toString();
    }
}
