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
use SpeedPuzzling\Web\Value\LoungeDay;
use SpeedPuzzling\Web\Services\LiveVideo\LiveVideoVoices;
use SpeedPuzzling\Web\Services\Lounge\LoungeDays;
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
use SpeedPuzzling\Web\Value\RoundClock;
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
        $this->bus = self::getContainer()->get(MessageBusInterface::class);
        $this->connection = self::getContainer()->get(Connection::class);
        $this->entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $this->venue = self::getContainer()->get(LoungeVenue::class);
        $this->clock = self::getContainer()->get(ClockInterface::class);

        $this->connection->executeStatement(
            "UPDATE competition_round SET starts_at = '2026-10-14 11:30:00', stopwatch_status = NULL, stopwatch_started_at = NULL, stopwatch_stopped_at = NULL WHERE id = :id",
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
        self::assertSame([['kind' => 'participant', 'id' => self::NORA, 'round' => self::ROUND, 'video' => 'p:' . self::NORA]], $this->shared()['cameras'], 'the camera with its id in the video rooms');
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
     * Their page moved on to the day's next round by itself (another round id, another presence key in a pair, no entry at
     * all): the person is still there, so is their camera - and their voice. Only a page silent in every round is gone
     */
    public function testTheCameraAndTheVoiceStayWhileTheirPageBeatsInAnyRoundOfTheEvent(): void
    {
        self::assertTrue($this->show(self::OLIVIA));
        $this->dispatch(new AskToSpeak(self::COMPETITION, $this->day->scope, self::ROUND, self::OLIVIA, 'p:' . self::OLIVIA, self::OLIVIA, false));
        self::assertInstanceOf(MockClock::class, $this->clock);
        $presence = self::getContainer()->get(OnlinePresence::class);

        // Two minutes on, nothing beats under the round and key they were turned on with - the link's page does
        $this->clock->modify('+2 minutes');
        $presence->seen(self::COMPETITION, self::OLIVIA, RoundClock::milliseconds($this->clock->now()));
        self::assertSame([self::OLIVIA], array_column($this->shared()['cameras'], 'id'), 'the next round is on their page');
        self::assertSame(['h:*', 'p:' . self::OLIVIA], self::getContainer()->get(LiveVideoVoices::class)->of(LiveVideoScope::fromValue($this->day->scope)));

        $this->clock->modify('+' . (intdiv(LiveVideoVoices::GONE_AFTER_MS, 1000) + 1) . ' seconds');
        self::assertSame([], $this->shared()['cameras'], 'silent everywhere: gone');
        self::assertSame(['h:*'], self::getContainer()->get(LiveVideoVoices::class)->of(LiveVideoScope::fromValue($this->day->scope)));
    }

    /**
     * The row is one per person and lounge: turned on from another page (a later round's link, a new page - another
     * presence key or video id) it follows that page. A row of a page that is gone is never shown - kept as it was, it
     * would keep the camera off for good
     */
    public function testACameraTurnedOnFromAnotherPageFollowsThatPage(): void
    {
        self::assertTrue($this->show(self::OLIVIA, presenceKey: 'first-page'));
        self::assertSame([self::OLIVIA], array_column($this->shared()['cameras'], 'id'));

        // That page went (no heartbeat for longer than LiveVideoVoices::GONE_AFTER_MS): not shown any more
        self::assertInstanceOf(MockClock::class, $this->clock);
        $this->clock->modify('+2 minutes');
        self::assertSame([], $this->shared()['cameras']);

        // Turned on again from a new page: shown, with the new page's ids
        self::assertTrue($this->show(self::OLIVIA, identity: 'p:' . self::OLIVIA . ':screen', presenceKey: 'second-page'));
        self::assertSame([self::OLIVIA], array_column($this->shared()['cameras'], 'id'), 'on again from the new page');
        self::assertSame(['h:*', 'p:' . self::OLIVIA . ':screen'], $this->shared()['seen']);
        self::assertSame(1, $this->rows());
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

    private function show(string $participantId, null|string $identity = 'default', null|string $presenceKey = null): bool
    {
        $result = $this->dispatch(new ShowLoungeCamera(
            competitionId: self::COMPETITION,
            scope: $this->day->scope,
            roundId: self::ROUND,
            participantId: $participantId,
            identity: $identity === 'default' ? 'p:' . $participantId : $identity,
            presenceKey: $presenceKey ?? $participantId,
        ));
        self::assertIsBool($result);

        return $result;
    }

    /**
     * @return array{cameras: list<array{kind: string, id: string, round: null|string, video: null|string}>, seen: list<string>}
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
