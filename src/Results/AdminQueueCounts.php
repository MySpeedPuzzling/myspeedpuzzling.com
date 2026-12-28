<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

/**
 * The backlog of every review queue, shown as badges in the key menu (GetAdminQueueCounts). The admin-only queues are
 * null for a moderator - not counted at all, the moderator does not see their links.
 */
readonly final class AdminQueueCounts
{
    public function __construct(
        public int $changeRequests,
        public int $mergeRequests,
        public int $puzzleApprovals,
        // "Is this one box?" (docs/features/multi-box/README.md)
        public int $puzzleBoxes,
        public int $timeVerification,
        public null|int $competitionApprovals,
        public null|int $oauth2Requests,
        public null|int $duplicatePuzzleSignals,
        // What moderators passed to the team ("Not sure") and still waits for an admin - admins only
        public null|int $escalations = null,
        // Claims and requests of artist pages waiting for an admin (docs/features/artists/README.md "P6") - admins only
        public null|int $artistClaims = null,
    ) {
    }

    /**
     * Everything that waits for this viewer: the sum of the numbers their list of queues shows (_admin_menu_items.html.twig)
     */
    public function waitingFor(bool $reviewsTimes): int
    {
        return $this->changeRequests
            + $this->mergeRequests
            + $this->puzzleApprovals
            + $this->puzzleBoxes
            + ($reviewsTimes ? $this->timeVerification : 0)
            + ($this->competitionApprovals ?? 0)
            + ($this->oauth2Requests ?? 0)
            + ($this->duplicatePuzzleSignals ?? 0)
            + ($this->escalations ?? 0)
            + ($this->artistClaims ?? 0);
    }
}
