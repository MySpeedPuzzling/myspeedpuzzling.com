<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Results;

use DateTimeImmutable;

/**
 * The community's last 24 hours (GetCommunityPulse) - the apps' home-screen widget, docs/features/mobile-apps/widget.md
 */
readonly final class CommunityPulse
{
    /**
     * @param list<CommunityPulseSolve> $latest newest first
     */
    public function __construct(
        public int $solved,
        public int $puzzlers,
        public int $pieces,
        public null|CommunityPulseSolve $fastest,
        public array $latest,
        // The highlight when no fastest solve is plausible
        public null|CommunityPulsePuzzle $mostSolved,
        public DateTimeImmutable $computedAt,
    ) {
    }
}
