<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * "Not now" on a question card in Home (docs/features/home-feed/phase-5-puzzle-qa.md "The feed card"): the viewer's ask
 * row gets its dismissed_at - the card goes, the question stays answerable.
 */
readonly final class DismissQuestionForYou
{
    public function __construct(
        public string $questionId,
        public string $playerId,
    ) {
    }
}
