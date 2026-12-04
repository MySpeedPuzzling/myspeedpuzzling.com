<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Exceptions\ModerationItemWithTheTeam;
use SpeedPuzzling\Web\Value\EscalationSubject;
use SpeedPuzzling\Web\Services\ModerationEscalationGuard;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Notification;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Exceptions\PuzzleMergeRequestAlreadyReviewed;
use SpeedPuzzling\Web\Exceptions\PuzzleMergeRequestNotFound;
use SpeedPuzzling\Web\Message\RejectPuzzleMergeRequest;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Repository\PuzzleMergeRequestRepository;
use SpeedPuzzling\Web\Value\NotificationType;
use SpeedPuzzling\Web\Services\PuzzleModerationDecisionRecorder;
use SpeedPuzzling\Web\Value\PuzzleModerationAction;
use SpeedPuzzling\Web\Value\PuzzleReportStatus;
use SpeedPuzzling\Web\Message\RecalculateKarma;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

#[AsMessageHandler]
readonly final class RejectPuzzleMergeRequestHandler
{
    public function __construct(
        private PuzzleMergeRequestRepository $puzzleMergeRequestRepository,
        private ModerationEscalationGuard $moderationEscalationGuard,
        private PlayerRepository $playerRepository,
        private EntityManagerInterface $entityManager,
        private ClockInterface $clock,
        private PuzzleModerationDecisionRecorder $puzzleModerationDecisionRecorder,
        private MessageBusInterface $messageBus,
    ) {
    }

    /**
     * @throws PuzzleMergeRequestNotFound
     * @throws PuzzleMergeRequestAlreadyReviewed
     * @throws PlayerNotFound
     * @throws ModerationItemWithTheTeam
     */
    public function __invoke(RejectPuzzleMergeRequest $message): void
    {
        $mergeRequest = $this->puzzleMergeRequestRepository->get($message->mergeRequestId);

        // Decided by somebody else first (or closed as already done) - a late rejection must not overwrite it
        if ($mergeRequest->status !== PuzzleReportStatus::Pending) {
            throw new PuzzleMergeRequestAlreadyReviewed();
        }

        $reviewer = $this->playerRepository->get($message->reviewerId);
        // Passed to the team by a moderator ("Not sure") - only an admin decides it now
        $this->moderationEscalationGuard->assertDecidable(EscalationSubject::MergeRequest, $message->mergeRequestId, $reviewer, $message->decisionSource);

        $mergeRequest->reject($reviewer, $this->clock->now(), $message->rejectionReason);

        $this->puzzleModerationDecisionRecorder->record(
            action: PuzzleModerationAction::MergeRequestRejected,
            decidedBy: $reviewer,
            source: $message->decisionSource,
            puzzleId: $mergeRequest->sourcePuzzle?->id,
            puzzleName: $mergeRequest->sourcePuzzle?->name,
            mergeRequestId: $mergeRequest->id,
            note: $message->rejectionReason,
            details: ['reportedDuplicatePuzzleIds' => $mergeRequest->reportedDuplicatePuzzleIds],
        );

        // Create notification for reporter (if reporter still exists)
        if ($mergeRequest->reporter !== null) {
            $notification = new Notification(
                id: Uuid::uuid7(),
                player: $mergeRequest->reporter,
                type: NotificationType::PuzzleMergeRequestRejected,
                notifiedAt: $this->clock->now(),
                targetMergeRequest: $mergeRequest,
            );
            $this->entityManager->persist($notification);
        }

        // Karma (docs/features/karma.md): the moderator's decision counts, the declined report takes nothing away
        $this->messageBus->dispatch(RecalculateKarma::forPlayers($mergeRequest->reporter, $reviewer));
    }
}
