<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Tests\MessageHandler;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\SuspiciousTimeNotice;
use SpeedPuzzling\Web\Exceptions\ModerationItemNotEscalatable;
use SpeedPuzzling\Web\Exceptions\ModerationItemWithTheTeam;
use SpeedPuzzling\Web\Message\ApprovePuzzle;
use SpeedPuzzling\Web\Message\ApprovePuzzleChangeRequest;
use SpeedPuzzling\Web\Message\ApprovePuzzleMergeRequest;
use SpeedPuzzling\Web\Message\EscalateModerationItem;
use SpeedPuzzling\Web\Message\GrantModeratorRole;
use SpeedPuzzling\Web\Message\KeepSolvingTimeSuspicious;
use SpeedPuzzling\Web\Message\MarkSolvingTimeSuspicious;
use SpeedPuzzling\Web\Message\RejectPuzzleChangeRequest;
use SpeedPuzzling\Web\Message\RejectPuzzleMergeRequest;
use SpeedPuzzling\Web\Message\ReturnEscalationToModerators;
use SpeedPuzzling\Web\Message\TrustSolvingTime;
use SpeedPuzzling\Web\Query\GetModerationEscalations;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\PuzzleChangeRequestRepository;
use SpeedPuzzling\Web\Repository\PuzzleSolvingTimeRepository;
use SpeedPuzzling\Web\Repository\SuspiciousTimeCaseRepository;
use SpeedPuzzling\Web\Repository\SuspiciousTimeNoticeRepository;
use SpeedPuzzling\Web\Results\ModerationEscalationListItem;
use SpeedPuzzling\Web\Services\ModerationEscalationGuard;
use SpeedPuzzling\Web\Services\SuspiciousTimes\SuspicionFingerprint;
use SpeedPuzzling\Web\Services\SuspiciousTimes\SuspiciousTimeClassifier;
use SpeedPuzzling\Web\Tests\DataFixtures\ManufacturerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PlayerFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\PuzzleReportFixture;
use SpeedPuzzling\Web\Tests\DataFixtures\SuspiciousTimesFixture;
use SpeedPuzzling\Web\Value\BrandCodeList;
use SpeedPuzzling\Web\Value\EanList;
use SpeedPuzzling\Web\Value\EscalationSubject;
use SpeedPuzzling\Web\Value\MergeDecisionSource;
use SpeedPuzzling\Web\Value\PuzzleNames;
use SpeedPuzzling\Web\Value\PuzzleReportStatus;
use SpeedPuzzling\Web\Value\SuspiciousTimeCaseStatus;
use SpeedPuzzling\Web\Value\SuspiciousTimeResponse;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use SpeedPuzzling\Web\Value\SuspiciousTimeNoticeVia;
use SpeedPuzzling\Web\Message\ReplySuspiciousTimeIsCorrect;

/**
 * "Not sure" (docs/features/moderation-escalation.md): a moderator passes an item to the team, and from then on every
 * deciding handler refuses a moderator - an admin (or the internal API) decides it. Handing it back opens it again.
 */
final class ModerationEscalationTest extends KernelTestCase
{
    private const string MODERATOR = PlayerFixture::PLAYER_REGULAR;

    private MessageBusInterface $messageBus;
    private GetModerationEscalations $getModerationEscalations;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->messageBus = self::getContainer()->get(MessageBusInterface::class);
        $this->getModerationEscalations = self::getContainer()->get(GetModerationEscalations::class);
        $this->messageBus->dispatch(new GrantModeratorRole(self::MODERATOR));
    }

    public function testAModeratorPassesAChangeRequestToTheTeam(): void
    {
        $waitingBefore = $this->getModerationEscalations->countWaitingForTeam();

        $this->escalate(EscalationSubject::ChangeRequest, PuzzleReportFixture::CHANGE_REQUEST_PENDING, '  Same EAN, other picture  ');

        $escalation = $this->getModerationEscalations->latestOf(EscalationSubject::ChangeRequest, PuzzleReportFixture::CHANGE_REQUEST_PENDING);
        self::assertNotNull($escalation);
        self::assertTrue($escalation->isOpen());
        self::assertSame('Same EAN, other picture', $escalation->note);
        self::assertSame(self::MODERATOR, $escalation->escalatedById);
        self::assertSame($waitingBefore + 1, $this->getModerationEscalations->countWaitingForTeam());

        $waiting = $this->getModerationEscalations->waitingForTeam();
        $item = array_values(array_filter($waiting, static fn ($item): bool => $item->escalation->subjectId === PuzzleReportFixture::CHANGE_REQUEST_PENDING))[0] ?? null;
        self::assertNotNull($item);
        self::assertSame(PuzzleFixture::PUZZLE_500_01, $item->puzzleId);
        self::assertSame('Waiting for the team', $item->outcomeLabel());
    }

    public function testItIsPassedOnOnlyOnce(): void
    {
        $this->escalate(EscalationSubject::ChangeRequest, PuzzleReportFixture::CHANGE_REQUEST_PENDING);

        $this->expectRefusal(ModerationItemNotEscalatable::class, fn () => $this->escalate(EscalationSubject::ChangeRequest, PuzzleReportFixture::CHANGE_REQUEST_PENDING));
    }

    public function testAnAdminHasNobodyToPassItTo(): void
    {
        $this->expectRefusal(ModerationItemNotEscalatable::class, fn () => $this->escalate(EscalationSubject::ChangeRequest, PuzzleReportFixture::CHANGE_REQUEST_PENDING, by: PlayerFixture::PLAYER_ADMIN));
    }

    public function testADecidedItemIsNotPassedOn(): void
    {
        $this->expectRefusal(ModerationItemNotEscalatable::class, fn () => $this->escalate(EscalationSubject::ChangeRequest, PuzzleReportFixture::CHANGE_REQUEST_APPROVED));
    }

    public function testEveryDecisionOfAModeratorIsRefusedWhileItIsWithTheTeam(): void
    {
        $this->escalate(EscalationSubject::ChangeRequest, PuzzleReportFixture::CHANGE_REQUEST_PENDING);
        $this->escalate(EscalationSubject::MergeRequest, PuzzleReportFixture::MERGE_REQUEST_PENDING);
        $this->escalate(EscalationSubject::PuzzleApproval, PuzzleFixture::PUZZLE_UNAPPROVED);
        $this->escalate(EscalationSubject::TimeCase, SuspiciousTimesFixture::CASE_PENDING_FAST);

        $decisions = [
            'approve change request' => new ApprovePuzzleChangeRequest(
                changeRequestId: PuzzleReportFixture::CHANGE_REQUEST_PENDING,
                puzzleId: PuzzleFixture::PUZZLE_500_01,
                reviewerId: self::MODERATOR,
                selectedFields: ['name'],
            ),
            'reject change request' => new RejectPuzzleChangeRequest(
                changeRequestId: PuzzleReportFixture::CHANGE_REQUEST_PENDING,
                puzzleId: PuzzleFixture::PUZZLE_500_01,
                reviewerId: self::MODERATOR,
                rejectionReason: 'No',
            ),
            'approve merge request' => new ApprovePuzzleMergeRequest(
                mergeRequestId: PuzzleReportFixture::MERGE_REQUEST_PENDING,
                reviewerId: self::MODERATOR,
                survivorPuzzleId: PuzzleFixture::PUZZLE_500_01,
                mergedName: 'Merged',
                mergedEans: EanList::fromInputs([]),
                mergedBrandCodes: BrandCodeList::fromInputs([]),
                mergedPiecesCount: 500,
                mergedManufacturerId: ManufacturerFixture::MANUFACTURER_RAVENSBURGER,
                selectedImagePuzzleId: null,
            ),
            'reject merge request' => new RejectPuzzleMergeRequest(
                mergeRequestId: PuzzleReportFixture::MERGE_REQUEST_PENDING,
                reviewerId: self::MODERATOR,
                rejectionReason: 'No',
            ),
            'approve new puzzle' => new ApprovePuzzle(
                puzzleId: PuzzleFixture::PUZZLE_UNAPPROVED,
                reviewerId: self::MODERATOR,
                name: 'Puzzle 20',
                nameLanguage: null,
                alternativeNames: new PuzzleNames(),
                piecesCount: 1000,
                eans: EanList::fromInputs([]),
                brandCodes: BrandCodeList::fromInputs([]),
            ),
            'mark time' => new MarkSolvingTimeSuspicious(
                caseId: SuspiciousTimesFixture::CASE_PENDING_FAST,
                decidedById: self::MODERATOR,
                reasonCodes: [],
                note: null,
                seenFingerprint: $this->fingerprintOf(SuspiciousTimesFixture::TIME_STEADY_FAST),
            ),
            'trust time' => new TrustSolvingTime(
                SuspiciousTimesFixture::CASE_PENDING_FAST,
                self::MODERATOR,
                null,
                $this->fingerprintOf(SuspiciousTimesFixture::TIME_STEADY_FAST),
                SuspiciousTimeCaseStatus::Pending,
            ),
        ];

        foreach ($decisions as $decision) {
            // The guard's exception is an HTTP one - UnwrapHttpExceptionMiddleware hands it over as itself
            $this->expectRefusal(ModerationItemWithTheTeam::class, fn () => $this->messageBus->dispatch($decision));
        }

        $this->clearEntityManager();
        self::assertSame(PuzzleReportStatus::Pending, self::getContainer()->get(PuzzleChangeRequestRepository::class)->get(PuzzleReportFixture::CHANGE_REQUEST_PENDING)->status);
    }

    public function testAnAdminDecidesItAndItIsNoLongerWaiting(): void
    {
        $this->escalate(EscalationSubject::ChangeRequest, PuzzleReportFixture::CHANGE_REQUEST_PENDING);
        $waiting = $this->getModerationEscalations->countWaitingForTeam();

        $this->messageBus->dispatch(new RejectPuzzleChangeRequest(
            changeRequestId: PuzzleReportFixture::CHANGE_REQUEST_PENDING,
            puzzleId: PuzzleFixture::PUZZLE_500_01,
            reviewerId: PlayerFixture::PLAYER_ADMIN,
            rejectionReason: 'The box says otherwise',
        ));

        self::assertSame($waiting - 1, $this->getModerationEscalations->countWaitingForTeam());
        $answered = array_values(array_filter(
            $this->getModerationEscalations->answered(),
            static fn ($item): bool => $item->escalation->subjectId === PuzzleReportFixture::CHANGE_REQUEST_PENDING,
        ));
        self::assertCount(1, $answered);
        self::assertSame('Rejected', $answered[0]->outcomeLabel());
        self::assertSame('The box says otherwise', $answered[0]->decisionNote);
    }

    public function testTheInternalApiDecidesLikeAnAdmin(): void
    {
        $this->escalate(EscalationSubject::ChangeRequest, PuzzleReportFixture::CHANGE_REQUEST_PENDING);

        // The internal API is admin by its token, whoever its reviewer player is
        $this->messageBus->dispatch(new RejectPuzzleChangeRequest(
            changeRequestId: PuzzleReportFixture::CHANGE_REQUEST_PENDING,
            puzzleId: PuzzleFixture::PUZZLE_500_01,
            reviewerId: self::MODERATOR,
            rejectionReason: 'Decided through the internal API',
            decisionSource: MergeDecisionSource::InternalApi,
        ));

        $this->clearEntityManager();
        self::assertSame(PuzzleReportStatus::Rejected, self::getContainer()->get(PuzzleChangeRequestRepository::class)->get(PuzzleReportFixture::CHANGE_REQUEST_PENDING)->status);
    }

    public function testHandedBackTheModeratorsDecideItAgain(): void
    {
        $this->escalate(EscalationSubject::ChangeRequest, PuzzleReportFixture::CHANGE_REQUEST_PENDING);
        $escalation = $this->getModerationEscalations->latestOf(EscalationSubject::ChangeRequest, PuzzleReportFixture::CHANGE_REQUEST_PENDING);
        self::assertNotNull($escalation);

        // Only an admin hands it back
        $this->expectRefusal(\Throwable::class, fn () => $this->messageBus->dispatch(new ReturnEscalationToModerators($escalation->escalationId, self::MODERATOR, 'Mine')));

        $this->messageBus->dispatch(new ReturnEscalationToModerators($escalation->escalationId, PlayerFixture::PLAYER_ADMIN, '  The box on the brand site says 1000 - approve it.  '));

        $returned = $this->getModerationEscalations->latestOf(EscalationSubject::ChangeRequest, PuzzleReportFixture::CHANGE_REQUEST_PENDING);
        self::assertNotNull($returned);
        self::assertFalse($returned->isOpen());
        self::assertSame('The box on the brand site says 1000 - approve it.', $returned->returnNote);

        $this->messageBus->dispatch(new RejectPuzzleChangeRequest(
            changeRequestId: PuzzleReportFixture::CHANGE_REQUEST_PENDING,
            puzzleId: PuzzleFixture::PUZZLE_500_01,
            reviewerId: self::MODERATOR,
            rejectionReason: 'Decided after the hint',
        ));

        $this->clearEntityManager();
        self::assertSame(PuzzleReportStatus::Rejected, self::getContainer()->get(PuzzleChangeRequestRepository::class)->get(PuzzleReportFixture::CHANGE_REQUEST_PENDING)->status);
    }

    public function testATimeCaseRaisedAgainAfterItEndedIsNotLockedByItsEarlierEscalation(): void
    {
        $this->escalate(EscalationSubject::TimeCase, SuspiciousTimesFixture::CASE_PENDING_FAST, 'Could be real');
        $guard = self::getContainer()->get(ModerationEscalationGuard::class);
        $moderator = self::getContainer()->get(PlayerRepository::class)->get(self::MODERATOR);

        $this->expectRefusal(ModerationItemWithTheTeam::class, fn () => $guard->assertDecidable(EscalationSubject::TimeCase, SuspiciousTimesFixture::CASE_PENDING_FAST, $moderator));

        // Decided, then raised again by the scan (SuspiciousTimeCase::reopen() - a new detected_at): new work for everybody
        self::getContainer()->get(Connection::class)->executeStatement(
            "UPDATE suspicious_time_case SET status = 'pending', detected_at = detected_at + INTERVAL '1 year' WHERE id = :id",
            ['id' => SuspiciousTimesFixture::CASE_PENDING_FAST],
        );

        $guard->assertDecidable(EscalationSubject::TimeCase, SuspiciousTimesFixture::CASE_PENDING_FAST, $moderator);
        self::assertNull($this->getModerationEscalations->latestOf(EscalationSubject::TimeCase, SuspiciousTimesFixture::CASE_PENDING_FAST));
    }

    public function testAReplyPassedToTheTeamWaitsForAnAdminAndStaysOpen(): void
    {
        // A marked case nobody replied to has nothing to pass on
        $this->expectRefusal(ModerationItemNotEscalatable::class, fn () => $this->escalate(EscalationSubject::TimeCase, SuspiciousTimesFixture::CASE_MARKED));
        $this->replyThatTheTimeIsCorrect();
        $waitingBefore = $this->getModerationEscalations->countWaitingForTeam();

        $this->escalate(EscalationSubject::TimeCase, SuspiciousTimesFixture::CASE_MARKED, 'Could be real');

        $this->clearEntityManager();
        self::assertNull($this->markedNotice()->answer, 'The player is not answered by passing it on');
        self::assertSame($waitingBefore + 1, $this->getModerationEscalations->countWaitingForTeam());
        $waiting = $this->escalationItem($this->getModerationEscalations->waitingForTeam());
        self::assertTrue($waiting->isWaitingForTeam());
        self::assertSame('Could be real', $waiting->escalation->note);

        // Neither passed on twice nor decided by a moderator
        $this->expectRefusal(ModerationItemNotEscalatable::class, fn () => $this->escalate(EscalationSubject::TimeCase, SuspiciousTimesFixture::CASE_MARKED));
        $this->expectRefusal(ModerationItemWithTheTeam::class, fn () => $this->messageBus->dispatch($this->keep(self::MODERATOR, 'Mine')));
        $this->expectRefusal(ModerationItemWithTheTeam::class, fn () => $this->messageBus->dispatch($this->trustMarked(self::MODERATOR)));
        $this->clearEntityManager();
        self::assertNull($this->markedNotice()->answer);

        // The team's answer reaches the player, and the list says what came of it - not the note of the mark
        $this->messageBus->dispatch($this->keep(PlayerFixture::PLAYER_ADMIN, 'Still far beyond your other times.'));

        self::assertSame('Still far beyond your other times.', $this->markedNotice()->answerNote);
        self::assertSame($waitingBefore, $this->getModerationEscalations->countWaitingForTeam());
        $answered = $this->escalationItem($this->getModerationEscalations->answered());
        self::assertFalse($answered->isWaitingForTeam());
        self::assertSame(['Needs verification', 'Admin User', 'Still far beyond your other times.'], [$answered->outcomeLabel(), $answered->decidedByName, $answered->decisionNote]);
    }

    public function testAnEditedMarkedTimeIsPassedOnAndHandedBack(): void
    {
        $this->editTheMarkedTime('-1 hour');
        $this->escalate(EscalationSubject::TimeCase, SuspiciousTimesFixture::CASE_MARKED);
        $escalation = $this->getModerationEscalations->latestOf(EscalationSubject::TimeCase, SuspiciousTimesFixture::CASE_MARKED);
        self::assertTrue($escalation?->isOpen());

        $this->messageBus->dispatch(new ReturnEscalationToModerators($escalation->escalationId, PlayerFixture::PLAYER_ADMIN, 'Compare it with the photo.'));

        // Back on the tab for everybody, with the hint
        $returned = $this->getModerationEscalations->latestOf(EscalationSubject::TimeCase, SuspiciousTimesFixture::CASE_MARKED);
        self::assertFalse($returned?->isOpen());
        self::assertFalse($returned->settled);
        self::assertSame('Back with the moderators', $this->escalationItem($this->getModerationEscalations->answered())->outcomeLabel());

        $this->messageBus->dispatch($this->trustMarked(self::MODERATOR));
        self::assertSame(SuspiciousTimeCaseStatus::Trusted, self::getContainer()->get(SuspiciousTimeCaseRepository::class)->get(SuspiciousTimesFixture::CASE_MARKED)->status);
    }

    public function testAnEscalationFromBeforeTheReplyHoldsNobodyBack(): void
    {
        // Passed on while the case was pending, marked by the team, then the player replied: new work for everybody
        $this->replyThatTheTimeIsCorrect();
        $this->escalate(EscalationSubject::TimeCase, SuspiciousTimesFixture::CASE_MARKED);
        self::getContainer()->get(Connection::class)->executeStatement(
            "UPDATE moderation_escalation SET escalated_at = escalated_at - INTERVAL '1 hour' WHERE subject_id = :id",
            ['id' => SuspiciousTimesFixture::CASE_MARKED],
        );
        $this->clearEntityManager();

        $earlier = $this->getModerationEscalations->latestOf(EscalationSubject::TimeCase, SuspiciousTimesFixture::CASE_MARKED);
        self::assertTrue($earlier?->settled);
        self::assertFalse($earlier->isOpen());
        self::assertFalse($this->escalationItem($this->getModerationEscalations->answered())->isWaitingForTeam());

        $this->messageBus->dispatch($this->keep(self::MODERATOR, 'Still far off.'));
        self::assertSame('Still far off.', $this->markedNotice()->answerNote);
    }

    public function testTheTeamKeepsTheCaseWhenThePlayerRepliesAgain(): void
    {
        $this->replyThatTheTimeIsCorrect();
        $this->escalate(EscalationSubject::TimeCase, SuspiciousTimesFixture::CASE_MARKED);

        // Once per mark: a second "The time is correct" changes nothing
        $this->messageBus->dispatch(new ReplySuspiciousTimeIsCorrect(SuspiciousTimesFixture::CASE_MARKED, SuspiciousTimesFixture::PLAYER_MARKED, 'Did you read it?'));
        self::assertSame('It is right.', $this->markedNotice()->responseText);

        // Somebody else of the result replies later, and the entry changes outside the edit form
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $later = self::getContainer()->get(ClockInterface::class)->now()->modify('+1 hour');
        $first = $this->markedNotice();
        $second = new SuspiciousTimeNotice(Uuid::uuid7(), $first->case, self::getContainer()->get(PlayerRepository::class)->get(SuspiciousTimesFixture::PLAYER_PARTNER), $first->markedAt, $later, SuspiciousTimeNoticeVia::Run);
        $second->respond(SuspiciousTimeResponse::SaysCorrect, 'I was there.', $later);
        $entityManager->persist($second);
        $this->editTheMarkedTime('+1 hour');

        self::assertTrue($this->getModerationEscalations->latestOf(EscalationSubject::TimeCase, SuspiciousTimesFixture::CASE_MARKED)?->isOpen());
        self::assertTrue($this->escalationItem($this->getModerationEscalations->waitingForTeam())->isWaitingForTeam());
        $this->expectRefusal(ModerationItemWithTheTeam::class, fn () => $this->messageBus->dispatch($this->trustMarked(self::MODERATOR)));
    }

    public function testAnotherEntryAfterThePassedOnOneIsNewWork(): void
    {
        $this->editTheMarkedTime('-1 hour');
        $this->escalate(EscalationSubject::TimeCase, SuspiciousTimesFixture::CASE_MARKED);
        $this->editTheMarkedTime('+1 hour');

        self::assertFalse($this->getModerationEscalations->latestOf(EscalationSubject::TimeCase, SuspiciousTimesFixture::CASE_MARKED)?->isOpen());
        self::assertSame('Raised again since - new work', $this->escalationItem($this->getModerationEscalations->answered())->outcomeLabel());

        $this->messageBus->dispatch($this->trustMarked(self::MODERATOR));
        self::assertSame(SuspiciousTimeCaseStatus::Trusted, self::getContainer()->get(SuspiciousTimeCaseRepository::class)->get(SuspiciousTimesFixture::CASE_MARKED)->status);
    }

    private function replyThatTheTimeIsCorrect(): void
    {
        $this->markedNotice()->respond(SuspiciousTimeResponse::SaysCorrect, 'It is right.', self::getContainer()->get(ClockInterface::class)->now());
        self::getContainer()->get(EntityManagerInterface::class)->flush();
    }

    private function editTheMarkedTime(string $when): void
    {
        $case = self::getContainer()->get(SuspiciousTimeCaseRepository::class)->get(SuspiciousTimesFixture::CASE_MARKED);
        $case->playerEdited(null, SuspicionFingerprint::ofTime($case->time), SuspiciousTimeClassifier::VERSION, self::getContainer()->get(ClockInterface::class)->now()->modify($when));
        self::getContainer()->get(EntityManagerInterface::class)->flush();
    }

    private function markedNotice(): SuspiciousTimeNotice
    {
        return self::getContainer()->get(SuspiciousTimeNoticeRepository::class)->get(SuspiciousTimesFixture::NOTICE_MARKED);
    }

    private function keep(string $by, string $note): KeepSolvingTimeSuspicious
    {
        return new KeepSolvingTimeSuspicious(SuspiciousTimesFixture::CASE_MARKED, $by, $note, $this->fingerprintOf(SuspiciousTimesFixture::TIME_MARKED));
    }

    private function trustMarked(string $by): TrustSolvingTime
    {
        return new TrustSolvingTime(SuspiciousTimesFixture::CASE_MARKED, $by, null, $this->fingerprintOf(SuspiciousTimesFixture::TIME_MARKED), SuspiciousTimeCaseStatus::Marked);
    }

    /**
     * @param list<ModerationEscalationListItem> $items
     */
    private function escalationItem(array $items): ModerationEscalationListItem
    {
        foreach ($items as $item) {
            if ($item->escalation->subjectId === SuspiciousTimesFixture::CASE_MARKED) {
                return $item;
            }
        }

        self::fail('The marked case is not on the list');
    }

    private function escalate(EscalationSubject $subject, string $subjectId, null|string $note = null, string $by = self::MODERATOR): void
    {
        $this->messageBus->dispatch(new EscalateModerationItem(
            escalationId: Uuid::uuid7()->toString(),
            subject: $subject,
            subjectId: $subjectId,
            moderatorId: $by,
            note: $note,
        ));
    }

    /**
     * @param class-string<\Throwable> $expected
     */
    private function expectRefusal(string $expected, callable $action): void
    {
        try {
            $action();
        } catch (HandlerFailedException $exception) {
            self::assertInstanceOf($expected, $exception->getPrevious());

            return;
        } catch (\Throwable $exception) {
            self::assertInstanceOf($expected, $exception);

            return;
        }

        self::fail('Expected ' . $expected);
    }

    private function fingerprintOf(string $timeId): string
    {
        return SuspicionFingerprint::ofTime(self::getContainer()->get(PuzzleSolvingTimeRepository::class)->get($timeId));
    }

    private function clearEntityManager(): void
    {
        self::getContainer()->get(EntityManagerInterface::class)->clear();
    }
}
