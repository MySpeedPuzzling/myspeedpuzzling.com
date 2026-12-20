<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * A ranking was counted again in the background and it is committed (sent with DispatchAfterCurrentBusStamp): open pages
 * fetch it anew.
 */
readonly final class AnnounceRankingChange
{
    public function __construct(
        public string $leagueId,
    ) {
    }
}
