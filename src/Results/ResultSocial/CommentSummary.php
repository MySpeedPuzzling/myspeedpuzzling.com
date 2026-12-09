<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\ResultSocial;

/**
 * The comments of one result as one viewer sees them (GetResultComments::summariesFor()): the count of what the viewer
 * is shown (the thread's rules - never more than the list), and whether the result takes new comments.
 */
readonly final class CommentSummary
{
    public function __construct(
        public string $timeId,
        public int $count,
        // The thread is shown to the viewer at all (rule 1: displayable, or needs verification and an owner / admin)
        public bool $threadShown,
        // No registered owner opted out of comments
        public bool $accepts,
    ) {
    }
}
