<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * Accepted unofficial results past their 90 days (PruneUnofficialResults, venue-parts.md §5 "Retention"): they stay like
 * official results, with only what the public results show - the note, the photo (after the commit) and the sending
 * browser's key go
 */
readonly final class KeepUnofficialResultsLikeOfficialOnes
{
    /**
     * @param list<string> $resultIds
     */
    public function __construct(
        public array $resultIds,
    ) {
    }
}
