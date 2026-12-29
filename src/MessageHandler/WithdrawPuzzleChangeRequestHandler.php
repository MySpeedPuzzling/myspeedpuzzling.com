<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use League\Flysystem\Filesystem;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\PuzzleChangeRequestAlreadyReviewed;
use SpeedPuzzling\Web\Exceptions\PuzzleChangeRequestNotFound;
use SpeedPuzzling\Web\Message\WithdrawPuzzleChangeRequest;
use SpeedPuzzling\Web\Repository\PuzzleChangeRequestRepository;
use SpeedPuzzling\Web\Services\ChangeRequestCreatedBrandSettler;
use SpeedPuzzling\Web\Services\PuzzleModerationDecisionRecorder;
use SpeedPuzzling\Web\Value\MergeDecisionSource;
use SpeedPuzzling\Web\Value\PuzzleModerationAction;
use SpeedPuzzling\Web\Value\PuzzleReportOutdatedReason;
use SpeedPuzzling\Web\Value\PuzzleReportStatus;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Also one a moderator passed to the team ("Not sure"): there is nothing left to be unsure about, and an escalation of an
 * item that no longer waits is over by itself (ModerationEscalationGuard).
 */
#[AsMessageHandler]
readonly final class WithdrawPuzzleChangeRequestHandler
{
    public function __construct(
        private PuzzleChangeRequestRepository $puzzleChangeRequestRepository,
        private ClockInterface $clock,
        private Filesystem $filesystem,
        private PuzzleModerationDecisionRecorder $puzzleModerationDecisionRecorder,
        private ChangeRequestCreatedBrandSettler $changeRequestCreatedBrandSettler,
    ) {
    }

    /**
     * @throws PuzzleChangeRequestNotFound
     * @throws PuzzleChangeRequestAlreadyReviewed
     */
    public function __invoke(WithdrawPuzzleChangeRequest $message): void
    {
        $changeRequest = $this->puzzleChangeRequestRepository->get($message->changeRequestId);

        // Only their own, and never one the internal API filed in their name. The message was locked on this puzzle -
        // another one would not keep concurrent decisions apart
        if (
            $changeRequest->puzzle->id->toString() !== strtolower($message->puzzleId)
            || $changeRequest->reporter->id->toString() !== strtolower($message->playerId)
            || $changeRequest->isFromPlayer() === false
        ) {
            throw new PuzzleChangeRequestNotFound();
        }

        if ($changeRequest->status !== PuzzleReportStatus::Pending) {
            throw new PuzzleChangeRequestAlreadyReviewed();
        }

        $changeRequest->withdraw($this->clock->now());

        $this->puzzleModerationDecisionRecorder->recordAutomatic(
            action: PuzzleModerationAction::ChangeRequestOutdated,
            puzzleId: $changeRequest->puzzle->id,
            puzzleName: $changeRequest->puzzle->name,
            changeRequestId: $changeRequest->id,
            details: ['reason' => PuzzleReportOutdatedReason::Withdrawn->value],
        );

        // A brand the suggestion created is deleted when nothing else uses it
        $this->changeRequestCreatedBrandSettler->settle($changeRequest, null, $changeRequest->reporter, MergeDecisionSource::Automatic);

        if ($changeRequest->proposedImage !== null && $this->filesystem->fileExists($changeRequest->proposedImage)) {
            $this->filesystem->delete($changeRequest->proposedImage);
        }
    }
}
