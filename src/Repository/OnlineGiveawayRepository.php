<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\OnlineGiveaway;
use SpeedPuzzling\Web\Entity\OnlineGiveawayPrize;
use SpeedPuzzling\Web\Entity\OnlineGiveawayWinner;
use SpeedPuzzling\Web\Exceptions\OnlineGiveawayNotFound;

/**
 * Giveaways of an event, their prizes and draws (docs/features/online-competitions/venue-parts.md §6) - the write side;
 * pages read through GetOnlineGiveaways.
 */
readonly final class OnlineGiveawayRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function find(string $giveawayId): null|OnlineGiveaway
    {
        if (Uuid::isValid($giveawayId) === false) {
            return null;
        }

        return $this->entityManager->find(OnlineGiveaway::class, strtolower($giveawayId));
    }

    /**
     * @throws OnlineGiveawayNotFound
     */
    public function getOfCompetition(string $competitionId, string $giveawayId): OnlineGiveaway
    {
        $giveaway = $this->find($giveawayId);

        if ($giveaway === null || $giveaway->competition->id->toString() !== strtolower($competitionId)) {
            throw new OnlineGiveawayNotFound();
        }

        return $giveaway;
    }

    /**
     * @throws OnlineGiveawayNotFound
     */
    public function getWinnerOfCompetition(string $competitionId, string $winnerId): OnlineGiveawayWinner
    {
        $winner = Uuid::isValid($winnerId) ? $this->entityManager->find(OnlineGiveawayWinner::class, strtolower($winnerId)) : null;

        if ($winner === null || $winner->giveaway->competition->id->toString() !== strtolower($competitionId)) {
            throw new OnlineGiveawayNotFound();
        }

        return $winner;
    }

    /**
     * @return list<OnlineGiveawayPrize> in their order
     */
    public function prizesOf(OnlineGiveaway $giveaway): array
    {
        /** @var list<OnlineGiveawayPrize> $prizes */
        $prizes = $this->entityManager->createQueryBuilder()
            ->select('prize')
            ->from(OnlineGiveawayPrize::class, 'prize')
            ->where('prize.giveaway = :giveaway')
            ->setParameter('giveaway', $giveaway->id->toString())
            ->orderBy('prize.position')
            ->addOrderBy('prize.id')
            ->getQuery()
            ->getResult();

        return $prizes;
    }

    /**
     * @return list<OnlineGiveawayWinner> every draw, in the order of the draws
     */
    public function winnersOf(OnlineGiveaway $giveaway): array
    {
        /** @var list<OnlineGiveawayWinner> $winners */
        $winners = $this->entityManager->createQueryBuilder()
            ->select('winner')
            ->from(OnlineGiveawayWinner::class, 'winner')
            ->where('winner.giveaway = :giveaway')
            ->setParameter('giveaway', $giveaway->id->toString())
            ->orderBy('winner.drawOrder')
            ->getQuery()
            ->getResult();

        return $winners;
    }

    /**
     * The winners (not replaced) of the event's other giveaways that are not removed - "Same person twice in one event:
     * not by default"
     *
     * @return list<array{participantId: string, playerId: null|string}>
     */
    public function winnersOfOtherGiveaways(string $competitionId, string $exceptGiveawayId): array
    {
        /** @var list<array{participantId: string, playerId: null|string}> $rows */
        $rows = $this->entityManager->getConnection()->fetchAllAssociative(
            'SELECT w.participant_id::text AS "participantId", cp.player_id::text AS "playerId"
             FROM online_giveaway_winner w
             INNER JOIN online_giveaway g ON g.id = w.giveaway_id
             INNER JOIN competition_participant cp ON cp.id = w.participant_id
             WHERE g.competition_id = :competitionId AND g.id <> :giveawayId AND g.removed_at IS NULL AND w.replaced_at IS NULL',
            ['competitionId' => strtolower($competitionId), 'giveawayId' => strtolower($exceptGiveawayId)],
        );

        return $rows;
    }

    /**
     * The participant's wins that count: not replaced, of a giveaway not removed - their personal link's card
     *
     * @return list<OnlineGiveawayWinner>
     */
    public function activeWinsOfParticipant(string $participantId): array
    {
        if (Uuid::isValid($participantId) === false) {
            return [];
        }

        /** @var list<OnlineGiveawayWinner> $winners */
        $winners = $this->entityManager->createQueryBuilder()
            ->select('winner', 'giveaway')
            ->from(OnlineGiveawayWinner::class, 'winner')
            ->innerJoin('winner.giveaway', 'giveaway')
            ->where('winner.participant = :participantId')
            ->andWhere('winner.replacedAt IS NULL')
            ->andWhere('giveaway.removedAt IS NULL')
            ->setParameter('participantId', strtolower($participantId))
            ->orderBy('winner.drawnAt')
            ->addOrderBy('winner.drawOrder')
            ->getQuery()
            ->getResult();

        return $winners;
    }

    /**
     * @return list<OnlineGiveaway> every giveaway of the event, removed ones too (the hosts' history), oldest first
     */
    public function ofCompetition(string $competitionId): array
    {
        if (Uuid::isValid($competitionId) === false) {
            return [];
        }

        /** @var list<OnlineGiveaway> $giveaways */
        $giveaways = $this->entityManager->createQueryBuilder()
            ->select('giveaway')
            ->from(OnlineGiveaway::class, 'giveaway')
            ->where('giveaway.competition = :competitionId')
            ->setParameter('competitionId', strtolower($competitionId))
            ->orderBy('giveaway.createdAt')
            ->addOrderBy('giveaway.id')
            ->getQuery()
            ->getResult();

        return $giveaways;
    }

    public function save(OnlineGiveaway $giveaway): void
    {
        $this->entityManager->persist($giveaway);
    }

    public function savePrize(OnlineGiveawayPrize $prize): void
    {
        $this->entityManager->persist($prize);
    }

    public function saveWinner(OnlineGiveawayWinner $winner): void
    {
        $this->entityManager->persist($winner);
    }

    public function deletePrize(OnlineGiveawayPrize $prize): void
    {
        $this->entityManager->remove($prize);
    }

    /**
     * Only a giveaway that never drew (RemoveOnlineGiveawayHandler) - its prizes go with it (ON DELETE CASCADE)
     */
    public function delete(OnlineGiveaway $giveaway): void
    {
        foreach ($this->prizesOf($giveaway) as $prize) {
            $this->entityManager->remove($prize);
        }

        $this->entityManager->remove($giveaway);
    }
}
