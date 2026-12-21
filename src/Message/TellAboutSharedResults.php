<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * The player put others on many of their results at once (ChangeWhoSolvedResults): each registered one is told once,
 * whatever the number of results. `$timeId` is one of the results - its pair/team is what they are told about.
 */
readonly final class TellAboutSharedResults
{
    public function __construct(
        public string $playerId,
        public string $timeId,
    ) {
    }
}
