<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * What SetUpOnlineTimingForRounds did: the rounds that have online timing now, the ones it left as they were (in use
 * already, started, or not possible), and how many people got a personal link
 */
readonly final class OnlineTimingSetUp
{
    /**
     * @param list<string> $leftAlone their names, each with its event's
     */
    public function __construct(
        public int $rounds,
        public array $leftAlone,
        public int $linksGiven,
    ) {
    }
}
