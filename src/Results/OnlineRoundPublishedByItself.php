<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * What PublishOnlineRoundWhenDoneHandler did when it published a round (venue-parts.md §2 "Publishing") - the organisers'
 * and participants' open pages hear of it after the commit (OnlineRoundPublishedLiveUpdates), as after a host's click
 * (PublishRoundResultsController).
 */
readonly final class OnlineRoundPublishedByItself
{
    public function __construct(
        public string $roundId,
        // The first publish of an unboxed round let its pictures out - the reveal push follows
        public bool $picturesCameOut,
        /** @var list<string> the entries solved in advance whose results came in with the publishing (venue-parts.md §7) */
        public array $releasedEntryRefs = [],
    ) {
    }
}
