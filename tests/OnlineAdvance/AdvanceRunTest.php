<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\OnlineAdvance;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\CompetitionParticipantRound;
use SpeedPuzzling\Web\Entity\OnlineAdvanceRun;
use SpeedPuzzling\Web\Exceptions\OnlineAdvanceRefused;
use SpeedPuzzling\Web\Message\ChooseAdvanceSolvers;
use SpeedPuzzling\Web\Message\DropAdvanceRun;
use SpeedPuzzling\Web\Message\GiveAnotherAdvanceTry;
use SpeedPuzzling\Web\Message\PruneOnlineMedia;
use SpeedPuzzling\Web\Message\PublishOnlineRoundWhenDone;
use SpeedPuzzling\Web\Message\ReleaseAdvanceRuns;
use SpeedPuzzling\Web\MessageHandler\PruneOnlineMediaHandler;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRepository;
use SpeedPuzzling\Web\Repository\OnlineAdvanceRunRepository;
use SpeedPuzzling\Web\Repository\OnlineRoundRepository;
use SpeedPuzzling\Web\Services\OnlineAdvance\AdvanceRunEvidence;
use SpeedPuzzling\Web\Services\OnlineAdvance\AdvanceRunRelease;
use SpeedPuzzling\Web\Services\OnlineAdvance\AdvanceSolving;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineAccess;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineRoundEndSafetyNet;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\OnlineTimelapse\OnlineTimelapseScene;
use SpeedPuzzling\Web\Tests\OverridesFeatureFlagEnv;
use SpeedPuzzling\Web\Value\OnlineAdvanceAccess;
use SpeedPuzzling\Web\Value\OnlineAdvanceOutcome;
use SpeedPuzzling\Web\Value\OnlineAdvanceReleaseProblem;
use SpeedPuzzling\Web\Value\OnlineAdvanceRunStatus;
use SpeedPuzzling\Web\Value\OnlineMediaKind;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * A solve recorded in advance through its messages (venue-parts.md §7): who may, one try, the server's clock, a late Done,
 * the host's decision, and the release - after the round has ended by its clock, once, before it publishes itself.
 */
final class AdvanceRunTest extends KernelTestCase
{
    use OverridesFeatureFlagEnv;

    private AdvanceRunScene $scene;

    protected function setUp(): void
    {
        foreach (OnlineTimelapseScene::env() as $name => $value) {
            $this->overrideFeatureFlagEnvValue($name, $value);
        }

        self::bootKernel();
        $this->scene = new AdvanceRunScene(self::getContainer());
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        $this->restoreFeatureFlagEnv();
    }

    public function testNobodyMayUntilTheHostsSaySo(): void
    {
        self::assertFalse($this->isOpen());
        self::assertSame(OnlineAdvanceRefused::NOT_ALLOWED, $this->refusal(fn () => $this->scene->prepare()));

        $this->scene->allow(OnlineAdvanceAccess::Chosen);
        self::assertFalse($this->isOpen());

        $choose = new ChooseAdvanceSolvers(AdvanceRunScene::COMPETITION, AdvanceRunScene::ROUND, AdvanceRunScene::HOST, [AdvanceRunScene::PERSON, OnlineRoundsFixture::PARTICIPANT_CONNECTED], [AdvanceRunScene::PERSON]);
        self::assertSame(1, $this->dispatch($choose));
        self::assertTrue($this->isOpen());
        self::assertFalse($this->isOpen(OnlineRoundsFixture::PARTICIPANT_CONNECTED));

        // An older page that never showed him takes nothing from him
        $this->dispatch(new ChooseAdvanceSolvers(AdvanceRunScene::COMPETITION, AdvanceRunScene::ROUND, AdvanceRunScene::HOST, [OnlineRoundsFixture::PARTICIPANT_CONNECTED], []));
        self::assertTrue($this->isOpen());

        $this->scene->allow(OnlineAdvanceAccess::Everybody, from: '2026-10-15');
        self::assertSame(OnlineAdvanceRefused::NOT_YET, $this->refusal(fn () => $this->scene->prepare()));
    }

    public function testWithoutTheTimelapseNothingIsSolvedInAdvance(): void
    {
        $this->scene->allow();
        $this->overrideFeatureFlagEnvValue('ONLINE_TIMELAPSE', '0');
        $this->scene = new AdvanceRunScene(self::getContainer());

        self::assertSame(OnlineAdvanceRefused::NO_RECORDING, $this->refusal(fn () => $this->scene->prepare()));
    }

    public function testTheClockIsTheServersAndTheBoxComesFirst(): void
    {
        $this->scene->allow();
        $run = $this->scene->prepare();
        self::assertMatchesRegularExpression('/^[A-Z0-9]{4}$/', $run->code);

        self::assertSame(OnlineAdvanceRefused::NO_BOX_PICTURE, $this->refusal(fn () => $this->dispatch(new \SpeedPuzzling\Web\Message\StartAdvanceRun(AdvanceRunScene::COMPETITION, AdvanceRunScene::ROUND, AdvanceRunScene::PERSON, $run->id->toString(), AdvanceRunScene::DEVICE))));

        $code = $run->code;
        $this->scene->pass(OnlineAdvanceRun::CODE_VALID_SECONDS + 1);
        self::assertSame(OnlineAdvanceRefused::CODE_EXPIRED, $this->refusal(fn () => $this->scene->start($run)));
        $this->scene->pass(1);
        $run = $this->scene->prepare();
        self::assertNotSame($code, $run->code);
        self::assertSame(OnlineAdvanceRefused::NO_BOX_PICTURE, $this->refusal(fn () => $this->dispatch(new \SpeedPuzzling\Web\Message\StartAdvanceRun(AdvanceRunScene::COMPETITION, AdvanceRunScene::ROUND, AdvanceRunScene::PERSON, $run->id->toString(), AdvanceRunScene::DEVICE))), 'the picture shows the old code');

        $this->scene->pass(1);
        $now = $this->scene->nowMs();
        $run = $this->scene->start($run);
        self::assertSame($now + 10_000, $run->startedAtMs);
        self::assertSame($now + 10_000 + 3_600_000, $run->endsAtMs);
    }

    public function testOneTryAndOnlyAHostGivesAnother(): void
    {
        $this->scene->allow();
        $run = $this->scene->running();
        self::assertSame(OnlineAdvanceRefused::ONE_TRY, $this->refusal(fn () => $this->scene->prepare()));

        $this->dispatch(new GiveAnotherAdvanceTry(AdvanceRunScene::COMPETITION, AdvanceRunScene::ROUND, $run->id->toString(), AdvanceRunScene::HOST));
        $second = $this->scene->prepare();
        self::assertNotSame($run->id->toString(), $second->id->toString());
        // The same seconds later: a host sees both, the pictures stay apart
        $second = $this->scene->start($second);
        $this->scene->pass(70);
        $this->scene->done($second, 120);
        $this->scene->pass(15);
        $second = $this->scene->send($second);

        self::assertCount(2, self::getContainer()->get(OnlineAdvanceRunRepository::class)->ofRound(AdvanceRunScene::ROUND));
        self::assertCount(1, self::getContainer()->get(AdvanceRunEvidence::class)->of($run)['chunks']);
        self::assertSame([], self::getContainer()->get(AdvanceRunEvidence::class)->of($second)['chunks']);

        // Never while a recording waits for the decision
        self::assertSame(OnlineAdvanceRefused::CHANGED_MEANWHILE, $this->refusal(fn () => $this->dispatch(new GiveAnotherAdvanceTry(AdvanceRunScene::COMPETITION, AdvanceRunScene::ROUND, $second->id->toString(), AdvanceRunScene::HOST))));
        // The first one, followed by another, is never accepted
        self::assertSame(OnlineAdvanceRefused::NOT_DECIDABLE, $this->refusal(fn () => $this->scene->accept($run)));
    }

    public function testNarrowingTheChoiceNeverTakesAwayAStartedRunButALimitHoldsTheNextOne(): void
    {
        $this->scene->allow(limit: 1);
        $run = $this->scene->running();
        self::assertSame(OnlineAdvanceRefused::FULL, $this->refusal(fn () => $this->scene->prepare(OnlineRoundsFixture::PARTICIPANT_CONNECTED)));

        $this->scene->allow(OnlineAdvanceAccess::Off);
        self::assertTrue($this->isOpen());
        $this->scene->done($run);
        $this->scene->pass(15);
        self::assertSame(OnlineAdvanceRunStatus::Sent, $this->scene->send($run)->status);
    }

    public function testADoneTakenBackDoesNotCountAndTheUndoWindowIsWaitedFor(): void
    {
        $this->scene->allow();
        $run = $this->scene->running();
        $tap = $this->scene->done($run, 600);
        self::assertSame(OnlineAdvanceRefused::UNDO_OPEN, $this->refusal(fn () => $this->scene->send($run)));
        $this->scene->pass(4);
        $this->scene->event($run, 'finish.button.undone', data: ['eventId' => $tap]);
        $this->scene->pass(20);
        self::assertSame(OnlineAdvanceRefused::NO_DONE, $this->refusal(fn () => $this->scene->send($run)));

        $this->scene->done($run, 900);
        $this->scene->pass(15);
        $run = $this->scene->send($run);
        self::assertSame(900, $run->sentSeconds());
    }

    /**
     * The network was gone at Done: the moment is the tap's, and a host must look at it - never accepted silently
     */
    public function testALateDoneKeepsItsMomentAndNeedsALook(): void
    {
        $this->scene->allow();
        $run = $this->scene->running();
        $this->scene->done($run, 1500, reportedLater: 400);
        $this->scene->pass(15);
        $run = $this->scene->send($run);

        self::assertSame(1500, $run->sentSeconds());
        $looks = self::getContainer()->get(AdvanceRunEvidence::class)->of($run)['looks'];
        self::assertContains(OnlineAdvanceOutcome::LOOK_LATE, $looks);
        self::assertSame(OnlineAdvanceRefused::NEEDS_A_LOOK, $this->refusal(fn () => $this->scene->accept($run, looked: false)));
        self::assertSame(OnlineAdvanceRunStatus::Accepted, $this->scene->accept($run)->status);
    }

    public function testClosingThePageDoesNotStopTheClockAndThePiecesAreAskedAtItsEnd(): void
    {
        $this->scene->allow();
        $run = $this->scene->running();
        $this->scene->pass(4000);
        self::assertSame(OnlineAdvanceRefused::NO_PIECES, $this->refusal(fn () => $this->scene->send($run)));

        $late = $this->scene->recorded($run, [$this->scene->body(Uuid::uuid7()->toString(), 'finish.button', (int) $run->endsAtMs + 60_000)]);
        self::assertNull(OnlineAdvanceOutcome::of($run, self::getContainer()->get(\SpeedPuzzling\Web\Repository\OnlineAdvanceEventRepository::class)->ofRun($run->id->toString()))->finish, 'a Done after the time is none: ' . json_encode($late, JSON_THROW_ON_ERROR));

        $this->scene->event($run, 'timeup.pieces', data: ['pieces' => 100, 'measure' => 'left']);
        $run = $this->scene->send($run);
        self::assertNull($run->sentSeconds());
        $run = $this->scene->accept($run);
        self::assertNull($run->acceptedSeconds);
        self::assertSame(2900, $run->acceptedPiecesPlaced);
    }

    public function testTheLiveRoundIsClosedForThemAndAHostOpensItOnlyWithoutADone(): void
    {
        $this->scene->allow();
        $run = $this->scene->running();
        $this->scene->roundRan(1);

        $context = self::getContainer()->get(OnlineAccess::class)->forToken(AdvanceRunScene::TOKEN);
        self::assertTrue($context->solvedInAdvance);

        $this->dispatch(new DropAdvanceRun(AdvanceRunScene::COMPETITION, AdvanceRunScene::ROUND, $run->id->toString(), AdvanceRunScene::HOST));
        self::assertFalse(self::getContainer()->get(OnlineAccess::class)->forToken(AdvanceRunScene::TOKEN)->solvedInAdvance);
    }

    public function testARunWithADoneIsNeverDropped(): void
    {
        $this->scene->allow();
        $run = $this->scene->running();
        $this->scene->done($run);

        self::assertSame(OnlineAdvanceRefused::HAS_DONE, $this->refusal(fn () => $this->dispatch(new DropAdvanceRun(AdvanceRunScene::COMPETITION, AdvanceRunScene::ROUND, $run->id->toString(), AdvanceRunScene::HOST))));
    }

    public function testAcceptedItBecomesOfficialOnceAfterTheRoundHasEnded(): void
    {
        $this->scene->allow();
        $run = $this->scene->accept($this->scene->sent());
        self::assertSame(1800, $run->acceptedSeconds);
        self::assertNull($this->officialSeconds());

        // Not before the start, not while it runs - whoever asks
        $this->release();
        $this->release(byHand: true);
        self::assertNull($this->officialSeconds());
        $this->scene->roundRan(30);
        $this->release();
        $this->release(byHand: true);
        self::assertNull($this->officialSeconds());

        $this->scene->roundRan(61);
        self::assertCount(1, (array) $this->release());
        self::assertSame(1800, $this->officialSeconds());
        self::assertSame([], $this->release(), 'a second delivery changes nothing');
        self::assertSame(1800, $this->officialSeconds());
        self::assertNotNull($this->fresh($run)->releasedAt);

        $by = self::getContainer()->get(Connection::class)->fetchOne('SELECT result_entered_by_id FROM competition_participant_round WHERE id = :id', ['id' => OnlineRoundsFixture::ENTRY_ANONYMOUS]);
        self::assertSame(AdvanceRunScene::HOST, $by, 'entered by the host who accepted it');
    }

    /**
     * "End now" by mistake, taken back with a Reset within the two minutes: the release planned for that end finds another
     * clock and does nothing
     */
    public function testAResetAfterTheEndLeavesNothingToRelease(): void
    {
        $this->scene->allow();
        $this->scene->accept($this->scene->sent());
        $this->scene->roundRan(61);
        $endedAtMs = \SpeedPuzzling\Web\Value\RoundClock::fromRound($this->onlineRound()->round, self::getContainer()->get(\Psr\Clock\ClockInterface::class)->now())->endsAtMs;
        self::assertNotNull($endedAtMs);

        // The round begins again
        $this->scene->roundRan(5);
        $this->dispatch(new ReleaseAdvanceRuns(AdvanceRunScene::COMPETITION, AdvanceRunScene::ROUND, $endedAtMs));
        self::assertNull($this->officialSeconds());
        // … and a message of the old end after the new one has ended too
        $this->scene->roundRan(62);
        $this->dispatch(new ReleaseAdvanceRuns(AdvanceRunScene::COMPETITION, AdvanceRunScene::ROUND, $endedAtMs));
        self::assertNull($this->officialSeconds());
    }

    public function testTheReleaseIsPlannedBeforeTheRoundPublishesItself(): void
    {
        $this->scene->allow();
        $this->scene->accept($this->scene->sent());
        $database = self::getContainer()->get(Connection::class);
        $database->executeStatement("UPDATE online_round SET confirmation = 'automatic', publishes_itself = true WHERE round_id = :round", ['round' => AdvanceRunScene::ROUND]);
        $this->scene->roundRan(0);

        $this->queue()->reset();
        self::getContainer()->get(OnlineRoundEndSafetyNet::class)->plan($this->onlineRound(), $this->now());
        $delays = [];

        foreach ($this->queue()->getSent() as $envelope) {
            $delays[$envelope->getMessage()::class] = $envelope->last(DelayStamp::class)?->getDelay();
        }

        self::assertSame(3_600_000 + AdvanceRunRelease::AFTER_END_MS, $delays[ReleaseAdvanceRuns::class] ?? null);
        self::assertGreaterThan($delays[ReleaseAdvanceRuns::class], $delays[PublishOnlineRoundWhenDone::class] ?? null);
    }

    public function testAnAcceptAfterTheEndAsksForTheReleaseItself(): void
    {
        $this->scene->allow();
        $run = $this->scene->sent();
        $this->scene->roundRan(90);
        $this->queue()->reset();
        $this->scene->accept($this->fresh($run));

        $planned = array_values(array_filter($this->queue()->getSent(), static fn (Envelope $envelope): bool => $envelope->getMessage() instanceof ReleaseAdvanceRuns));
        self::assertCount(1, $planned);
        self::assertSame(0, $planned[0]->last(DelayStamp::class)?->getDelay());
        $this->dispatch($planned[0]->getMessage(), received: true);
        self::assertSame(1800, $this->officialSeconds());
    }

    public function testARoundThatNeverRanIsReleasedByHandAfterItsPlannedEnd(): void
    {
        $this->scene->allow();
        $this->scene->accept($this->scene->sent());
        self::getContainer()->get(Connection::class)->executeStatement('UPDATE competition_round SET starts_at = :at WHERE id = :id', ['at' => $this->now()->modify('-2 hours')->format('Y-m-d H:i:s'), 'id' => AdvanceRunScene::ROUND]);
        self::getContainer()->get(EntityManagerInterface::class)->clear();

        self::assertSame([], $this->release());
        self::assertCount(1, (array) $this->release(byHand: true));
        self::assertSame(1800, $this->officialSeconds());
    }

    public function testAnotherResultIsNeverOverwritten(): void
    {
        $this->scene->allow();
        $run = $this->scene->accept($this->scene->sent());
        self::getContainer()->get(Connection::class)->executeStatement('UPDATE competition_participant_round SET result_seconds = 2000 WHERE id = :id', ['id' => OnlineRoundsFixture::ENTRY_ANONYMOUS]);
        $this->scene->roundRan(61);

        self::assertSame([], $this->release());
        self::assertSame(2000, $this->officialSeconds());
        self::assertSame(OnlineAdvanceReleaseProblem::OtherResult, $this->fresh($run)->releaseProblem);
    }

    public function testAHostSeesTheStatusTheyDecideAboutAndSaysWhy(): void
    {
        $this->scene->allow();
        $run = $this->scene->sent();
        self::assertSame(OnlineAdvanceRefused::NO_REASON, $this->refusal(fn () => $this->scene->refuse($run, ' ')));
        $run = $this->scene->refuse($run);
        self::assertSame(OnlineAdvanceRefused::CHANGED_MEANWHILE, $this->refusal(fn () => $this->scene->decide($run, accept: true, seen: OnlineAdvanceRunStatus::Sent)));
        self::assertSame(OnlineAdvanceRefused::INVALID_RESULT, $this->refusal(fn () => $this->scene->accept($run, seconds: 3601)));
        // Corrected, and a refusal taken back
        self::assertSame(1750, $this->scene->accept($run, seconds: 1750)->acceptedSeconds);
    }

    /**
     * The pictures are kept for days after the ROUND, however long ago the solve was recorded
     */
    public function testThePicturesStayUntilDaysAfterTheRoundsEnd(): void
    {
        $this->scene->allow();
        $run = $this->scene->sent();
        $database = self::getContainer()->get(Connection::class);
        $database->executeStatement("UPDATE online_entry_media SET created_at = created_at - INTERVAL '40 days' WHERE advance_run_id = :run", ['run' => $run->id->toString()]);
        $count = fn (): mixed => $database->fetchOne("SELECT COUNT(*) FROM online_entry_media WHERE advance_run_id = :run AND kind = 'timelapse_chunk'", ['run' => $run->id->toString()]);

        $this->prune();
        self::assertSame(1, $count(), 'the round has not even begun');

        $this->scene->roundRan(6 * 24 * 60);
        $this->prune();
        self::assertSame(1, $count());
        $this->scene->roundRan(8 * 24 * 60);
        $this->prune();
        self::assertSame(0, $count());
        self::assertGreaterThan(0, $database->fetchOne('SELECT COUNT(*) FROM online_entry_media WHERE advance_run_id = :run', ['run' => $run->id->toString()]), 'the box and the finish are evidence, kept longer');
    }

    private function prune(): void
    {
        self::getContainer()->get(PruneOnlineMediaHandler::class)(new PruneOnlineMedia(olderThanDays: 30));
        self::getContainer()->get(EntityManagerInterface::class)->clear();
    }

    private function release(bool $byHand = false): mixed
    {
        return $this->dispatch(new ReleaseAdvanceRuns(AdvanceRunScene::COMPETITION, AdvanceRunScene::ROUND, byHand: $byHand), received: true);
    }

    private function dispatch(object $message, bool $received = false): mixed
    {
        return self::getContainer()->get(MessageBusInterface::class)->dispatch($message, $received || $message instanceof ReleaseAdvanceRuns ? [new ReceivedStamp('async')] : [])
            ->last(HandledStamp::class)?->getResult();
    }

    private function refusal(callable $do): null|string
    {
        try {
            $do();
        } catch (OnlineAdvanceRefused $refused) {
            return $refused->reason;
        }

        return null;
    }

    private function isOpen(string $participantId = AdvanceRunScene::PERSON): bool
    {
        return self::getContainer()->get(AdvanceSolving::class)->isOpenFor($this->onlineRound(), self::getContainer()->get(CompetitionParticipantRepository::class)->get($participantId));
    }

    private function onlineRound(): \SpeedPuzzling\Web\Entity\OnlineRound
    {
        return self::getContainer()->get(OnlineRoundRepository::class)->ofRound(AdvanceRunScene::ROUND) ?? throw new \LogicException('The fixture round is online.');
    }

    private function fresh(OnlineAdvanceRun $run): OnlineAdvanceRun
    {
        return self::getContainer()->get(OnlineAdvanceRunRepository::class)->get($run->id->toString());
    }

    private function officialSeconds(): null|int
    {
        $seconds = self::getContainer()->get(Connection::class)->fetchOne('SELECT result_seconds FROM competition_participant_round WHERE id = :id', ['id' => OnlineRoundsFixture::ENTRY_ANONYMOUS]);

        return is_int($seconds) ? $seconds : null;
    }

    private function now(): \DateTimeImmutable
    {
        return self::getContainer()->get(\Psr\Clock\ClockInterface::class)->now();
    }

    private function queue(): InMemoryTransport
    {
        $transport = self::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $transport);

        return $transport;
    }
}
