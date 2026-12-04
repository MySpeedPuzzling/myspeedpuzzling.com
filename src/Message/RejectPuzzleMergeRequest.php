<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

use SpeedPuzzling\Web\Services\MessengerMiddleware\SerializedByLock;
use SpeedPuzzling\Web\Value\MergeDecisionSource;

/**
 * Locked on the merge request (the key ApprovePuzzleMergeRequest holds too) - a rejection never overlaps its approval.
 */
readonly final class RejectPuzzleMergeRequest implements SerializedByLock
{
    public function __construct(
        public string $mergeRequestId,
        public string $reviewerId,
        public string $rejectionReason,
        public MergeDecisionSource $decisionSource = MergeDecisionSource::AdminUi,
    ) {
    }

    public function lockKey(): string
    {
        return ApprovePuzzleMergeRequest::requestLockKey($this->mergeRequestId);
    }
}
