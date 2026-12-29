<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Exceptions\LoungeRefused;
use SpeedPuzzling\Web\Message\AllowLoungeCamera;
use SpeedPuzzling\Web\Message\AskToSpeak;
use SpeedPuzzling\Web\Message\ChangeOnlineLounge;
use SpeedPuzzling\Web\Message\HideLoungeCamera;
use SpeedPuzzling\Web\Message\PruneOnlineMessages;
use SpeedPuzzling\Web\Message\ShowLoungeCamera;
use SpeedPuzzling\Web\Message\StopLoungeCamera;
use SpeedPuzzling\Web\Message\TakePersonOutOfVenue;
use SpeedPuzzling\Web\Repository\CompetitionRoundRepository;
use SpeedPuzzling\Web\Query\GetOnlineCameraDevices;
use SpeedPuzzling\Web\Entity\CompetitionParticipantRound;
use SpeedPuzzling\Web\Value\LoungeDay;
use SpeedPuzzling\Web\Value\OnlineEntryHolder;
use SpeedPuzzling\Web\Services\LiveVideo\LiveVideoVoices;
use SpeedPuzzling\Web\Services\Lounge\LoungeCameraDevices;
use SpeedPuzzling\Web\Services\Lounge\LoungeDays;
use SpeedPuzzling\Web\Services\Lounge\LoungeLapses;
use SpeedPuzzling\Web\Services\Lounge\LoungeVenue;
use SpeedPuzzling\Web\Tests\TestClock;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlinePeopleDirectory;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineAccess;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlinePresence;
use SpeedPuzzling\Web\Services\Lounge\LoungeSolvingAgain;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Value\LiveVideoScope;
use SpeedPuzzling\Web\Value\OnlineModerationActionType;
use SpeedPuzzling\Web\Value\OnlineVideoConnection;
use SpeedPuzzling\Web\Value\RoundClock;
use SpeedPuzzling\Web\Tests\SharedAnswersOnTheirOwnCache;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

/**
 * Cameras in the lounge (docs/features/online-competitions/venue-parts.md §4 "As built: F2"): the server decides whose
 * camera the lounge may see, by the voices' rules - who gets in, a video number, Hands only, a host's Stop camera that
 * holds until Allow again, take out and ban - and each viewer's answer leaves out whom they blocked and any camera that
 * might show a puzzle they have still to solve.
 *
 * The fixture's round started half an hour ago (TestClock: 2026-10-14 12:00 UTC), its clock not running - the lounge is
 * open and nobody is still solving.
 */
final class LoungeCamerasTest extends KernelTestCase
{
    use SharedAnswersOnTheirOwnCache;

    private const string COMPETITION = OnlineRoundsFixture::COMPETITION_ONLINE_TEST_CUP;
    private const string ROUND = OnlineRoundsFixture::ROUND_ONLINE_SOLO;
    private const string OLIVIA = OnlineRoundsFixture::PARTICIPANT_CONNECTED;
    private const string ARTHUR = OnlineRoundsFixture::PARTICIPANT_ANONYMOUS;
    private const string NORA = OnlineRoundsFixture::PARTICIPANT_WITHOUT_TOKEN;
    private const string HOST = PlayerFixture::PLAYER_ADMIN;

    private MessageBusInterface $bus;
    private Connection $connection;
    private EntityManagerInterface $entityManager;
    private LoungeVenue $venue;
    private LoungeDay $day;
    private ClockInterface $clock;

    protected function setUp(): void
    {
        self::bootKernel();
        // Never the people or the board an earlier test of this worker left in the on-disk cache (SharedAnswersOnTheirOwnCache)
        self::giveSharedAnswersTheirOwnCache();
        $this->bus = self::getContainer()->get(MessageBusInterface::class);
        $this->connection = self::getContainer()->get(Connection::class);
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->venue = self::getContainer()->get(LoungeVenue::class);
        $this->clock = self::getContainer()->get(ClockInterface::class);
        // Nobody's entry is held by a device - the tests of two devices say whose it is
        $this->connection->executeStatement('UPDATE online_entry SET active_device_id = NULL');

        $this->connection->executeStatement(
            "UPDATE competition_round SET starts_at = '2026-10-14 11:30:00', stopwatch_status = 'stopped', stopwatch_started_at = '2026-10-14 11:30:00', stopwatch_stopped_at = '2026-10-14 11:40:00' WHERE id = :id",
            ['id' => self::ROUND],
        );
        $this->entityManager->clear();

        $round = self::getContainer()->get(CompetitionRoundRepository::class)->get(self::ROUND);
        $day = self::getContainer()->get(LoungeDays::class)->ofScope(self::COMPETITION, LiveVideoScope::hall($round)->value);
        self::assertNotNull($day, 'the fixture round makes a lounge day');
        $this->day = $day;
    }

    public function testACameraIsShownOnlyAsTheServerAllowsAndOffTakesItAway(): void
    {
        self::assertTrue($this->show(self::NORA));
        self::assertSame([['kind' => 'participant', 'id' => self::NORA, 'round' => self::ROUND, 'video' => 'p:' . self::NORA, 'connection' => null]], $this->shared()['cameras'], 'the camera with its id in the video rooms');
        self::assertSame(['h:*', 'p:' . self::NORA], $this->shared()['seen'], 'the session may receive the hosts and Nora');
        self::assertTrue($this->show(self::NORA), 'asked again: stays, one row');
        self::assertSame(1, $this->rows());

        self::assertTrue($this->dispatch(new HideLoungeCamera(self::COMPETITION, $this->day->scope, self::NORA)));
        self::assertSame([], $this->shared()['cameras']);
        self::assertSame(['h:*'], $this->shared()['seen']);
        self::assertSame([self::NORA], $this->venue->turnedOffOf($this->day), 'her off is kept - her choice for every device');
        self::assertSame([], $this->venue->stoppedCameras($this->day->scope), 'never a host\'s stop');
        self::assertFalse($this->dispatch(new HideLoungeCamera(self::COMPETITION, $this->day->scope, self::NORA)), 'nothing to hide');

        // No number in the day's rooms (no video for them): nobody could see it
        $this->assertRefused('not_in_room', fn () => $this->show(self::NORA, identity: null));

        // Still solving: never
        $this->connection->executeStatement(
            "UPDATE competition_round SET stopwatch_status = 'running', stopwatch_started_at = '2026-10-14 11:50:00' WHERE id = :id",
            ['id' => self::ROUND],
        );
        $this->entityManager->clear();
        $this->assertRefused('still_solving', fn () => $this->show(self::OLIVIA));

        // Closed by a host: nobody
        $this->dispatch(new ChangeOnlineLounge(self::COMPETITION, $this->day->scope, OnlineModerationActionType::CloseLounge, self::HOST));
        $this->assertRefused('closed', fn () => $this->show(self::NORA));
        self::assertSame(0, $this->rows());
    }

    /**
     * Solving again (an undo, "Keep puzzling"): LoungeSolvingAgain takes the lounge camera away with the microphone - the
     * round's own camera goes on by the round's rules
     */
    public function testSolvingAgainTakesTheLoungeCameraAway(): void
    {
        self::assertTrue($this->show(self::OLIVIA));
        $access = self::getContainer()->get(OnlineAccess::class)->forToken(OnlineRoundsFixture::TOKEN_CONNECTED);

        // Her Done stands (the clock does not run): the camera stays
        self::getContainer()->get(LoungeSolvingAgain::class)->check($access);
        self::assertSame(1, $this->rows());

        $this->connection->executeStatement(
            "UPDATE competition_round SET stopwatch_status = 'running', stopwatch_started_at = '2026-10-14 11:50:00' WHERE id = :id",
            ['id' => self::ROUND],
        );
        $this->entityManager->clear();
        $access = self::getContainer()->get(OnlineAccess::class)->forToken(OnlineRoundsFixture::TOKEN_CONNECTED);
        self::getContainer()->get(LoungeSolvingAgain::class)->check($access);
        self::assertSame(0, $this->rows(), 'solving again: the lounge no longer shows her');
        self::assertSame([], $this->venue->turnedOffOf($this->day), 'not her choice: "Camera as it was" may ask again after her Done');
    }

    public function testHandsOnlyAndAHostsStopCoverCameras(): void
    {
        // Nora's voice was open before Hands only: her camera may open; Arthur's may not - cameras already shown stay
        self::assertTrue($this->show(self::OLIVIA));
        $this->dispatch(new AskToSpeak(self::COMPETITION, $this->day->scope, self::ROUND, self::NORA, 'p:' . self::NORA, self::NORA, false));
        $this->dispatch(new ChangeOnlineLounge(self::COMPETITION, $this->day->scope, OnlineModerationActionType::HandsOnly, self::HOST));
        $this->assertRefused('hands_only', fn () => $this->show(self::ARTHUR));
        self::assertTrue($this->show(self::NORA), 'a host let her speak: her camera may go with it');
        self::assertSame([self::OLIVIA, self::NORA], array_column($this->shared()['cameras'], 'id'));

        // Stop camera: gone from the lounge, sticky - neither she nor "camera as it was" brings it back
        $this->dispatch(new StopLoungeCamera(self::COMPETITION, $this->day->scope, self::OLIVIA, self::HOST));
        self::assertSame([self::NORA], array_column($this->shared()['cameras'], 'id'));
        self::assertSame([self::OLIVIA], $this->venue->stoppedCameras($this->day->scope));
        $this->assertRefused('camera_stopped', fn () => $this->show(self::OLIVIA));
        self::assertFalse($this->dispatch(new HideLoungeCamera(self::COMPETITION, $this->day->scope, self::OLIVIA)), 'her own Off never lifts a host\'s stop');
        self::assertSame([self::OLIVIA], $this->venue->stoppedCameras($this->day->scope));

        // A stop before any camera: held all the same
        $this->dispatch(new StopLoungeCamera(self::COMPETITION, $this->day->scope, self::ARTHUR, self::HOST));
        $this->dispatch(new ChangeOnlineLounge(self::COMPETITION, $this->day->scope, OnlineModerationActionType::HandsFree, self::HOST));
        $this->assertRefused('camera_stopped', fn () => $this->show(self::ARTHUR));

        // Allow again: she may show it again, and does so herself
        $this->dispatch(new AllowLoungeCamera(self::COMPETITION, $this->day->scope, self::OLIVIA, self::HOST));
        self::assertSame([self::ARTHUR], $this->venue->stoppedCameras($this->day->scope));
        self::assertSame([self::NORA], array_column($this->shared()['cameras'], 'id'), 'allowed is not shown');
        self::assertSame([self::OLIVIA], $this->venue->turnedOffOf($this->day), 'turned off: "Camera as it was" never turns it on after an Allow');
        self::assertTrue($this->show(self::OLIVIA));
        $this->venue->forget($this->day->scope);
        self::assertSame([], $this->venue->turnedOffOf($this->day));
        self::assertSame(
            ['hands_only', 'stop_camera', 'stop_camera', 'hands_free', 'allow_camera'],
            $this->connection->fetchFirstColumn('SELECT action FROM online_moderation_action ORDER BY happened_at, id'),
        );
    }

    public function testTakeOutAndBanTakeTheCameraAndAStopStays(): void
    {
        self::assertTrue($this->show(self::ARTHUR));
        self::assertTrue($this->show(self::NORA));
        $this->dispatch(new StopLoungeCamera(self::COMPETITION, $this->day->scope, self::NORA, self::HOST));

        $this->dispatch(new TakePersonOutOfVenue(self::COMPETITION, $this->day->scope, self::ARTHUR, false, self::HOST, Uuid::uuid7()->toString()));
        self::assertSame([], $this->shared()['cameras'], 'taken out: the camera goes with the voice');
        self::assertTrue($this->show(self::ARTHUR), '"Only take out": may come back and show it again');

        $this->dispatch(new TakePersonOutOfVenue(self::COMPETITION, $this->day->scope, self::NORA, true, self::HOST, Uuid::uuid7()->toString()));
        self::assertSame([self::NORA], $this->venue->stoppedCameras($this->day->scope), 'a host\'s stop outlives the take out');
        $this->dispatch(new TakePersonOutOfVenue(self::COMPETITION, $this->day->scope, self::ARTHUR, true, self::HOST, Uuid::uuid7()->toString()));
        self::assertSame([], $this->shared()['cameras']);
        $this->assertRefused('taken_out', fn () => $this->show(self::ARTHUR));
    }

    /**
     * Block: whom the viewer blocked is neither listed nor in `seen` - their page never receives that camera; the rest
     * of the lounge sees it
     */
    public function testABlockedPersonsCameraIsNeverSeenByTheBlocker(): void
    {
        self::assertTrue($this->show(self::OLIVIA));
        self::assertTrue($this->show(self::NORA));

        $this->venue->forget($this->day->scope);
        $blocker = $this->venue->forViewer($this->day, [PlayerFixture::PLAYER_REGULAR]);
        self::assertSame([self::NORA], array_column($blocker['cameras'], 'id'));
        self::assertNotContains('p:' . self::OLIVIA, $blocker['seen']);
        self::assertContains('p:' . self::NORA, $blocker['seen']);

        $other = $this->venue->forViewer($this->day, []);
        self::assertSame([self::OLIVIA, self::NORA], array_column($other['cameras'], 'id'));
    }

    /**
     * A camera that might show a puzzle the viewer has still to solve is left out (round 2 has not started; the camera
     * shows round 1's, the same puzzle) - another puzzle is fine, a round without puzzles listed counts as any puzzle
     */
    public function testACameraNeverShowsAPuzzleTheViewerHasStillToSolve(): void
    {
        $rounds = [
            'r1' => ['started' => true, 'puzzles' => ['p1']],
            'r2' => ['started' => false, 'puzzles' => ['p1']],
            'r3' => ['started' => false, 'puzzles' => ['p2']],
            'r4' => ['started' => false, 'puzzles' => []],
            'r5' => ['started' => true, 'puzzles' => []],
        ];
        self::assertTrue(LoungeVenue::cameraHidesASecret(['r1'], ['r2'], $rounds), 'same puzzle, viewer still to solve it');
        self::assertFalse(LoungeVenue::cameraHidesASecret(['r1'], ['r3'], $rounds), 'another puzzle');
        self::assertTrue(LoungeVenue::cameraHidesASecret(['r1'], ['r4'], $rounds), 'the viewer\'s round lists no puzzle yet: any');
        self::assertTrue(LoungeVenue::cameraHidesASecret(['r5'], ['r3'], $rounds), 'the camera\'s round lists none: any');
        self::assertFalse(LoungeVenue::cameraHidesASecret(['r1'], ['r1'], $rounds), 'both solved it');
        self::assertFalse(LoungeVenue::cameraHidesASecret(['r2'], ['r2'], $rounds), 'nothing started: nothing on the table');
        self::assertFalse(LoungeVenue::cameraHidesASecret(['r1'], ['other-day'], $rounds), 'rounds of other days never count');
        self::assertFalse(LoungeVenue::cameraHidesASecret([], ['r2'], $rounds), 'entered nowhere today');

        // On the day: Arthur's camera (round 1, started) for Nora, who is entered in a later round with the same puzzle
        $later = '018d0050-0000-0000-0000-0000000009b1';
        $this->connection->executeStatement(
            "INSERT INTO competition_round (id, competition_id, name, minutes_limit, starts_at, slug, category) SELECT :id, competition_id, 'Encore', 30, starts_at + INTERVAL '2 hours', 'encore', category FROM competition_round WHERE id = :round",
            ['id' => $later, 'round' => self::ROUND],
        );
        $this->connection->executeStatement(
            'INSERT INTO competition_round_puzzle (id, round_id, puzzle_id, hide_until_round_starts) SELECT gen_uuid_v7(), :later, puzzle_id, true FROM competition_round_puzzle WHERE round_id = :round',
            ['later' => $later, 'round' => self::ROUND],
        );
        $this->connection->executeStatement(
            "INSERT INTO online_round (id, round_id, enabled_at, detection_mode, video_enabled, participants_see_each_other, studio_enabled, recording_enabled, unfinished_measure, missing_piece_rule)
             VALUES (gen_uuid_v7(), :round, '2026-10-14 10:00:00', 'off', true, false, false, false, 'left', 'complete_required')",
            ['round' => $later],
        );
        $this->connection->executeStatement('INSERT INTO competition_participant_round (id, participant_id, round_id) VALUES (gen_uuid_v7(), :participant, :round)', ['participant' => self::NORA, 'round' => $later]);
        $this->connection->executeStatement("UPDATE competition_round SET stopwatch_status = 'stopped', stopwatch_started_at = '2026-10-14 11:30:00', stopwatch_stopped_at = '2026-10-14 11:55:00' WHERE id = :id", ['id' => self::ROUND]);
        $this->entityManager->clear();
        $round = self::getContainer()->get(CompetitionRoundRepository::class)->get(self::ROUND);
        $day = self::getContainer()->get(LoungeDays::class)->ofScope(self::COMPETITION, LiveVideoScope::hall($round)->value);
        self::assertNotNull($day);
        $this->day = $day;
        self::getContainer()->get(\SpeedPuzzling\Web\Services\OnlineRounds\OnlinePeopleDirectory::class)->forget(self::COMPETITION);

        self::assertTrue($this->show(self::ARTHUR));
        $this->venue->forget($this->day->scope);
        self::assertSame([], $this->venue->forViewer($this->day, [], self::NORA)['cameras'], 'Nora has the same puzzle still ahead');
        self::assertNotContains('p:' . self::ARTHUR, $this->venue->forViewer($this->day, [], self::NORA)['seen']);
        self::assertSame([self::ARTHUR], array_column($this->venue->forViewer($this->day, [], self::OLIVIA)['cameras'], 'id'), 'Olivia solved it too');
    }

    /**
     * Their page moved on to the day's next round by itself (another round id, no entry at all): the device is still there,
     * so is their camera - and their voice. Only a page silent in every round is gone
     */
    public function testTheCameraAndTheVoiceStayWhileTheirPageBeatsInAnyRoundOfTheEvent(): void
    {
        self::assertTrue($this->show(self::OLIVIA));
        $this->dispatch(new AskToSpeak(self::COMPETITION, $this->day->scope, self::ROUND, self::OLIVIA, 'p:' . self::OLIVIA, self::OLIVIA, false));

        // Two minutes on, nothing beats under the round they were turned on in - the link's page does
        $this->deviceBeatsFor(self::OLIVIA, 'phone', 120);
        self::assertSame([self::OLIVIA], array_column($this->shared()['cameras'], 'id'), 'the next round is on their page');
        self::assertSame(['h:*', 'p:' . self::OLIVIA], self::getContainer()->get(LiveVideoVoices::class)->of(LiveVideoScope::fromValue($this->day->scope)));

        $this->secondsLater(intdiv(LiveVideoVoices::GONE_AFTER_MS, 1000) + 1);
        self::assertSame([], $this->shared()['cameras'], 'silent everywhere: gone');
        self::assertSame(['h:*'], self::getContainer()->get(LiveVideoVoices::class)->of(LiveVideoScope::fromValue($this->day->scope)));
    }

    /**
     * The entry was taken over by another device: a camera from any other device goes off as if she had turned it off, the
     * one she turned on there in the meantime stays
     */
    public function testACameraOfTheDeviceTakenOverGoesOffThatOfTheNewOneStays(): void
    {
        self::assertTrue($this->show(self::NORA, deviceId: 'laptop'));
        $takenOver = new HideLoungeCamera(self::COMPETITION, $this->day->scope, self::NORA, unlessFromDevice: 'laptop');
        self::assertFalse($this->dispatch($takenOver));
        self::assertSame([self::NORA], array_column($this->shared()['cameras'], 'id'), 'her own device, her own tap');

        self::assertTrue($this->show(self::NORA, deviceId: 'phone'));
        self::assertTrue($this->dispatch($takenOver));
        self::assertSame([], $this->shared()['cameras']);
        self::assertSame([self::NORA], $this->venue->turnedOffOf($this->day));
    }

    /**
     * Another device of hers holds the entry's camera now and nothing was written about the lounge's (that write failed):
     * the read alone leaves her out, tells it as a lapse once, and her phone cannot turn it on over the other device
     */
    public function testACameraOfADeviceThatDoesNotHoldTheEntryAnyMoreIsNotShown(): void
    {
        self::assertTrue($this->show(self::OLIVIA));
        $this->entryHeldBy('phone', self::ROUND);
        self::assertSame([self::OLIVIA], array_column($this->shared()['cameras'], 'id'));
        self::assertSame([], $this->venue->lapsedOf($this->day));

        $this->entryHeldBy('laptop', self::ROUND);
        self::assertSame(['cameras' => [], 'seen' => ['h:*']], $this->shared());
        $lapsed = $this->venue->lapsedOf($this->day);
        self::assertCount(1, $lapsed);
        self::getContainer()->get(LoungeLapses::class)->tell($this->day, $lapsed);
        $this->shared();
        self::assertSame([], $this->venue->lapsedOf($this->day), 'told: no news any more');
        $this->assertRefused('not_camera_device', fn () => $this->show(self::OLIVIA));

        // Held by nobody (the Done button of a pairing gave it up): her phone's camera is hers
        $this->entryHeldBy(null, self::ROUND);
        self::assertSame([self::OLIVIA], array_column($this->shared()['cameras'], 'id'));
    }

    /**
     * Her entry of another round of the day is held by her laptop - set up the evening before: it takes nothing from her
     * phone while it is not here, and everything while it is (its page moves on to that round by itself, and both are in
     * the hall under one video id)
     */
    public function testAnotherRoundsDeviceCountsOnlyWhileItIsHere(): void
    {
        $later = $this->laterRound();
        $this->entryHeldBy('phone', self::ROUND);
        $this->entryHeldBy('laptop', $later);
        $presence = self::getContainer()->get(OnlinePresence::class);
        self::assertTrue($this->show(self::OLIVIA));
        self::assertSame([self::OLIVIA], array_column($this->shared()['cameras'], 'id'), 'the laptop is at home');

        $presence->seen(self::COMPETITION, self::OLIVIA, 'laptop', RoundClock::milliseconds($this->clock->now()));
        self::assertSame([], $this->shared()['cameras']);
        $this->assertRefused('not_camera_device', fn () => $this->show(self::OLIVIA));

        $this->deviceBeatsFor(self::OLIVIA, 'phone', 75);
        self::assertSame([self::OLIVIA], array_column($this->shared()['cameras'], 'id'), 'the laptop is gone again');
    }

    /**
     * A pair has one online entry, on the row of its captain: whoever of the two holds it holds it for both
     */
    public function testATeamsEntryIsItsCaptains(): void
    {
        $team = '018d0050-0000-0000-0000-0000000009e1';
        $this->connection->executeStatement("UPDATE competition_round SET category = 'duo' WHERE id = :round", ['round' => self::ROUND]);
        $this->connection->executeStatement(
            'INSERT INTO competition_team (id, round_id, online_captain_round_id) VALUES (:id, :round, :captain)',
            ['id' => $team, 'round' => self::ROUND, 'captain' => OnlineRoundsFixture::ENTRY_CONNECTED],
        );
        $this->connection->executeStatement(
            'UPDATE competition_participant_round SET team_id = :team WHERE id = :captain',
            ['team' => $team, 'captain' => OnlineRoundsFixture::ENTRY_CONNECTED],
        );
        $this->connection->executeStatement(
            'INSERT INTO competition_participant_round (id, participant_id, round_id, team_id) VALUES (gen_uuid_v7(), :nora, :round, :team)',
            ['nora' => self::NORA, 'round' => self::ROUND, 'team' => $team],
        );
        $this->entryHeldBy('the-pairs-phone', self::ROUND);
        $devices = self::getContainer()->get(GetOnlineCameraDevices::class)->ofPeople([self::OLIVIA, self::NORA, self::ARTHUR], [self::ROUND]);
        ksort($devices);
        self::assertSame([
            self::OLIVIA => [self::ROUND => 'the-pairs-phone'],
            self::NORA => [self::ROUND => 'the-pairs-phone'],
        ], $devices);

        // ... the row the rest of the app takes for the pair's too
        $round = $this->entityManager->getRepository(CompetitionParticipantRound::class)->findOneBy(['participant' => self::NORA, 'round' => self::ROUND]);
        self::assertNotNull($round);
        self::assertSame(OnlineRoundsFixture::ENTRY_CONNECTED, OnlineEntryHolder::rowOf($round)?->id->toString());
    }

    private function entryHeldBy(null|string $device, string $roundId): void
    {
        $this->connection->executeStatement(
            "INSERT INTO online_entry (id, entry_id, first_seen_at, active_device_id, review_status, flags)
             SELECT gen_uuid_v7(), id, :at, :device, 'pending', '[]' FROM competition_participant_round WHERE participant_id = :participant AND round_id = :round
             ON CONFLICT (entry_id) DO UPDATE SET active_device_id = :device",
            ['at' => '2026-10-14 11:00:00', 'device' => $device, 'participant' => self::OLIVIA, 'round' => $roundId],
        );
        $this->entityManager->clear();
    }

    /**
     * Olivia is entered in another online round of the same day
     */
    private function laterRound(): string
    {
        $later = '018d0050-0000-0000-0000-0000000009d1';
        $this->connection->executeStatement(
            "INSERT INTO competition_round (id, competition_id, name, minutes_limit, starts_at, slug, category) SELECT :id, competition_id, 'Later', 30, starts_at + INTERVAL '3 hours', 'later', category FROM competition_round WHERE id = :round",
            ['id' => $later, 'round' => self::ROUND],
        );
        $this->connection->executeStatement(
            "INSERT INTO online_round (id, round_id, enabled_at, detection_mode, video_enabled, participants_see_each_other, studio_enabled, recording_enabled, unfinished_measure, missing_piece_rule)
             VALUES (gen_uuid_v7(), :round, '2026-10-14 10:00:00', 'off', true, false, false, false, 'left', 'complete_required')",
            ['round' => $later],
        );
        $this->connection->executeStatement('INSERT INTO competition_participant_round (id, participant_id, round_id) VALUES (gen_uuid_v7(), :participant, :round)', ['participant' => self::OLIVIA, 'round' => $later]);
        $this->entityManager->clear();
        $day = self::getContainer()->get(LoungeDays::class)->ofScope(self::COMPETITION, $this->day->scope);
        self::assertNotNull($day);
        $this->day = $day;

        return $later;
    }

    /**
     * A page beats every 15 s: one that goes silent (closed, the phone locked) right before its next beat has 45 s to come
     * back (walk 4 of #1053: a phone locked for 38 s lost its camera)
     */
    public function testAPageSilentForFortyFiveSecondsKeepsItsCameraWheneverItsLastBeatWas(): void
    {
        self::assertTrue($this->show(self::OLIVIA));
        $this->deviceBeatsFor(self::OLIVIA, 'phone', 60);

        $this->secondsLater(14 + 45);
        self::assertSame([self::OLIVIA], array_column($this->shared()['cameras'], 'id'), 'not yet');
        $this->deviceBeatsFor(self::OLIVIA, 'phone', 60);
        self::assertSame([self::OLIVIA], array_column($this->shared()['cameras'], 'id'), 'back in time: as if it had never been away');

        $this->secondsLater(65);
        self::assertSame([], $this->shared()['cameras'], 'and not for ever: nobody\'s page is there');
    }

    /**
     * Only the device that turned the camera on keeps it shown: their laptop open beside it does not, and once the phone was
     * gone its return brings nothing back by itself - only a new tap does
     */
    public function testOnlyTheDeviceThatTurnedTheCameraOnKeepsIt(): void
    {
        self::assertTrue($this->show(self::OLIVIA, deviceId: 'phone'));
        $this->deviceBeatsFor(self::OLIVIA, 'phone', 60);
        $this->deviceBeatsFor(self::OLIVIA, 'laptop', 75);
        self::assertSame([], $this->shared()['cameras'], 'the phone is gone, the laptop holds nothing for it');
        self::assertSame('phone', $this->venue->cameraDeviceOf($this->day, self::OLIVIA), 'and the laptop knows that it is not its own');

        $this->deviceBeatsFor(self::OLIVIA, 'phone', 60);
        self::assertSame([], $this->shared()['cameras'], 'the phone is back: still nothing of its camera');

        self::assertTrue($this->show(self::OLIVIA, deviceId: 'phone'));
        self::assertSame([self::OLIVIA], array_column($this->shared()['cameras'], 'id'), 'their own tap');
        $this->deviceBeatsFor(self::OLIVIA, 'phone', 60);
        self::assertSame([self::OLIVIA], array_column($this->shared()['cameras'], 'id'), 'and it stays');
    }

    /**
     * The row is one per person and lounge: turned on from another device (or with another video id) it follows that one. A
     * row of a device that is gone is never shown - kept as it was, it would keep the camera off for good
     */
    public function testACameraTurnedOnFromAnotherDeviceFollowsThatDevice(): void
    {
        self::assertTrue($this->show(self::OLIVIA, deviceId: 'first'));
        self::assertSame([self::OLIVIA], array_column($this->shared()['cameras'], 'id'));

        // That device went (no heartbeat for longer than LiveVideoVoices::GONE_AFTER_MS): not shown any more
        $this->secondsLater(120);
        self::assertSame([], $this->shared()['cameras']);

        // Turned on again from another one: shown, with its ids
        self::assertTrue($this->show(self::OLIVIA, identity: 'p:' . self::OLIVIA . ':screen', deviceId: 'second'));
        self::assertSame([self::OLIVIA], array_column($this->shared()['cameras'], 'id'), 'on again from the other device');
        self::assertSame(['h:*', 'p:' . self::OLIVIA . ':screen'], $this->shared()['seen']);
        self::assertSame(1, $this->rows());
    }

    /**
     * Which connection in the hall is the lounge's camera: the one of the device it was turned on from, as that device
     * reports it - a report of another one (the phone taken over, its beat late) changes nothing. Not reported: null, and no
     * page shows it
     */
    public function testTheCameraIsTheConnectionItsOwnDeviceReports(): void
    {
        $connection = fn (): null|string => $this->shared()['cameras'][0]['connection'] ?? null;
        self::assertTrue($this->show(self::OLIVIA, deviceId: 'phone'));
        $this->reports(self::OLIVIA, 'laptop', 'laptop-1');
        self::assertSame([self::OLIVIA], array_column($this->shared()['cameras'], 'id'), 'on for them, and their page says so');
        self::assertNull($connection(), 'the laptop\'s is not it');

        $this->reports(self::OLIVIA, 'phone', 'phone-1');
        self::assertSame('phone-1', $connection());
        $this->reports(self::OLIVIA, 'laptop', 'laptop-2');
        self::assertSame('phone-1', $connection());

        // Reconnected: another one, without a tap
        $this->reports(self::OLIVIA, 'phone', 'phone-2');
        self::assertSame('phone-2', $connection());

        // Taken over, there and back; what the device before still says late is not it
        self::assertTrue($this->show(self::OLIVIA, deviceId: 'laptop'));
        self::assertSame('laptop-2', $connection());
        $this->reports(self::OLIVIA, 'phone', 'phone-3');
        self::assertSame('laptop-2', $connection());
        self::assertTrue($this->show(self::OLIVIA, deviceId: 'phone'));
        self::assertSame('phone-3', $connection());
    }

    /**
     * Presence that does not answer knows no connection: the camera stays on for its person, nobody is told which it is
     */
    public function testWithoutPresenceNoConnectionIsTold(): void
    {
        $presence = self::createStub(OnlinePresence::class);
        $presence->method('devicesOfPeople')->willThrowException(new \RuntimeException('redis is down'));
        $devices = new LoungeCameraDevices(self::getContainer()->get(GetOnlineCameraDevices::class), $presence, $this->clock);

        self::assertSame([self::OLIVIA => null, self::NORA => null], $devices->connectionsOf($this->day, [self::OLIVIA => 'phone', self::NORA => null]));
    }

    private function reports(string $participantId, string $deviceId, string $connection): void
    {
        $this->secondsLater(1);
        $nowMs = RoundClock::milliseconds($this->clock->now());
        self::getContainer()->get(OnlinePresence::class)->seen(self::COMPETITION, $participantId, $deviceId, $nowMs, OnlineVideoConnection::read(['id' => $connection, 'sinceMs' => $nowMs]));
    }

    /**
     * A round at 23:30 and one at 00:30 are two lounge days. Who solves the later one is missed by nobody's page of the
     * evening: not on the strip, not in its lounge - nor may they turn a camera on there
     */
    public function testSomebodySolvingARoundAfterMidnightIsHiddenOnThePagesOfTheEveningToo(): void
    {
        $afterMidnight = '018d0050-0000-0000-0000-0000000009b2';
        $this->connection->executeStatement(
            "UPDATE competition_round SET starts_at = '2026-10-14 21:30:00', stopwatch_status = 'stopped', stopwatch_started_at = '2026-10-14 21:30:00', stopwatch_stopped_at = '2026-10-14 22:00:00' WHERE id = :id",
            ['id' => self::ROUND],
        );
        $this->connection->executeStatement(
            "INSERT INTO competition_round (id, competition_id, name, minutes_limit, starts_at, slug, category) SELECT :id, competition_id, 'After midnight', 60, '2026-10-14 22:30:00', 'after-midnight', category FROM competition_round WHERE id = :round",
            ['id' => $afterMidnight, 'round' => self::ROUND],
        );
        $this->connection->executeStatement(
            "INSERT INTO online_round (id, round_id, enabled_at, detection_mode, video_enabled, participants_see_each_other, studio_enabled, recording_enabled, unfinished_measure, missing_piece_rule)
             VALUES (gen_uuid_v7(), :round, '2026-10-14 10:00:00', 'off', true, true, false, false, 'left', 'complete_required')",
            ['round' => $afterMidnight],
        );
        $this->connection->executeStatement('INSERT INTO competition_participant_round (id, participant_id, round_id) VALUES (gen_uuid_v7(), :participant, :round)', ['participant' => self::NORA, 'round' => $afterMidnight]);
        $this->connection->executeStatement("UPDATE competition_round SET stopwatch_status = 'scheduled', stopwatch_started_at = '2026-10-14 22:30:00' WHERE id = :id", ['id' => $afterMidnight]);
        $this->clockAt('2026-10-14 22:20:00');
        $this->entityManager->clear();
        self::getContainer()->get(OnlinePeopleDirectory::class)->forget(self::COMPETITION);
        $days = self::getContainer()->get(LoungeDays::class)->allOf(self::COMPETITION);
        $rounds = self::getContainer()->get(CompetitionRoundRepository::class);
        $evening = LiveVideoScope::hall($rounds->get(self::ROUND))->value;
        self::assertNotSame($evening, LiveVideoScope::hall($rounds->get($afterMidnight))->value, 'two lounge days - no test otherwise');
        $this->day = $days[$evening];
        self::assertTrue($this->show(self::NORA));
        $this->deviceBeatsFor(self::NORA, 'phone', 60);
        $this->venue->forget($evening);
        self::assertSame([self::NORA], array_column($this->venue->forViewer($this->day, [], self::OLIVIA)['cameras'], 'id'), 'it starts in nine minutes: shown');
        $access = self::getContainer()->get(\SpeedPuzzling\Web\Services\Lounge\LoungeAccess::class);
        self::assertSame(RoundClock::milliseconds(new \DateTimeImmutable('2026-10-14 22:30:00')), $access->nextChangeAt($this->day) + \SpeedPuzzling\Web\Services\Lounge\LoungeAccess::SOLVING_BEFORE_START_MS);

        $this->connection->executeStatement("UPDATE competition_round SET stopwatch_status = 'running', stopwatch_started_at = '2026-10-14 22:30:00' WHERE id = :id", ['id' => $afterMidnight]);
        $this->clockAt('2026-10-14 22:31:00');
        self::getContainer()->get(OnlinePresence::class)->seen(self::COMPETITION, self::NORA, 'phone', RoundClock::milliseconds($this->clock->now()));
        $this->entityManager->clear();
        // What RoundStopwatchLiveUpdates tells after the commit: the cached answer of every day of the event goes
        $itsDay = self::getContainer()->get(LoungeDays::class)->ofRound($rounds->get($afterMidnight));
        self::assertNotNull($itsDay);
        self::getContainer()->get(\SpeedPuzzling\Web\Services\Lounge\LoungeSignal::class)->clockChanged($itsDay);
        $evenings = self::getContainer()->get(LoungeDays::class)->ofScope(self::COMPETITION, $evening);
        self::assertNotNull($evenings);
        $this->day = $evenings;
        self::assertSame([], $this->venue->of($this->day)['cameras'], 'in the lounge of the evening');
        self::assertSame([self::NORA], array_map(strval(...), array_keys($access->stillSolvingAmong($this->day, [self::NORA, self::OLIVIA]))), 'what the strip and "Camera" go by');
        $this->assertRefused('still_solving', fn () => $this->show(self::NORA));
    }

    /**
     * A round without the box picture: also who has finished shows no camera in the lounge before the round is over - the
     * finished puzzle is the picture. Whoever looks, of that round or not
     */
    public function testInARoundWithoutTheBoxPictureNobodyIsSeenBeforeItIsOver(): void
    {
        $this->connection->executeStatement('UPDATE competition_participant_round SET result_seconds = 600 WHERE participant_id = :id AND round_id = :round', ['id' => self::OLIVIA, 'round' => self::ROUND]);
        $running = function (string $status, bool $unboxed): void {
            $this->connection->executeStatement(
                "UPDATE competition_round SET stopwatch_status = :status, stopwatch_started_at = '2026-10-14 11:50:00', stopwatch_stopped_at = CASE WHEN :status = 'stopped' THEN '2026-10-14 11:59:00'::timestamp END, unboxed = :unboxed WHERE id = :id",
                ['status' => $status, 'unboxed' => $unboxed ? 'true' : 'false', 'id' => self::ROUND],
            );
            $this->entityManager->clear();
            self::getContainer()->get(\SpeedPuzzling\Web\Services\OnlineRounds\OnlineBoard::class)->forget(self::ROUND);
            self::getContainer()->get(OnlinePeopleDirectory::class)->forget(self::COMPETITION);
            $day = self::getContainer()->get(LoungeDays::class)->ofScope(self::COMPETITION, $this->day->scope);
            self::assertNotNull($day);
            $this->day = $day;
        };
        $running('running', false);
        self::assertTrue($this->show(self::OLIVIA));
        self::assertSame([self::OLIVIA], array_column($this->shared()['cameras'], 'id'), 'finished: in the lounge with her camera - no test otherwise');

        $running('running', true);
        self::assertSame(['cameras' => [], 'seen' => ['h:*']], $this->shared());
        $this->assertRefused('camera_waits', fn () => $this->show(self::OLIVIA));

        $running('stopped', true);
        self::assertSame([self::OLIVIA], array_column($this->shared()['cameras'], 'id'), 'over for everybody');
    }

    private function clockAt(string $at): void
    {
        self::assertInstanceOf(MockClock::class, $this->clock);
        $this->clock->modify($at);
    }

    private function secondsLater(int $seconds): void
    {
        self::assertInstanceOf(MockClock::class, $this->clock);
        $this->clock->modify('+' . $seconds . ' seconds');
    }

    /**
     * Its page is open for so long, whatever round it shows - as the heartbeats tell it
     */
    private function deviceBeatsFor(string $participantId, string $deviceId, int $seconds): void
    {
        $presence = self::getContainer()->get(OnlinePresence::class);
        $presence->seen(self::COMPETITION, $participantId, $deviceId, RoundClock::milliseconds($this->clock->now()));

        for ($passed = 0; $passed < $seconds; $passed += 15) {
            $this->secondsLater(15);
            $presence->seen(self::COMPETITION, $participantId, $deviceId, RoundClock::milliseconds($this->clock->now()));
        }
    }

    /**
     * Fails closed: a camera whose person the event's directory does not know yet (joined a moment ago, the directory's
     * answer older) is left out of a viewer's answer - their rounds are unknown, their table might show anything
     */
    public function testACameraOfSomebodyTheDirectoryDoesNotKnowIsLeftOut(): void
    {
        $directory = self::getContainer()->get(OnlinePeopleDirectory::class);
        $directory->of(self::COMPETITION);
        $newcomer = '018d0050-0000-0000-0000-0000000009f1';
        $this->connection->executeStatement(
            "INSERT INTO competition_participant (id, name, country, competition_id, source) VALUES (:id, 'Nina Newcomer', 'cz', :competition, 'imported')",
            ['id' => $newcomer, 'competition' => self::COMPETITION],
        );
        $this->connection->executeStatement(
            "INSERT INTO online_lounge_camera (id, competition_id, scope, participant_id, custom_participant_id, shown_at)
             VALUES (gen_uuid_v7(), :competition, :scope, :participant, :identity, " . TestClock::SQL_NOW . ')',
            ['competition' => self::COMPETITION, 'scope' => $this->day->scope, 'participant' => $newcomer, 'identity' => 'p:' . $newcomer],
        );

        self::assertSame([$newcomer], array_column($this->shared()['cameras'], 'id'), 'the shared answer lists it');
        $forOlivia = $this->venue->forViewer($this->day, [], self::OLIVIA);
        self::assertSame([], $forOlivia['cameras'], 'unknown to the directory: never shown');
        self::assertSame(['h:*'], $forOlivia['seen']);

        // Known to the directory: shown (nothing of theirs is secret for her)
        $directory->forget(self::COMPETITION);
        self::assertSame([$newcomer], array_column($this->venue->forViewer($this->day, [], self::OLIVIA)['cameras'], 'id'));
    }

    public function testCamerasOfPastDaysArePrunedAfterThirtyDays(): void
    {
        self::assertTrue($this->show(self::NORA));
        $this->dispatch(new StopLoungeCamera(self::COMPETITION, $this->day->scope, self::ARTHUR, self::HOST));
        $this->dispatch(new PruneOnlineMessages());
        self::assertTrue($this->dispatch(new HideLoungeCamera(self::COMPETITION, $this->day->scope, self::NORA)));
        self::assertSame(2, $this->allRows(), 'today\'s stay');
        self::assertInstanceOf(MockClock::class, $this->clock);
        $this->clock->modify('+31 days');
        $this->dispatch(new PruneOnlineMessages());
        self::assertSame(0, $this->allRows(), 'a past day\'s cameras, offs and stops go, as its log and chat do');
    }

    private function show(string $participantId, null|string $identity = 'default', string $deviceId = 'phone'): bool
    {
        $result = $this->dispatch(new ShowLoungeCamera(
            competitionId: self::COMPETITION,
            scope: $this->day->scope,
            roundId: self::ROUND,
            participantId: $participantId,
            identity: $identity === 'default' ? 'p:' . $participantId : $identity,
            deviceId: $deviceId,
        ));
        self::assertIsBool($result);

        return $result;
    }

    /**
     * @return array{cameras: list<array{kind: string, id: string, round: null|string, video: null|string, connection: null|string}>, seen: list<string>}
     */
    private function shared(): array
    {
        $this->venue->forget($this->day->scope);
        $venue = $this->venue->of($this->day);

        return ['cameras' => $venue['cameras'], 'seen' => $venue['seen']];
    }

    private function dispatch(object $message): mixed
    {
        $envelope = $this->bus->dispatch($message);
        $this->entityManager->clear();

        return $envelope->last(HandledStamp::class)?->getResult();
    }

    private function assertRefused(string $reason, callable $action): void
    {
        try {
            $action();
            self::fail('Expected the refusal ' . $reason);
        } catch (HandlerFailedException $exception) {
            $refusal = $exception->getPrevious();
            self::assertInstanceOf(LoungeRefused::class, $refusal);
            self::assertSame($reason, $refusal->reason);
        } finally {
            $this->entityManager->clear();
        }
    }

    private function allRows(): int
    {
        $count = $this->connection->fetchOne('SELECT COUNT(*) FROM online_lounge_camera');

        return is_numeric($count) ? (int) $count : -1;
    }

    /**
     * The cameras shown (a turned-off row stays - the person's choice - and a stopped one is a host's)
     */
    private function rows(): int
    {
        $count = $this->connection->fetchOne('SELECT COUNT(*) FROM online_lounge_camera WHERE stopped_at IS NULL AND turned_off_at IS NULL');

        return is_numeric($count) ? (int) $count : -1;
    }
}
