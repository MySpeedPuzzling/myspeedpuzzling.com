<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Message;

/**
 * The round's end plus 3 minutes (OnlineRoundEndSafetyNet::plan()): a PlanOnlineTimelapseRender for every entry of the
 * round with chunks of the run and no video yet - also those who never tapped Done (venue.md §5). On `async`.
 */
readonly final class PlanOnlineTimelapsesOfRound
{
    public function __construct(
        public string $roundId,
        public int $runStartedAtMs,
    ) {
    }
}
