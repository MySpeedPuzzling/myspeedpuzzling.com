<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\OnlineGiveawayNotFound;
use SpeedPuzzling\Web\Exceptions\OnlineGiveawayRefused;
use SpeedPuzzling\Web\Message\ChooseGiveawayPrize;
use SpeedPuzzling\Web\Query\GetOnlineGiveawayPool;
use SpeedPuzzling\Web\Repository\OnlineGiveawayRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Services\OnlineGiveaways\OnlineGiveawayTurns;
use SpeedPuzzling\Web\Value\OnlineGiveawayChoice;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * A winner's prize (docs/features/online-competitions/venue-parts.md §6 "Steps" 4, "Rules"), under the event's
 * participants lock: the winner (their personal link) or a host for them chooses a prize of the giveaway that has a
 * piece left, once it is their turn (OnlineGiveawayTurns - a host too: the host skips the ones before first). A host
 * without a prize skips the winner's turn - the next ones may choose, the skipped one still can. Refused, nothing
 * written: `not_yours`, `replaced`, `already_chosen`, `not_your_turn`, `gone` (the last piece went to somebody a
 * moment earlier), `removed`, `out` (the winner was taken off the list, waitlisted or kept out of the venue since the
 * draw - hosts draw another one instead).
 */
#[AsMessageHandler]
readonly final class ChooseGiveawayPrizeHandler
{
    public function __construct(
        private OnlineGiveawayRepository $giveawayRepository,
        private PlayerRepository $playerRepository,
        private GetOnlineGiveawayPool $getOnlineGiveawayPool,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @throws OnlineGiveawayRefused
     * @throws OnlineGiveawayNotFound
     */
    public function __invoke(ChooseGiveawayPrize $message): void
    {
        $winner = $this->giveawayRepository->getWinnerOfCompetition($message->competitionId, $message->winnerId);
        $giveaway = $winner->giveaway;
        $host = $message->hostPlayerId !== null ? $this->playerRepository->get($message->hostPlayerId) : null;

        if ($host === null && ($message->participantId === null || strtolower($message->participantId) !== $winner->participant->id->toString())) {
            throw new OnlineGiveawayRefused('not_yours');
        }

        if ($giveaway->isRemoved()) {
            throw new OnlineGiveawayRefused('removed');
        }

        if ($winner->isReplaced()) {
            throw new OnlineGiveawayRefused('replaced');
        }

        if ($winner->hasChosen()) {
            throw new OnlineGiveawayRefused('already_chosen');
        }

        $now = $this->clock->now();

        // A host's skip: the next ones may choose
        if ($message->prizeId === null) {
            if ($host === null) {
                throw new OnlineGiveawayRefused('not_yours');
            }

            $winner->skip($now);

            return;
        }

        // Taken off the list, waitlisted or kept out of the venue since the draw: no prize any more - hosts draw another
        // one instead (a host may still skip the turn above)
        if ($this->getOnlineGiveawayPool->outOfGiveaways($giveaway->competition->id->toString(), [$winner->participant->id->toString()], $now) !== []) {
            throw new OnlineGiveawayRefused('out');
        }

        $winners = $this->giveawayRepository->winnersOf($giveaway);

        if (OnlineGiveawayTurns::mayChoose($winner, $winners) === false) {
            throw new OnlineGiveawayRefused('not_your_turn');
        }

        $prize = null;

        foreach ($this->giveawayRepository->prizesOf($giveaway) as $candidate) {
            if ($candidate->id->toString() === strtolower($message->prizeId)) {
                $prize = $candidate;
            }
        }

        if ($prize === null || OnlineGiveawayTurns::piecesLeft($prize, $winners) < 1) {
            throw new OnlineGiveawayRefused('gone');
        }

        $winner->choose($prize, $host !== null ? OnlineGiveawayChoice::Host : OnlineGiveawayChoice::Winner, $host, $now);
    }
}
