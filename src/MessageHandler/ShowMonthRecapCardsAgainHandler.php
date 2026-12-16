<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Message\ShowMonthRecapCardsAgain;
use SpeedPuzzling\Web\Repository\MonthRecapCardRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class ShowMonthRecapCardsAgainHandler
{
    public function __construct(
        private PlayerRepository $playerRepository,
        private MonthRecapCardRepository $monthRecapCardRepository,
    ) {
    }

    /**
     * @throws PlayerNotFound
     */
    public function __invoke(ShowMonthRecapCardsAgain $message): void
    {
        $player = $this->playerRepository->get($message->playerId);

        foreach ($this->monthRecapCardRepository->ofPlayer($player) as $card) {
            $card->showAgain();
        }
    }
}
