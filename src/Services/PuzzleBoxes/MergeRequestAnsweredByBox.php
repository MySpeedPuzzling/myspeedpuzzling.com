<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\PuzzleBoxes;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Entity\PuzzleMergeRequest;
use SpeedPuzzling\Web\Exceptions\ModerationItemWithTheTeam;
use SpeedPuzzling\Web\Exceptions\PuzzleMergeRequestNotFound;
use SpeedPuzzling\Web\Message\RejectPuzzleMergeRequest;
use SpeedPuzzling\Web\Query\GetCurrentPuzzleIds;
use SpeedPuzzling\Web\Repository\PuzzleMergeRequestRepository;
use SpeedPuzzling\Web\Services\ModerationEscalationGuard;
use SpeedPuzzling\Web\Value\EscalationSubject;
use SpeedPuzzling\Web\Value\MergeRequestPuzzles;
use SpeedPuzzling\Web\Value\PuzzleReportStatus;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * A report that puzzles are one puzzle is answered by "one box" / "separate boxes" when the answer is about all of them -
 * a pair left out of the box may still be the duplicate somebody reported.
 */
readonly final class MergeRequestAnsweredByBox
{
    public function __construct(
        private PuzzleMergeRequestRepository $mergeRequestRepository,
        private GetCurrentPuzzleIds $getCurrentPuzzleIds,
        private ModerationEscalationGuard $moderationEscalationGuard,
        private MessageBusInterface $messageBus,
    ) {
    }

    /**
     * @param list<string> $answeredPuzzleIds Lower case
     * @return null|PuzzleMergeRequest The one closed now. Null = it still waits (or was decided meanwhile, or is with the team)
     */
    public function close(null|string $mergeRequestId, array $answeredPuzzleIds, Player $moderator, string $reason): null|PuzzleMergeRequest
    {
        if ($mergeRequestId === null || Uuid::isValid($mergeRequestId) === false) {
            return null;
        }

        try {
            $mergeRequest = $this->mergeRequestRepository->get($mergeRequestId);
            $this->moderationEscalationGuard->assertDecidable(EscalationSubject::MergeRequest, $mergeRequestId, $moderator);
        } catch (PuzzleMergeRequestNotFound | ModerationItemWithTheTeam) {
            return null;
        }

        $reported = $mergeRequest->reportedDuplicatePuzzleIds;
        $current = MergeRequestPuzzles::resolve($reported, $this->getCurrentPuzzleIds->of($reported))->currentIds();

        if ($mergeRequest->status !== PuzzleReportStatus::Pending || $current === [] || array_diff($current, $answeredPuzzleIds) !== []) {
            return null;
        }

        $this->messageBus->dispatch(new RejectPuzzleMergeRequest($mergeRequestId, $moderator->id->toString(), $reason));

        return $mergeRequest;
    }
}
