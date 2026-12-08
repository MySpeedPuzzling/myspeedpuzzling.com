<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Puzzled;

use SpeedPuzzling\Web\Message\ComputePlayerYearRecap;
use SpeedPuzzling\Web\Message\ComputeYearRecapCommunity;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * What a "Puzzled" page calls before it reads a recap (GetYearRecap): the community snapshot first (a player's
 * personality and percentile are read against it), then the player's own year - each only while stale
 * (RecapFreshness), each in its own transaction (the messages are handled at once, not routed).
 */
readonly final class EnsureYearRecap
{
    public function __construct(
        private RecapFreshness $freshness,
        private MessageBusInterface $messageBus,
    ) {
    }

    public function ensure(string $playerId, int $year): void
    {
        $this->ensureCommunity($year);

        if ($this->freshness->isPlayerRecapStale($playerId, $year)) {
            $this->messageBus->dispatch(new ComputePlayerYearRecap($playerId, $year));
        }
    }

    public function ensureCommunity(int $year): void
    {
        if ($this->freshness->isCommunityStale($year)) {
            $this->messageBus->dispatch(new ComputeYearRecapCommunity($year));
        }
    }
}
