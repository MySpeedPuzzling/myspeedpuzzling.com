<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results\EventDetail;

use SpeedPuzzling\Web\Results\RoundResultsPage;

/**
 * What the event and edition pages show of their results above the rounds (docs/features/events-page/detail-pages.md
 * "Results on the event page", EventPageResultsResolver): one round with results - the round results page's table
 * inline; two or more - the top 3 of the latest finished round. Nothing before results exist.
 */
readonly final class EventPageResults
{
    public function __construct(
        // the single round's whole results, as its round results page shows them
        public null|RoundResultsPage $inline = null,
        // the single round's timeline row (links, organiser tools) - set with $inline
        public null|TimelineRound $inlineRound = null,
        // the latest finished round's top 3 - an event with two or more rounds
        public null|RoundResultsPreview $preview = null,
    ) {
    }

    public static function none(): self
    {
        return new self();
    }
}
