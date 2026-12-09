<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * Work out the stored `weight` of Home's feed finish rows again from their facts (`myspeedpuzzling:feed:reweigh`), after
 * FeedWeight's rules changed - docs/features/home-feed/ranking.md. Not routed: the command prints what changed.
 */
readonly final class ReweighFeedEvents
{
    public function __construct(
        // How far back, in UTC days (the log keeps 90)
        public int $days = 90,
    ) {
    }
}
