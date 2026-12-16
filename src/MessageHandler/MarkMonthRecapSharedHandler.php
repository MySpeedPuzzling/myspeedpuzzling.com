<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Message\MarkMonthRecapShared;
use SpeedPuzzling\Web\Repository\MonthRecapCardRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class MarkMonthRecapSharedHandler
{
    public function __construct(
        private PlayerRepository $playerRepository,
        private MonthRecapCardRepository $monthRecapCardRepository,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws PlayerNotFound
     */
    public function __invoke(MarkMonthRecapShared $message): void
    {
        $player = $this->playerRepository->get($message->playerId);

        $this->monthRecapCardRepository->getOrCreate($player, $message->month)->share($this->clock->now());
    }
}
