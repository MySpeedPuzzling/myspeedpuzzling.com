<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\OnlineGiveawayNotFound;
use SpeedPuzzling\Web\Message\RemoveOnlineGiveaway;
use SpeedPuzzling\Web\Repository\OnlineGiveawayRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * "Remove" (docs/features/online-competitions/venue-parts.md §6): a giveaway that never drew is deleted with its
 * prizes; one that drew is only taken off every page (`removedAt`) - its draws stay the hosts' history, so removing it
 * and drawing in a new one is never unseen.
 */
#[AsMessageHandler]
readonly final class RemoveOnlineGiveawayHandler
{
    public function __construct(
        private OnlineGiveawayRepository $giveawayRepository,
        private PlayerRepository $playerRepository,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws OnlineGiveawayNotFound
     */
    public function __invoke(RemoveOnlineGiveaway $message): void
    {
        $giveaway = $this->giveawayRepository->getOfCompetition($message->competitionId, $message->giveawayId);

        if ($this->giveawayRepository->winnersOf($giveaway) === []) {
            $this->giveawayRepository->delete($giveaway);

            return;
        }

        $giveaway->remove($this->playerRepository->get($message->hostPlayerId), $this->clock->now());
    }
}
