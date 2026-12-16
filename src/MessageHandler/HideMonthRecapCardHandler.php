<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Message\HideMonthRecapCard;
use SpeedPuzzling\Web\Repository\MonthRecapCardRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class HideMonthRecapCardHandler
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
    public function __invoke(HideMonthRecapCard $message): void
    {
        $player = $this->playerRepository->get($message->playerId);

        $this->monthRecapCardRepository->getOrCreate($player, $message->month)->hide($this->clock->now());
    }
}
