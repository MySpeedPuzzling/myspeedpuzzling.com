<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\OnlineGiveaways;

use DateTimeImmutable;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\OnlineGiveaway;
use SpeedPuzzling\Web\Entity\OnlineGiveawayWinner;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Query\GetOnlineGiveawayPool;
use SpeedPuzzling\Web\Repository\CompetitionParticipantRepository;
use SpeedPuzzling\Web\Repository\OnlineGiveawayRepository;
use SpeedPuzzling\Web\Results\OnlineGiveawayPoolPerson;

/**
 * The draw itself (docs/features/online-competitions/venue-parts.md §6 "Steps" 3), for DrawOnlineGiveawayHandler and
 * ReplaceGiveawayWinnerHandler - only ever called under the event's participants lock:
 *
 * - pool(): the participant ids the giveaway may draw now (OnlineGiveawayPoolRule over GetOnlineGiveawayPool, the
 *   giveaway's earlier draws and the event's other winners) - read here, never taken from a page;
 * - drawOne(): `random_int(0, count - 1)` - a CSPRNG, nothing to seed - and one OnlineGiveawayWinner that stores the
 *   pool as it was, the pick, the time and the host - OnlineGiveawayWinner::isDrawnFromItsPool() shows the stored pool,
 *   pick and winner agree; the randomness itself is `random_int` under the lock. Every draw stays a row (a replaced one
 *   too), so none is made again unseen.
 */
final readonly class OnlineGiveawayDrawing
{
    public function __construct(
        private GetOnlineGiveawayPool $getOnlineGiveawayPool,
        private OnlineGiveawayRepository $giveawayRepository,
        private CompetitionParticipantRepository $participantRepository,
    ) {
    }

    /**
     * @param list<OnlineGiveawayWinner> $winners every draw of the giveaway so far
     * @return list<string> participant ids, sorted
     */
    public function pool(OnlineGiveaway $giveaway, array $winners, DateTimeImmutable $now): array
    {
        return $this->poolOf($this->getOnlineGiveawayPool->ofCompetition($giveaway->competition->id->toString(), $now), $giveaway, $winners);
    }

    /**
     * The same from people read already (the hosts' page reads them once for every giveaway)
     *
     * @param list<OnlineGiveawayPoolPerson> $people
     * @param list<OnlineGiveawayWinner> $winners
     * @return list<string>
     */
    public function poolOf(array $people, OnlineGiveaway $giveaway, array $winners): array
    {
        return $this->eligible($people, $giveaway, $winners, $giveaway->includeOffline);
    }

    /**
     * How many more it would draw from with the people who only solved offline - 0 when it takes them anyway
     *
     * @param list<OnlineGiveawayPoolPerson> $people
     * @param list<OnlineGiveawayWinner> $winners
     */
    public function offlineLeftOut(array $people, OnlineGiveaway $giveaway, array $winners): int
    {
        $offline = array_values(array_filter($people, static fn (OnlineGiveawayPoolPerson $person): bool => $person->offlineOnly));

        return $giveaway->includeOffline || $offline === [] ? 0 : count($this->eligible($offline, $giveaway, $winners, true));
    }

    /**
     * @param list<OnlineGiveawayPoolPerson> $people
     * @param list<OnlineGiveawayWinner> $winners
     * @return list<string>
     */
    private function eligible(array $people, OnlineGiveaway $giveaway, array $winners, bool $includeOffline): array
    {
        $competitionId = $giveaway->competition->id->toString();

        return OnlineGiveawayPoolRule::eligible(
            $people,
            $giveaway->pool,
            $giveaway->excludedParticipantIds,
            array_map(static fn (OnlineGiveawayWinner $winner): array => [
                'participantId' => $winner->participant->id->toString(),
                'playerId' => $winner->participant->player?->id->toString(),
            ], $winners),
            $this->giveawayRepository->winnersOfOtherGiveaways($competitionId, $giveaway->id->toString()),
            $giveaway->repeatWinners,
            $includeOffline,
        );
    }

    /**
     * @param non-empty-list<string> $pool
     */
    public function drawOne(OnlineGiveaway $giveaway, array $pool, int $drawOrder, int $turn, null|Player $host, DateTimeImmutable $now, null|OnlineGiveawayWinner $replaces = null): OnlineGiveawayWinner
    {
        $pick = random_int(0, count($pool) - 1);

        $winner = new OnlineGiveawayWinner(
            id: Uuid::uuid7(),
            giveaway: $giveaway,
            participant: $this->participantRepository->get($pool[$pick]),
            drawOrder: $drawOrder,
            turn: $turn,
            pool: $pool,
            poolSize: count($pool),
            pick: $pick,
            drawnAt: $now,
            drawnBy: $host,
            replaces: $replaces,
        );

        $this->giveawayRepository->saveWinner($winner);

        return $winner;
    }
}
