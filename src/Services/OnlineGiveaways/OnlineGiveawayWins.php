<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OnlineGiveaways;

use SpeedPuzzling\Web\Entity\OnlineGiveawayPrize;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Query\GetCompetitionParticipants;
use SpeedPuzzling\Web\Query\GetOnlineGiveawayPool;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRepository;
use SpeedPuzzling\Web\Repository\OnlineGiveawayRepository;

/**
 * A participant's wins, as their personal link shows them (docs/features/online-competitions/venue-parts.md §6 "Who
 * sees what": the winner's card - `GET /api/compete/{token}/giveaways`, assets/online/winner_panel.js) and the venue's
 * welcome back: each win not replaced, of a giveaway not removed, with what is left to choose and whether it is their
 * turn - OnlineGiveawayTurns, the handler's own rule, so the page never offers what ChooseGiveawayPrize refuses.
 * The organiser's name of the event's organisation ("A giveaway by …") - never a name of another person.
 * A signed-in player's own wins of one event (ofPlayerInEvent()) - the round's results page lets them choose there.
 */
final readonly class OnlineGiveawayWins
{
    public function __construct(
        private OnlineGiveawayRepository $giveawayRepository,
        private GetOnlineGiveawayPool $getOnlineGiveawayPool,
        private ClockInterface $clock,
        private GetCompetitionParticipants $getCompetitionParticipants,
        private CompetitionParticipantRepository $participantRepository,
    ) {
    }

    /**
     * The signed-in player's wins of one event, keyed by the giveaway, for choosing on the round's results page
     * (venue-parts.md §6 "Who sees what"): only from the rows proven to be theirs
     * (CompetitionParticipant::isProvenToBeThePlayers() - the same bar as handing them the personal link; a name they
     * only picked from the list is nobody's proof). `participantId` = the row that won, the one ChooseGiveawayPrize
     * checks. A person is drawn at most once per giveaway (OnlineGiveawayPoolRule), so one win per giveaway.
     *
     * @return array<string, array{participantId: string, winnerId: string, giveawayId: string, title: string, by: null|string, chosen: null|string, mayChoose: bool, waitingFor: int, prizes: list<array{id: string, name: string, left: int}>}>
     */
    public function ofPlayerInEvent(string $competitionId, string $playerId): array
    {
        $wins = [];

        foreach ($this->getCompetitionParticipants->getPlayerConnections($competitionId, $playerId) as $participantId) {
            if ($this->participantRepository->get($participantId)->isProvenToBeThePlayers() === false) {
                continue;
            }

            foreach ($this->ofParticipant($participantId) as $win) {
                $wins[$win['giveawayId']] = ['participantId' => strtolower($participantId), ...$win];
            }
        }

        return $wins;
    }

    /**
     * @return list<array{winnerId: string, giveawayId: string, title: string, by: null|string, chosen: null|string, mayChoose: bool, waitingFor: int, prizes: list<array{id: string, name: string, left: int}>}>
     */
    public function ofParticipant(string $participantId): array
    {
        $wins = [];
        $active = $this->giveawayRepository->activeWinsOfParticipant($participantId);
        // Taken off the list, waitlisted or kept out of the venue since the draw: nothing left to choose (hosts draw
        // another one instead) - a prize already chosen stays theirs
        $out = $active === [] ? [] : $this->getOnlineGiveawayPool->outOfGiveaways($active[0]->giveaway->competition->id->toString(), [strtolower($participantId)], $this->clock->now());

        foreach ($active as $winner) {
            if ($out !== [] && !$winner->hasChosen()) {
                continue;
            }

            $giveaway = $winner->giveaway;
            $winners = $this->giveawayRepository->winnersOf($giveaway);
            $competition = $giveaway->competition;
            $organization = $competition->organization ?? $competition->series?->organization;

            $wins[] = [
                'winnerId' => $winner->id->toString(),
                'giveawayId' => $giveaway->id->toString(),
                'title' => $giveaway->title,
                'by' => $organization?->name,
                'chosen' => $winner->prize?->label,
                'mayChoose' => OnlineGiveawayTurns::mayChoose($winner, $winners),
                'waitingFor' => $winner->hasChosen() ? 0 : OnlineGiveawayTurns::waitingFor($winner, $winners),
                'prizes' => $winner->hasChosen() ? [] : array_map(static fn (OnlineGiveawayPrize $prize): array => [
                    'id' => $prize->id->toString(),
                    'name' => $prize->label,
                    'left' => OnlineGiveawayTurns::piecesLeft($prize, $winners),
                ], $this->giveawayRepository->prizesOf($giveaway)),
            ];
        }

        return $wins;
    }

    /**
     * How many of the participant's wins still wait for their choice - the venue's welcome back card
     */
    public function waitingForChoice(string $participantId): int
    {
        return count(array_filter($this->ofParticipant($participantId), static fn (array $win): bool => $win['chosen'] === null));
    }
}
