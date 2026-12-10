<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\ResultSocial;

use SpeedPuzzling\Web\Query\GetReactableResult;
use SpeedPuzzling\Web\Query\GetResultComments;
use SpeedPuzzling\Web\Results\ResultSocial\CommentSummary;
use SpeedPuzzling\Web\Results\ResultSocial\CommentThread;
use SpeedPuzzling\Web\Results\ResultSocial\ReactableResult;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;

/**
 * What the thread block needs for one result and the signed-in viewer (docs/features/home-feed/phase-4-comments.md "The
 * thread on the result detail"): the gate, the summary and the thread window - shared by the result detail, the thread
 * page and every POST's answer, so the block reads the same wherever it is rendered.
 */
readonly final class ResultCommentsPage
{
    public function __construct(
        private GetReactableResult $getReactableResult,
        private GetResultComments $getResultComments,
        private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
    ) {
    }

    /**
     * Null when the viewer may not open the result or its thread is not shown to them
     *
     * @return null|array{result: ReactableResult, summary: CommentSummary, thread: null|CommentThread, can_write: bool, is_owner: bool}
     */
    public function forResult(string $timeId, null|string $focusCommentId = null): null|array
    {
        $viewer = $this->retrieveLoggedUserProfile->getProfile();
        $result = $this->getReactableResult->forViewer([$timeId], $viewer?->playerId)[strtolower($timeId)] ?? null;

        if ($result === null || $result->threadShownTo($viewer?->playerId, $viewer->isAdmin ?? false) === false) {
            return null;
        }

        $summary = $this->getResultComments->summariesFor([$result->timeId], $viewer?->playerId, $viewer->isAdmin ?? false)[$result->timeId] ?? null;

        if ($summary === null) {
            return null;
        }

        return [
            'result' => $result,
            'summary' => $summary,
            // Guests get the count and the sign-in line only - never a comment's text or an author (D-guests)
            'thread' => $viewer !== null ? $this->getResultComments->thread($result->timeId, $viewer->playerId, focusId: $focusCommentId) : null,
            'can_write' => $viewer !== null && $result->canBeCommentedOnBy($viewer->playerId),
            'is_owner' => $result->isOwnedBy($viewer?->playerId),
        ];
    }
}
