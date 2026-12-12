<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Message\CheckGroupForwardParity;
use SpeedPuzzling\Web\Services\PuzzleIntelligence\Group\GroupForwardParity;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class CheckGroupForwardParityHandler
{
    public function __construct(
        private GroupForwardParity $parity,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function __invoke(CheckGroupForwardParity $message): array
    {
        $now = $this->clock->now();
        $report = [];

        if ($message->parity) {
            $report['parity'] = $this->parity->parity($now, $message->days, $message->maxLineUps);
        }

        if ($message->population) {
            $report['population'] = $this->parity->population($now, $message->populationLineUps, $message->puzzlesPerLineUp);
        }

        return $report;
    }
}
