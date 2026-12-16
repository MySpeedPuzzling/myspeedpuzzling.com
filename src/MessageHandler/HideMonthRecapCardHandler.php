<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\MonthRecapCard;
use SpeedPuzzling\Web\Exceptions\PlayerNotFound;
use SpeedPuzzling\Web\Message\HideMonthRecapCard;
use SpeedPuzzling\Web\Repository\MonthRecapCardRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * The third card hidden in a row is the last: from then on the player is left in peace, whatever they share later, until they
 * ask for the card in Statistics (ShowMonthRecapCardsAgain)
 */
#[AsMessageHandler]
readonly final class HideMonthRecapCardHandler
{
    /** Hidden this many times in a row. Cards, not calendar months: somebody who puzzles every other month is left as well */
    private const int HIDDEN_IN_A_ROW = 3;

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

        $now = $this->clock->now();
        $card = $this->monthRecapCardRepository->getOrCreate($player, $message->month);
        $card->hide($now);

        // A card just created is not in the database yet
        $answered = array_filter($this->monthRecapCardRepository->ofPlayer($player), static fn (MonthRecapCard $other): bool => $other !== $card && $other->isAnswered());
        $answered[] = $card;
        usort($answered, static fn (MonthRecapCard $a, MonthRecapCard $b): int => $b->month <=> $a->month);
        $newest = array_slice($answered, 0, self::HIDDEN_IN_A_ROW);

        if (count($newest) === self::HIDDEN_IN_A_ROW && array_all($newest, static fn (MonthRecapCard $one): bool => $one->isHidden())) {
            $card->leaveInPeace($now);
        }
    }
}
