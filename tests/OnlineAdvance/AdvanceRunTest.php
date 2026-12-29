<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\OnlineAdvance;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\OnlineAdvanceRun;
use SpeedPuzzling\Web\Exceptions\OnlineAdvanceRefused;
use SpeedPuzzling\Web\Message\AnswerAdvanceRequest;
use SpeedPuzzling\Web\Message\AskToSolveInAdvance;
use SpeedPuzzling\Web\Message\ChooseAdvanceSolvers;
use SpeedPuzzling\Web\Message\ClaimOnlineTeamCaptain;
use SpeedPuzzling\Web\Message\DeletePlayer;
use SpeedPuzzling\Web\Message\DropAdvanceRun;
use SpeedPuzzling\Web\Message\GiveAnotherAdvanceTry;
use SpeedPuzzling\Web\Message\PruneOnlineMedia;
use SpeedPuzzling\Web\Message\PublishOnlineRoundWhenDone;
use SpeedPuzzling\Web\Message\ReleaseAdvanceRuns;
use SpeedPuzzling\Web\Message\StartAdvanceRun;
use SpeedPuzzling\Web\MessageHandler\PruneOnlineMediaHandler;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRepository;
use SpeedPuzzling\Web\Repository\OnlineAdvanceRunRepository;
use SpeedPuzzling\Web\Repository\OnlineRoundRepository;
use SpeedPuzzling\Web\Results\AdvanceSolversChosen;
use SpeedPuzzling\Web\Services\OnlineAdvance\AdvanceHosts;
use SpeedPuzzling\Web\Services\OnlineAdvance\AdvanceRunEvidence;
use SpeedPuzzling\Web\Services\OnlineAdvance\AdvanceRunState;
use SpeedPuzzling\Web\Services\OnlineAdvance\AdvanceSolving;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineAccess;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineRoundEndSafetyNet;
use SpeedPuzzling\Web\Tests\DataFixtures\OnlineRoundsFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\OnlineTimelapse\OnlineTimelapseScene;
use SpeedPuzzling\Web\Tests\OverridesFeatureFlagEnv;
use SpeedPuzzling\Web\Value\OnlineAdvanceAccess;
use SpeedPuzzling\Web\Value\OnlineAdvanceOutcome;
use SpeedPuzzling\Web\Value\OnlineAdvanceReleaseProblem;
use SpeedPuzzling\Web\Value\OnlineAdvanceRunStatus;
use SpeedPuzzling\Web\Value\OnlineEntryQuota;
use SpeedPuzzling\Web\Value\OnlineMediaKind;
use SpeedPuzzling\Web\Value\OnlineToken;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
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
    use BuildsAdvanceRunScene;
    use OverridesFeatureFlagEnv;

    private AdvanceRunScene $scene;

    protected function setUp(): void
    {
        foreach (OnlineTimelapseScene::env() as $name => $value) {
            $this->overrideFeatureFlagEnvValue($name, $value);
        }

        self::bootKernel();
        $this->scene = $this->scene();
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
        self::assertEquals(new AdvanceSolversChosen(1, false), $this->dispatch($choose));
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
        $this->scene = $this->scene();

        self::assertSame(OnlineAdvanceRefused::NO_RECORDING, $this->refusal(fn () => $this->scene->prepare()));
    }

    /**
     * Recording turned off after the hosts opened the round to chosen people or somebody asked: nobody new is allowed, but
     * a permission can be taken away and a request declined
     */
    public function testWithoutTheTimelapseNobodyNewIsAllowed(): void
    {
        $this->scene->allow(OnlineAdvanceAccess::Link);
        $other = OnlineRoundsFixture::PARTICIPANT_CONNECTED;
        $this->dispatch(new ChooseAdvanceSolvers(AdvanceRunScene::COMPETITION, AdvanceRunScene::ROUND, AdvanceRunScene::HOST, [AdvanceRunScene::PERSON], [AdvanceRunScene::PERSON]));
        $request = Uuid::uuid7()->toString();
        $this->dispatch(new AskToSolveInAdvance($request, AdvanceRunScene::COMPETITION, AdvanceRunScene::ROUND, 'Somebody Unknown', null, OnlineToken::generate()));

        $this->overrideFeatureFlagEnvValue('ONLINE_TIMELAPSE', '0');
        $this->scene = $this->scene();
        $database = self::getContainer()->get(Connection::class);
        $allowed = static fn (): array => $database->fetchFirstColumn('SELECT participant_id FROM online_advance_permission');
        $people = $database->fetchOne('SELECT COUNT(*) FROM competition_participant');

        // Who has it keeps it, the new tick gives nothing
        $this->dispatch(new ChooseAdvanceSolvers(AdvanceRunScene::COMPETITION, AdvanceRunScene::ROUND, AdvanceRunScene::HOST, [AdvanceRunScene::PERSON, $other], [AdvanceRunScene::PERSON, $other]));
        self::assertSame(OnlineAdvanceRefused::NO_RECORDING, $this->refusal(fn () => $this->dispatch(new AnswerAdvanceRequest(AdvanceRunScene::COMPETITION, AdvanceRunScene::ROUND, $request, AdvanceRunScene::HOST, true))));
        self::assertSame([AdvanceRunScene::PERSON], $allowed());
        self::assertSame($people, $database->fetchOne('SELECT COUNT(*) FROM competition_participant'));

        $this->dispatch(new AnswerAdvanceRequest(AdvanceRunScene::COMPETITION, AdvanceRunScene::ROUND, $request, AdvanceRunScene::HOST, false));
        self::assertSame('declined', $database->fetchOne('SELECT status FROM online_advance_request WHERE id = :id', ['id' => $request]));
        $this->dispatch(new ChooseAdvanceSolvers(AdvanceRunScene::COMPETITION, AdvanceRunScene::ROUND, AdvanceRunScene::HOST, [AdvanceRunScene::PERSON, $other], [$other]));
        self::assertSame([], $allowed(), 'taken away in the same form as a tick that gives nothing');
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
        $this->scene->pass(31 * 60);

        $this->dispatch(new GiveAnotherAdvanceTry(AdvanceRunScene::COMPETITION, AdvanceRunScene::ROUND, $run->id->toString(), AdvanceRunScene::HOST, $run->status));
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
        self::assertSame(OnlineAdvanceRefused::CHANGED_MEANWHILE, $this->refusal(fn () => $this->dispatch(new GiveAnotherAdvanceTry(AdvanceRunScene::COMPETITION, AdvanceRunScene::ROUND, $second->id->toString(), AdvanceRunScene::HOST, $second->status))));
        // The first one, followed by another, is never accepted
        self::assertSame(OnlineAdvanceRefused::NOT_DECIDABLE, $this->refusal(fn () => $this->scene->accept($run)));
    }

    /**
     * A phone without a network for half an hour: the host thinks they are gone and gives another try, then the phone is back.
     * The recording of a finished solve stays the host's to decide - whether Done or the word of the other try comes first
     */
    public function testASolveFinishedWithoutANetworkIsDecidedAlthoughAnotherTryWasGiven(): void
    {
        $this->scene->allow();
        $run = $this->scene->running();
        $this->scene->pass(35 * 60);
        $this->scene->another($run);
        self::assertTrue($this->ownRun()['anotherTry']);
        self::assertSame([], $this->state()['goneRuns']);

        // Done at 30:00 on the clock, told seven minutes late
        $this->scene->done($run, 1800);
        $this->scene->pass(15);
        $run = $this->scene->send($run);
        self::assertSame(OnlineAdvanceRunStatus::Sent, $run->status);
        self::assertSame(1800, $run->sentSeconds());
        // It waits for the hosts: no second recording beside it
        self::assertSame(OnlineAdvanceRefused::ONE_TRY, $this->refusal(fn () => $this->scene->prepare()));
        self::assertContains('late', self::getContainer()->get(AdvanceRunEvidence::class)->of($run)['looks'], 'a Done told late is looked at');
        self::assertSame(OnlineAdvanceRefused::NEEDS_A_LOOK, $this->refusal(fn () => $this->scene->accept($run, looked: false)));

        $run = $this->scene->accept($run);
        self::assertSame(OnlineAdvanceRunStatus::Accepted, $run->status);
        self::assertNull($run->anotherTryAt, 'accepting closes the other try');
        self::assertSame(OnlineAdvanceRefused::ONE_TRY, $this->refusal(fn () => $this->scene->prepare()));
    }

    public function testRefusingItLeavesThemTheOtherTry(): void
    {
        $this->scene->allow();
        $run = $this->scene->running();
        $this->scene->pass(35 * 60);
        $this->scene->another($run);
        $this->scene->done($run, 1800);
        $this->scene->pass(15);
        $this->scene->refuse($this->scene->send($run));

        self::assertSame('refused', $this->ownRun()['status']);
        self::assertSame('The table was not in the picture.', $this->ownRun()['reason']);
        $second = $this->scene->prepare();
        self::assertNotSame($run->id->toString(), $second->id->toString());
        self::assertSame(OnlineAdvanceRefused::NOT_DECIDABLE, $this->refusal(fn () => $this->scene->accept($run)), 'the new one was begun');
    }

    /**
     * The other way round: the new try was begun before the phone came back. Its Done is taken (the hosts see it) but the
     * page is told that this one counts no more
     */
    public function testOnceTheNewTryIsBegunTheEarlierOneSaysThatItCountsNoMore(): void
    {
        $this->scene->allow();
        $run = $this->scene->running();
        $this->scene->pass(35 * 60);
        $this->scene->another($run);
        $second = $this->scene->prepare();
        self::assertSame([$run->id->toString()], $this->state()['goneRuns']);
        $this->scene->done($run, 1800);
        $this->scene->pass(15);
        self::assertSame(OnlineAdvanceRefused::REPLACED, $this->refusal(fn () => $this->scene->send($run)));
        self::assertSame($second->id->toString(), $this->ownRun()['id']);
    }

    /**
     * Back at the table with the first solve: theirs again, no host ends it - and nothing keeps a left one alive
     */
    public function testWhoComesBackToTheFirstSolveIsAtItAgain(): void
    {
        $this->scene->allow();
        $run = $this->scene->running();
        $this->scene->pass(31 * 60);
        $this->scene->another($run);
        $hosts = self::getContainer()->get(AdvanceHosts::class);
        self::assertSame(AdvanceHosts::DROPPED, $hosts->listOf($run));
        $this->scene->event($run, 'page.visible');
        self::assertSame(AdvanceHosts::GOING, $hosts->listOf($run));
        self::assertSame(OnlineAdvanceRefused::STILL_SOLVING, $this->refusal(fn () => $this->dispatch(new DropAdvanceRun(AdvanceRunScene::COMPETITION, AdvanceRunScene::ROUND, $run->id->toString(), AdvanceRunScene::HOST, $run->status))));

        $this->scene->prepare();
        $this->scene->event($run, 'page.visible');
        self::assertSame(AdvanceHosts::DROPPED, $hosts->listOf($run), 'followed by another one');
    }

    /**
     * "I agree that the pictures of my table are recorded" - said for this very recording, and the server asks, not the page
     */
    public function testNothingStartsWithoutTheirConsentToThisRecording(): void
    {
        $this->scene->allow();
        $run = $this->scene->prepare(consent: false);
        $this->scene->picture($run, OnlineMediaKind::Start);
        $start = fn (OnlineAdvanceRun $run) => $this->dispatch(new StartAdvanceRun(AdvanceRunScene::COMPETITION, AdvanceRunScene::ROUND, AdvanceRunScene::PERSON, $run->id->toString(), AdvanceRunScene::DEVICE));
        self::assertFalse($this->ownRun()['consent']);
        self::assertSame(OnlineAdvanceRefused::NO_CONSENT, $this->refusal(fn () => $start($run)));
        self::assertSame(OnlineAdvanceRunStatus::Prepared, $run->status);

        // Sent again by the page (it was lost on its way): nobody is locked out
        $this->scene->event($run, 'consent.given');
        self::assertTrue($this->ownRun()['consent']);
        $start($run);
        self::assertSame(OnlineAdvanceRunStatus::Running, $run->status);

        // The one before says nothing about the next one
        $this->scene->pass(31 * 60);
        $this->scene->another($run);
        $second = $this->scene->prepare(consent: false);
        $this->scene->picture($second, OnlineMediaKind::Start);
        self::assertSame(OnlineAdvanceRefused::NO_CONSENT, $this->refusal(fn () => $start($second)));
    }

    /**
     * What the device may take off itself (assets/online/advance_store.js): never a run that may still count
     */
    public function testThePageIsToldWhichRunsCountNoMore(): void
    {
        $this->scene->allow();
        self::assertSame([], $this->state()['goneRuns']);
        $first = $this->scene->running();
        $this->scene->pass(31 * 60);
        $this->dispatch(new GiveAnotherAdvanceTry(AdvanceRunScene::COMPETITION, AdvanceRunScene::ROUND, $first->id->toString(), AdvanceRunScene::HOST, $first->status));
        self::assertSame([], $this->state()['goneRuns'], 'another try given, none begun');

        $second = $this->scene->running();
        self::assertSame([$first->id->toString()], $this->state()['goneRuns']);
        $this->scene->pass(31 * 60);
        $this->dispatch(new DropAdvanceRun(AdvanceRunScene::COMPETITION, AdvanceRunScene::ROUND, $second->id->toString(), AdvanceRunScene::HOST, $second->status));
        self::assertSame([$second->id->toString(), $first->id->toString()], $this->state()['goneRuns']);
    }

    /**
     * Whoever is solving right now never loses it to a host's click: neither another try nor "solve it live"
     */
    public function testNobodyIsTakenOutOfASolveThatIsGoingOn(): void
    {
        $this->scene->allow();
        $run = $this->scene->running();
        $another = fn () => $this->dispatch(new GiveAnotherAdvanceTry(AdvanceRunScene::COMPETITION, AdvanceRunScene::ROUND, $run->id->toString(), AdvanceRunScene::HOST, $run->status));
        $drop = fn () => $this->dispatch(new DropAdvanceRun(AdvanceRunScene::COMPETITION, AdvanceRunScene::ROUND, $run->id->toString(), AdvanceRunScene::HOST, $run->status));
        self::assertSame(OnlineAdvanceRefused::STILL_SOLVING, $this->refusal($another));
        self::assertSame(OnlineAdvanceRefused::STILL_SOLVING, $this->refusal($drop));

        // Something still comes from their page now and then
        $this->scene->pass(25 * 60);
        $this->scene->event($run, 'page.visible');
        $this->scene->pass(25 * 60);
        self::assertSame(OnlineAdvanceRefused::STILL_SOLVING, $this->refusal($another));
        self::assertSame(OnlineAdvanceRunStatus::Running, $run->status);
        $this->scene->event($run, 'page.visible');

        // The time is over: a Done of the last second may still be on its way, then the host may go on
        $this->scene->pass(12 * 60);
        self::assertSame(OnlineAdvanceRefused::STILL_SOLVING, $this->refusal($drop));
        $this->scene->pass(15 * 60);
        $another();
        self::assertNotNull($run->anotherTryAt);
    }

    /**
     * The page closed for good: nothing has come for half an hour
     */
    public function testARunNobodyIsAtAnyMoreIsTheHostsAgain(): void
    {
        $this->scene->allow();
        $run = $this->scene->running();
        $this->scene->pass(31 * 60);
        $this->dispatch(new DropAdvanceRun(AdvanceRunScene::COMPETITION, AdvanceRunScene::ROUND, $run->id->toString(), AdvanceRunScene::HOST, $run->status));
        self::assertSame(OnlineAdvanceRunStatus::Dropped, $run->status);
        self::assertSame(OnlineAdvanceRefused::ONE_TRY, $this->refusal(fn () => $this->dispatch(new StartAdvanceRun(AdvanceRunScene::COMPETITION, AdvanceRunScene::ROUND, AdvanceRunScene::PERSON, $run->id->toString(), AdvanceRunScene::DEVICE))), 'a Start that waited for it is none');
    }

    /**
     * The page of the recording before is still open at the host when the next try begins
     */
    public function testTheTryBeforeDoesNotTakeAwayTheOneThatIsGoingOn(): void
    {
        $this->scene->allow();
        $first = $this->scene->running();
        $this->scene->pass(80 * 60);
        $this->dispatch(new GiveAnotherAdvanceTry(AdvanceRunScene::COMPETITION, AdvanceRunScene::ROUND, $first->id->toString(), AdvanceRunScene::HOST, $first->status));
        $second = $this->scene->running();

        self::assertSame(OnlineAdvanceRefused::STILL_SOLVING, $this->refusal(fn () => $this->dispatch(new DropAdvanceRun(AdvanceRunScene::COMPETITION, AdvanceRunScene::ROUND, $first->id->toString(), AdvanceRunScene::HOST, $first->status))));
        self::assertSame(OnlineAdvanceRunStatus::Running, $second->status);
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
        $this->scene->pass(31 * 60);
        $this->scene->roundRan(1);

        $context = self::getContainer()->get(OnlineAccess::class)->forToken(AdvanceRunScene::TOKEN);
        self::assertTrue($context->solvedInAdvance);

        $this->dispatch(new DropAdvanceRun(AdvanceRunScene::COMPETITION, AdvanceRunScene::ROUND, $run->id->toString(), AdvanceRunScene::HOST, $run->status));
        self::assertFalse(self::getContainer()->get(OnlineAccess::class)->forToken(AdvanceRunScene::TOKEN)->solvedInAdvance);
    }

    /**
     * A round that never used it is asked nothing about runs; one whose hosts switched it off again still knows its runs
     */
    public function testSwitchedOffAgainARunStillKeepsThemOutOfTheLiveRound(): void
    {
        self::assertFalse($this->onlineRound()->advanceEverAllowed);
        $this->scene->allow(OnlineAdvanceAccess::Off);
        self::assertFalse($this->onlineRound()->advanceEverAllowed);

        $this->scene->allow();
        $this->scene->running();
        $this->scene->allow(OnlineAdvanceAccess::Off);
        $this->scene->roundRan(1);

        self::assertTrue($this->onlineRound()->advanceEverAllowed);
        self::assertTrue(self::getContainer()->get(OnlineAccess::class)->forToken(AdvanceRunScene::TOKEN)->solvedInAdvance);
    }

    /**
     * A request of the phone read the run, then waited for the host's accept: nothing of it lands on an accepted run
     */
    public function testNothingIsTakenForARunAcceptedWhileTheRequestWaited(): void
    {
        $this->scene->allow();
        $run = $this->scene->running();
        $this->scene->done($run);
        // Another process's commit - this one still holds the run as it read it
        self::getContainer()->get(Connection::class)->executeStatement("UPDATE online_advance_run SET status = 'accepted' WHERE id = :run", ['run' => $run->id->toString()]);
        self::assertSame(OnlineAdvanceRunStatus::Running, $run->status);

        $id = Uuid::uuid7()->toString();
        $answer = $this->scene->recorded($run, [$this->scene->body($id, 'finish.button.undone', $this->scene->nowMs(), ['eventId' => Uuid::uuid7()->toString()])]);
        self::assertSame([['id' => $id, 'reason' => 'run_closed']], $answer['refused']);
    }

    public function testNoPictureIsTakenForARunAcceptedWhileTheRequestWaited(): void
    {
        $this->scene->allow();
        $run = $this->scene->running();
        self::getContainer()->get(Connection::class)->executeStatement("UPDATE online_advance_run SET status = 'accepted' WHERE id = :run", ['run' => $run->id->toString()]);

        self::assertSame(OnlineAdvanceRefused::NOT_RUNNING, $this->refusal(fn () => $this->scene->picture($run, \SpeedPuzzling\Web\Value\OnlineMediaKind::Button)));
    }

    public function testARunWithADoneIsNeverDropped(): void
    {
        $this->scene->allow();
        $run = $this->scene->running();
        $this->scene->done($run);

        self::assertSame(OnlineAdvanceRefused::HAS_DONE, $this->refusal(fn () => $this->dispatch(new DropAdvanceRun(AdvanceRunScene::COMPETITION, AdvanceRunScene::ROUND, $run->id->toString(), AdvanceRunScene::HOST, $run->status))));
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

        self::assertSame(3_600_000 + ReleaseAdvanceRuns::AFTER_END_MS, $delays[ReleaseAdvanceRuns::class] ?? null);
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
        $this->solvedFortyDaysAgo($run);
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

    /**
     * Its clock never started: a host may still judge and release by hand, so the pictures stay 30 days after the planned
     * end - and go then, whatever the planned end's kind of round
     */
    public function testARoundThatNeverRanKeepsThePicturesForThirtyDaysAfterItsPlannedEnd(): void
    {
        $this->scene->allow();
        $run = $this->scene->sent();
        $database = self::getContainer()->get(Connection::class);
        $database->executeStatement("UPDATE online_entry_media SET created_at = created_at - INTERVAL '400 days' WHERE advance_run_id = :run", ['run' => $run->id->toString()]);
        $count = fn (string $kinds): mixed => $database->fetchOne("SELECT COUNT(*) FROM online_entry_media WHERE advance_run_id = :run AND kind {$kinds}", ['run' => $run->id->toString()]);
        $plannedDaysAgo = function (int $days) use ($database): void {
            $database->executeStatement('UPDATE competition_round SET starts_at = :at, stopwatch_started_at = NULL WHERE id = :id', ['at' => $this->now()->modify(sprintf('-%d days', $days))->modify('-70 minutes')->format('Y-m-d H:i:s'), 'id' => AdvanceRunScene::ROUND]);
            $this->prune();
        };

        $plannedDaysAgo(29);
        self::assertSame(1, $count("= 'timelapse_chunk'"), 'a live round would have lost them after 7');
        $plannedDaysAgo(31);
        self::assertSame(0, $count("= 'timelapse_chunk'"));
        self::assertGreaterThan(0, $count("<> 'timelapse_chunk'"));
        $plannedDaysAgo(366);
        self::assertSame(0, $count("<> 'timelapse_chunk'"));
    }

    /**
     * Ended early: the days count from there, not from the limit's end
     */
    public function testTheDaysCountFromTheRealEnd(): void
    {
        $this->scene->allow();
        $run = $this->scene->sent();
        $database = self::getContainer()->get(Connection::class);
        $this->solvedFortyDaysAgo($run);
        $this->scene->roundRan(8 * 24 * 60);
        $count = fn (): mixed => $database->fetchOne("SELECT COUNT(*) FROM online_entry_media WHERE advance_run_id = :run AND kind = 'timelapse_chunk'", ['run' => $run->id->toString()]);
        // A round of 10 days' limit, stopped after one hour
        $database->executeStatement('UPDATE competition_round SET minutes_limit = 14400 WHERE id = :id', ['id' => AdvanceRunScene::ROUND]);
        $this->prune();
        self::assertSame(1, $count());
        $database->executeStatement("UPDATE competition_round SET stopwatch_status = 'stopped', stopwatch_stopped_at = stopwatch_started_at + INTERVAL '1 hour' WHERE id = :id", ['id' => AdvanceRunScene::ROUND]);
        $this->prune();
        self::assertSame(0, $count());
    }

    /**
     * Before the round, wherever the test puts it: the days of a solve begun after it count from its own end (SolveAfterTheRoundTest)
     */
    private function solvedFortyDaysAgo(OnlineAdvanceRun $run): void
    {
        self::getContainer()->get(Connection::class)->executeStatement(
            "UPDATE online_advance_run SET created_at = created_at - INTERVAL '40 days', sent_at = sent_at - INTERVAL '40 days', started_at_ms = started_at_ms - 3456000000, ends_at_ms = ends_at_ms - 3456000000 WHERE id = :run",
            ['run' => $run->id->toString()],
        );
    }

    /**
     * Twelve hours with a picture every 10.8 seconds: below every limit of an entry, at a busy picture's size
     */
    public function testTheLongestRunFitsItsQuota(): void
    {
        $everyMs = AdvanceRunEvidence::frameEveryMs(null);
        $minutes = self::number(OnlineAdvanceRun::NO_LIMIT_MINUTES);
        $frames = self::number((int) ceil($minutes * 60_000 / $everyMs));
        $chunks = self::number((int) ceil($frames / 10));

        self::assertLessThanOrEqual(4_000, $frames);
        // A host's reload or a camera gone for a moment makes chunks shorter: twice as many still fit
        self::assertLessThan(OnlineEntryQuota::MAX_ADVANCE_CHUNKS_PER_RUN, 2 * $chunks);
        self::assertLessThan(OnlineEntryQuota::MAX_TIMELAPSE_BYTES_PER_ENTRY, self::number($frames * 200 * 1024));
        // An event for every chunk and photo, a camera and a page that come and go every minute
        self::assertLessThan(OnlineEntryQuota::MAX_EVENTS_PER_ENTRY, 2 * $chunks + 4 * $minutes);
    }

    /**
     * A page that flickered five thousand times must not cost the person the result
     */
    public function testTheEventCapNeverRefusesWhatTheResultIsMadeOf(): void
    {
        $this->scene->allow();
        $run = $this->scene->running();
        self::getContainer()->get(Connection::class)->executeStatement(
            "INSERT INTO online_advance_event (id, device_id, type, client_ms, received_at_ms, payload, run_id)
             SELECT gen_uuid_v7(), 'phone', 'page.hidden', :at, :at, '{}', :run FROM generate_series(1, :count)",
            ['at' => $run->startedAtMs, 'run' => $run->id->toString(), 'count' => OnlineEntryQuota::MAX_EVENTS_PER_ENTRY],
        );
        $recorded = fn (string $type, int $clientMs, array $data = []): array => $this->scene->recorded($run, [$this->scene->body(Uuid::uuid7()->toString(), $type, $clientMs, $data)])['refused'];
        self::assertSame('too_many_events', $recorded('page.hidden', $this->scene->nowMs())[0]['reason'] ?? null);

        // Done with its photo, taken back, Done again, sent
        $tap = $this->scene->done($run, 600);
        $this->scene->event($run, 'finish.button.undone', data: ['eventId' => $tap]);
        $this->scene->done($run, 1200);
        self::assertSame([], $recorded('finish.button.continued', $this->scene->nowMs(), ['eventId' => $tap]));
        self::assertSame([], $recorded('timeup.pieces', $this->scene->nowMs(), ['pieces' => 10, 'measure' => 'left']));
        $this->scene->pass(15);
        self::assertSame(OnlineAdvanceRunStatus::Sent, $this->scene->send($run)->status);
    }

    /**
     * … while a client gone mad with Dones stops somewhere
     */
    public function testTheResultsOwnEventsHaveALimitToo(): void
    {
        $this->scene->allow();
        $run = $this->scene->running();
        self::getContainer()->get(Connection::class)->executeStatement(
            "INSERT INTO online_advance_event (id, device_id, type, client_ms, received_at_ms, payload, run_id)
             SELECT gen_uuid_v7(), 'phone', 'finish.button', :at, :at, '{}', :run FROM generate_series(1, :count)",
            ['at' => $run->startedAtMs, 'run' => $run->id->toString(), 'count' => 2 * OnlineEntryQuota::MAX_EVENTS_PER_ENTRY],
        );

        self::assertSame('too_many_events', $this->scene->recorded($run, [$this->scene->body(Uuid::uuid7()->toString(), 'finish.button', $this->scene->nowMs())])['refused'][0]['reason'] ?? null);
    }

    /**
     * A pair has one run: on the captain's row, seen by both, one result for both
     */
    public function testAPairHasOneRunAndOneResult(): void
    {
        $database = self::getContainer()->get(Connection::class);
        $team = '018d0050-0000-7000-8000-000000000901';
        $database->executeStatement("UPDATE competition_round SET category = 'duo', team_size = 2 WHERE id = :round", ['round' => AdvanceRunScene::ROUND]);
        $database->executeStatement('INSERT INTO competition_team (id, round_id, name) VALUES (:id, :round, :name)', ['id' => $team, 'round' => AdvanceRunScene::ROUND, 'name' => 'Two Corners']);
        $database->executeStatement('UPDATE competition_participant_round SET team_id = :team WHERE id IN (:first, :second)', ['team' => $team, 'first' => OnlineRoundsFixture::ENTRY_ANONYMOUS, 'second' => OnlineRoundsFixture::ENTRY_CONNECTED]);
        self::getContainer()->get(EntityManagerInterface::class)->clear();

        $this->scene->allow();
        // The prepare API's first step, as at any first contact of a pair's phone
        $this->dispatch(new ClaimOnlineTeamCaptain(AdvanceRunScene::COMPETITION, AdvanceRunScene::ROUND, OnlineRoundsFixture::PARTICIPANT_CONNECTED));
        $run = $this->scene->running(OnlineRoundsFixture::PARTICIPANT_CONNECTED);
        self::assertSame(OnlineAdvanceRefused::ONE_TRY, $this->refusal(fn () => $this->scene->prepare()), 'the partner gets no try of their own');
        $this->scene->done($run);
        $this->scene->pass(15);
        $run = $this->scene->accept($this->scene->send($run));
        $this->scene->roundRan(61);
        $this->release();

        self::assertSame(OnlineAdvanceRunStatus::Accepted, $this->fresh($run)->status);
        self::assertNotNull($this->fresh($run)->releasedAt);
        self::assertSame(1800, $database->fetchOne('SELECT result_seconds FROM competition_team WHERE id = :id', ['id' => $team]));
    }

    /**
     * "Somebody solved it in advance": one unread line for each organiser of the event, whatever the number of recordings
     */
    public function testTheOrganisersAreToldOnceWhileUnread(): void
    {
        $this->scene->allow();
        $this->scene->sent();
        $told = fn (): mixed => self::getContainer()->get(Connection::class)->fetchOne("SELECT COUNT(*) || ' of ' || COUNT(DISTINCT player_id) FROM notification WHERE type = 'AdvanceRecordingSent' AND target_competition_round_id = :round", ['round' => AdvanceRunScene::ROUND]);
        $first = $told();
        self::assertIsString($first);
        self::assertMatchesRegularExpression('/^([1-9]\d*) of \1$/', $first);

        $this->scene->sent(participantId: OnlineRoundsFixture::PARTICIPANT_CONNECTED);
        self::assertSame($first, $told());
    }

    /**
     * An account deleted before the release: its recording counts for nothing, its words, names asked with and chunks go
     */
    public function testADeletedAccountLeavesNoRecordingBehind(): void
    {
        $database = self::getContainer()->get(Connection::class);
        $this->scene->allow();
        $run = $this->scene->accept($this->scene->sent(participantId: OnlineRoundsFixture::PARTICIPANT_CONNECTED));
        $database->executeStatement(
            "INSERT INTO online_advance_request (id, status, typed_name, wait_token, created_at, round_id, player_id) VALUES (:id, 'pending', 'Robin', 'SomeWaitTokenOfTheTest', '2026-01-01 00:00:00', :round, :player)",
            ['id' => '018d0050-0000-7000-8000-000000000902', 'round' => AdvanceRunScene::ROUND, 'player' => PlayerFixture::PLAYER_REGULAR],
        );

        $this->dispatch(new DeletePlayer(PlayerFixture::PLAYER_REGULAR));
        self::getContainer()->get(EntityManagerInterface::class)->clear();

        $run = $this->fresh($run);
        self::assertSame(OnlineAdvanceRunStatus::Dropped, $run->status);
        self::assertNull($run->note);
        self::assertSame(0, $database->fetchOne("SELECT COUNT(*) FROM online_entry_media WHERE advance_run_id = :run AND kind = 'timelapse_chunk'", ['run' => $run->id->toString()]));
        self::assertSame(0, $database->fetchOne('SELECT COUNT(*) FROM online_advance_request'));
    }

    /**
     * Names typed at the private address go after a year
     */
    public function testOldRequestsArePruned(): void
    {
        $database = self::getContainer()->get(Connection::class);

        foreach ([['902', 366], ['903', 364]] as [$id, $days]) {
            $database->executeStatement(
                "INSERT INTO online_advance_request (id, status, typed_name, wait_token, created_at, round_id) VALUES (:id, 'pending', 'Robin', :token, :at, :round)",
                ['id' => '018d0050-0000-7000-8000-000000000' . $id, 'token' => 'SomeWaitTokenOfTheTes' . substr($id, 2), 'at' => $this->now()->modify(sprintf('-%d days', $days))->format('Y-m-d H:i:s'), 'round' => AdvanceRunScene::ROUND],
            );
        }

        $this->dispatch(new PruneOnlineMedia(olderThanDays: 30));

        self::assertSame(['018d0050-0000-7000-8000-000000000903'], $database->fetchFirstColumn('SELECT id FROM online_advance_request'));
    }

    // Not a constant for the analyser, which would do the sums itself
    private static function number(int $number): int
    {
        return $number;
    }

    /**
     * @return array<string, mixed>
     */
    private function state(): array
    {
        return self::getContainer()->get(AdvanceRunState::class)->of($this->onlineRound(), self::getContainer()->get(CompetitionParticipantRepository::class)->get(AdvanceRunScene::PERSON));
    }

    /**
     * @return array<string, mixed>
     */
    private function ownRun(): array
    {
        $run = $this->state()['run'];
        self::assertIsArray($run);

        /** @var array<string, mixed> $run */
        return $run;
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
