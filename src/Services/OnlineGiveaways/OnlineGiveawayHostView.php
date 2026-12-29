<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OnlineGiveaways;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\Competition;
use SpeedPuzzling\Web\Entity\OnlineGiveaway;
use SpeedPuzzling\Web\Entity\OnlineGiveawayPrize;
use SpeedPuzzling\Web\Entity\OnlineGiveawayWinner;
use SpeedPuzzling\Web\Entity\OnlineRound;
use SpeedPuzzling\Web\Query\GetOnlineGiveawayPool;
use SpeedPuzzling\Web\Repository\OnlineGiveawayRepository;
use SpeedPuzzling\Web\Repository\OnlineRoundRepository;
use SpeedPuzzling\Web\Results\OnlineGiveawayPoolPerson;

/**
 * What the hosts' giveaways page shows (docs/features/online-competitions/venue-parts.md §6 "Steps" 2-5): every giveaway
 * of the event (removed ones last, as history), its prizes with the pieces left, every draw in order (winner, prize,
 * chosen when and by whom, replaced, the draw's pool size and time; the organiser's name and e-mail of the row - the
 * hosts' own list) with whether it is the winner's turn, and how many people it would draw from now - the same rule as
 * the draw (OnlineGiveawayPoolRule, OnlineGiveawayTurns). Hosts see every name: no block, no privacy mask here.
 */
final readonly class OnlineGiveawayHostView
{
    public function __construct(
        private OnlineGiveawayRepository $giveawayRepository,
        private GetOnlineGiveawayPool $getOnlineGiveawayPool,
        private OnlineGiveawayDrawing $drawing,
        private OnlineRoundRepository $onlineRoundRepository,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return array{
     *     giveaways: list<array{giveaway: OnlineGiveaway, prizes: list<array{prize: OnlineGiveawayPrize, left: int}>, winners: list<array{winner: OnlineGiveawayWinner, mayChoose: bool, waitingFor: int, out: bool}>, poolCount: int, offlineLeftOut: int, piecesLeft: int}>,
     *     people: list<OnlineGiveawayPoolPerson>,
     *     counts: array<string, int>,
     *     countsWithOffline: array<string, int>,
     *     offlineAsked: bool,
     * }
     */
    public function of(Competition $competition): array
    {
        $competitionId = $competition->id->toString();
        $people = $this->getOnlineGiveawayPool->ofCompetition($competitionId, $this->clock->now());
        $all = $this->giveawayRepository->ofCompetition($competitionId);
        usort($all, static fn (OnlineGiveaway $a, OnlineGiveaway $b): int => [$a->isRemoved(), $a->createdAt] <=> [$b->isRemoved(), $b->createdAt]);
        $giveaways = [];
        $winnersOf = [];

        foreach ($all as $giveaway) {
            $winnersOf[$giveaway->id->toString()] = $this->giveawayRepository->winnersOf($giveaway);
        }

        // Winners who are out of the giveaways now (taken off the list, waitlisted, kept out of the venue) - one statement
        $out = $this->getOnlineGiveawayPool->outOfGiveaways($competitionId, array_values(array_unique(array_merge(...array_map(
            static fn (array $winners): array => array_map(static fn (OnlineGiveawayWinner $winner): string => $winner->participant->id->toString(), $winners),
            array_values($winnersOf),
        )))), $this->clock->now());

        foreach ($all as $giveaway) {
            $winners = $winnersOf[$giveaway->id->toString()];
            $prizes = array_map(static fn (OnlineGiveawayPrize $prize): array => [
                'prize' => $prize,
                'left' => OnlineGiveawayTurns::piecesLeft($prize, $winners),
            ], $this->giveawayRepository->prizesOf($giveaway));

            $giveaways[] = [
                'giveaway' => $giveaway,
                'prizes' => $prizes,
                'winners' => array_map(static fn (OnlineGiveawayWinner $winner): array => [
                    'winner' => $winner,
                    'mayChoose' => OnlineGiveawayTurns::mayChoose($winner, $winners),
                    'waitingFor' => OnlineGiveawayTurns::waitingFor($winner, $winners),
                    'out' => isset($out[$winner->participant->id->toString()]),
                ], $winners),
                'poolCount' => count($this->drawing->poolOf($people, $giveaway, $winners)),
                'offlineLeftOut' => $this->drawing->offlineLeftOut($people, $giveaway, $winners),
                'piecesLeft' => array_sum(array_map(static fn (array $prize): int => $prize['left'], $prizes)),
            ];
        }

        return [
            'giveaways' => $giveaways,
            'people' => $people,
            'counts' => OnlineGiveawayPoolRule::counts($people),
            'countsWithOffline' => OnlineGiveawayPoolRule::counts($people, includeOffline: true),
            // The question makes sense only in an event with a round that could be solved offline
            'offlineAsked' => array_any($this->onlineRoundRepository->ofCompetition($competitionId), static fn (OnlineRound $onlineRound): bool => $onlineRound->advanceEverAllowed),
        ];
    }
}
