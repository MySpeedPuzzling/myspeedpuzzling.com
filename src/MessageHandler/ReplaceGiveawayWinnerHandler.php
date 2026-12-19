<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\OnlineGiveawayWinner;
use SpeedPuzzling\Web\Exceptions\OnlineGiveawayNotFound;
use SpeedPuzzling\Web\Exceptions\OnlineGiveawayRefused;
use SpeedPuzzling\Web\Message\ReplaceGiveawayWinner;
use SpeedPuzzling\Web\Repository\OnlineGiveawayRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Services\OnlineGiveaways\OnlineGiveawayDrawing;
use SpeedPuzzling\Web\Value\OnlineGiveawayChoice;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * "Draw another one instead" (docs/features/online-competitions/venue-parts.md §6 "Steps" 3): the winner stays in the
 * history, marked replaced (a prize they chose goes back); one new winner is drawn like any other - a draw of its own,
 * with its pool (which leaves out everybody drawn in this giveaway, the replaced one too) - and takes their turn. With
 * one prize the new winner gets it with the draw. Nobody left = refused, nothing written. Answers the new winner's id.
 */
#[AsMessageHandler]
readonly final class ReplaceGiveawayWinnerHandler
{
    public function __construct(
        private OnlineGiveawayRepository $giveawayRepository,
        private OnlineGiveawayDrawing $drawing,
        private PlayerRepository $playerRepository,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws OnlineGiveawayRefused
     * @throws OnlineGiveawayNotFound
     */
    public function __invoke(ReplaceGiveawayWinner $message): string
    {
        $replaced = $this->giveawayRepository->getWinnerOfCompetition($message->competitionId, $message->winnerId);
        $giveaway = $replaced->giveaway;

        if ($giveaway->isRemoved()) {
            throw new OnlineGiveawayRefused('removed');
        }

        if ($replaced->isReplaced()) {
            throw new OnlineGiveawayRefused('replaced');
        }

        $now = $this->clock->now();
        $winners = $this->giveawayRepository->winnersOf($giveaway);
        $pool = $this->drawing->pool($giveaway, $winners, $now);

        if ($pool === []) {
            throw new OnlineGiveawayRefused('nobody_left');
        }

        $host = $this->playerRepository->get($message->hostPlayerId);
        $replaced->replace($host, $now);
        $drawOrder = max(0, ...array_map(static fn (OnlineGiveawayWinner $winner): int => $winner->drawOrder, $winners)) + 1;
        $winner = $this->drawing->drawOne($giveaway, $pool, $drawOrder, $replaced->turn, $host, $now, $replaced);
        $prizes = $this->giveawayRepository->prizesOf($giveaway);

        if (count($prizes) === 1) {
            $winner->choose($prizes[0], OnlineGiveawayChoice::Draw, null, $now);
        }

        return $winner->id->toString();
    }
}
