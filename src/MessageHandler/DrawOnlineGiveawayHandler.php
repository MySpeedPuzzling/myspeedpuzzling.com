<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\OnlineGiveawayPrize;
use SpeedPuzzling\Web\Entity\OnlineGiveawayWinner;
use SpeedPuzzling\Web\Exceptions\OnlineGiveawayNotFound;
use SpeedPuzzling\Web\Exceptions\OnlineGiveawayRefused;
use SpeedPuzzling\Web\Message\DrawOnlineGiveaway;
use SpeedPuzzling\Web\Repository\OnlineGiveawayRepository;
use SpeedPuzzling\Web\Repository\PlayerRepository;
use SpeedPuzzling\Web\Services\OnlineGiveaways\OnlineGiveawayDrawing;
use SpeedPuzzling\Web\Services\OnlineGiveaways\OnlineGiveawayTurns;
use SpeedPuzzling\Web\Value\OnlineGiveawayChoice;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * "Draw" (docs/features/online-competitions/venue-parts.md §6 "Steps" 3-4): `count` more winners, one after another
 * from the pool as it is now (OnlineGiveawayDrawing - each draw stores the pool it was made from, without the winners
 * drawn before it). Refused before anything is written when the pool is empty or smaller than `count`, or when there
 * are fewer pieces left than winners. A giveaway with one prize gives it to every winner with the draw (`choice`
 * draw); several = winners choose in the order of the draw. Answers the new winners' ids.
 */
#[AsMessageHandler]
readonly final class DrawOnlineGiveawayHandler
{
    public function __construct(
        private OnlineGiveawayRepository $giveawayRepository,
        private OnlineGiveawayDrawing $drawing,
        private PlayerRepository $playerRepository,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return list<string>
     * @throws OnlineGiveawayRefused
     * @throws OnlineGiveawayNotFound
     */
    public function __invoke(DrawOnlineGiveaway $message): array
    {
        $giveaway = $this->giveawayRepository->getOfCompetition($message->competitionId, $message->giveawayId);

        if ($giveaway->isRemoved()) {
            throw new OnlineGiveawayRefused('removed');
        }

        if ($message->count < 1 || $message->count > DrawOnlineGiveaway::MAX_COUNT) {
            throw new OnlineGiveawayRefused('invalid_count');
        }

        $now = $this->clock->now();
        $prizes = $this->giveawayRepository->prizesOf($giveaway);
        $winners = $this->giveawayRepository->winnersOf($giveaway);
        $piecesLeft = array_sum(array_map(static fn (OnlineGiveawayPrize $prize): int => $prize->pieces, $prizes))
            - count(OnlineGiveawayTurns::active($winners));

        if ($piecesLeft < $message->count) {
            throw new OnlineGiveawayRefused('too_few_pieces');
        }

        $pool = $this->drawing->pool($giveaway, $winners, $now);

        if ($pool === []) {
            throw new OnlineGiveawayRefused('nobody_left');
        }

        if (count($pool) < $message->count) {
            throw new OnlineGiveawayRefused('too_few_people');
        }

        $host = $this->playerRepository->get($message->hostPlayerId);
        $drawOrder = max([0, ...array_map(static fn (OnlineGiveawayWinner $winner): int => $winner->drawOrder, $winners)]);
        $turn = max([0, ...array_map(static fn (OnlineGiveawayWinner $winner): int => $winner->turn, $winners)]);
        $onlyPrize = count($prizes) === 1 ? $prizes[0] : null;
        $drawn = [];

        for ($i = 0; $i < $message->count; $i++) {
            if ($pool === []) {
                break;
            }

            $winner = $this->drawing->drawOne($giveaway, $pool, ++$drawOrder, ++$turn, $host, $now);
            $pool = array_values(array_filter($pool, static fn (string $id): bool => $id !== $winner->participant->id->toString()));

            if ($onlyPrize !== null) {
                $winner->choose($onlyPrize, OnlineGiveawayChoice::Draw, null, $now);
            }

            $drawn[] = $winner->id->toString();
        }

        return $drawn;
    }
}
