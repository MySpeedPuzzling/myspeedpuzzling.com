<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query\Expr\Join;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Competition;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Entity\CompetitionRoundPuzzle;
use SpeedPuzzling\Web\Entity\OnlineRound;
use SpeedPuzzling\Web\Exceptions\CompetitionRoundNotFound;
use SpeedPuzzling\Web\Value\LoungeOpens;

readonly final class CompetitionRoundRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @throws CompetitionRoundNotFound
     */
    public function get(string $roundId): CompetitionRound
    {
        if (!Uuid::isValid($roundId)) {
            throw new CompetitionRoundNotFound();
        }

        $round = $this->entityManager->find(CompetitionRound::class, $roundId);

        return $round ?? throw new CompetitionRoundNotFound();
    }

    /**
     * The event's rounds where one person registers the whole pair or team
     *
     * @return list<CompetitionRound>
     */
    public function registeringWholeTeams(Competition|string $competition): array
    {
        return $this->entityManager->getRepository(CompetitionRound::class)->findBy(['competition' => $competition, 'registersWholeTeams' => true]);
    }

    /**
     * The round with its competition in one statement - for a reader that needs the competition's settings and must not
     * pay a statement of its own for them (RecordRoundResultsHandler: time proposals on or off).
     *
     * @throws CompetitionRoundNotFound
     */
    public function getWithCompetition(string $roundId): CompetitionRound
    {
        if (!Uuid::isValid($roundId)) {
            throw new CompetitionRoundNotFound();
        }

        $round = $this->entityManager->createQueryBuilder()
            ->select('r', 'c')
            ->from(CompetitionRound::class, 'r')
            ->innerJoin('r.competition', 'c')
            ->where('r.id = :id')
            ->setParameter('id', strtolower($roundId))
            ->getQuery()
            ->getOneOrNullResult();

        return $round instanceof CompetitionRound ? $round : throw new CompetitionRoundNotFound();
    }

    /**
     * The given rounds with their events and the events' series, by start - one statement, the missing ones left out
     *
     * @param list<string> $roundIds
     *
     * @return list<CompetitionRound>
     */
    public function withEvents(array $roundIds): array
    {
        $roundIds = array_values(array_filter($roundIds, Uuid::isValid(...)));

        if ($roundIds === []) {
            return [];
        }

        /** @var list<CompetitionRound> $rounds */
        $rounds = $this->entityManager->createQueryBuilder()
            ->select('r', 'c', 's')
            ->from(CompetitionRound::class, 'r')
            ->innerJoin('r.competition', 'c')
            ->leftJoin('c.series', 's')
            ->where('r.id IN (:ids)')
            ->setParameter('ids', $roundIds)
            ->orderBy('r.startsAt', 'ASC')
            ->addOrderBy('r.id', 'ASC')
            ->getQuery()
            ->getResult();

        return $rounds;
    }

    /**
     * The competition's rounds, by start
     *
     * @return list<CompetitionRound>
     */
    public function ofCompetition(Competition $competition): array
    {
        /** @var list<CompetitionRound> $rounds */
        $rounds = $this->entityManager->createQueryBuilder()
            ->select('r')
            ->from(CompetitionRound::class, 'r')
            ->where('r.competition = :competition')
            ->setParameter('competition', $competition)
            ->addOrderBy('r.startsAt')
            ->addOrderBy('r.id')
            ->getQuery()
            ->getResult();

        return $rounds;
    }

    /**
     * The event's rounds with online timing, by start - one statement however many (the lounge's days, LoungeDays)
     *
     * @return list<CompetitionRound>
     */
    public function withOnlineTimingOf(string $competitionId): array
    {
        return array_map(static fn (array $row): CompetitionRound => $row['round'], $this->withOnlineTimingAndExtraTimeOf($competitionId));
    }

    /**
     * The same rounds with each one's extra time after the limit (`online_round.extra_minutes`, extra-time.md), whether it is
     * without the box picture (CompetitionRound::hasUnboxedPuzzles()) and the event's choice of when its lounge opens - the
     * same one statement
     *
     * @return list<array{round: CompetitionRound, extraMinutes: null|int, withoutBoxPicture: bool, loungeOpens: null|LoungeOpens}>
     */
    public function withOnlineTimingAndExtraTimeOf(string $competitionId): array
    {
        if (!Uuid::isValid($competitionId)) {
            return [];
        }

        /** @var list<array{0: CompetitionRound, extraMinutes: null|int, withoutBoxPicture: int|string, loungeOpens: null|LoungeOpens}> $rows */
        $rows = $this->entityManager->createQueryBuilder()
            ->select(
                'r',
                'o.extraMinutes AS extraMinutes',
                'CASE WHEN r.unboxed = true OR EXISTS (SELECT rp.id FROM ' . CompetitionRoundPuzzle::class . ' rp WHERE rp.round = r AND rp.unboxed = true) THEN 1 ELSE 0 END AS withoutBoxPicture',
                'c.onlineLoungeOpens AS loungeOpens',
            )
            ->from(CompetitionRound::class, 'r')
            ->innerJoin(OnlineRound::class, 'o', Join::WITH, 'o.round = r')
            ->innerJoin('r.competition', 'c')
            ->where('IDENTITY(r.competition) = :competitionId')
            ->setParameter('competitionId', strtolower($competitionId))
            ->addOrderBy('r.startsAt')
            ->addOrderBy('r.id')
            ->getQuery()
            ->getResult();

        return array_map(static fn (array $row): array => ['round' => $row[0], 'extraMinutes' => $row['extraMinutes'], 'withoutBoxPicture' => (int) $row['withoutBoxPicture'] === 1, 'loungeOpens' => $row['loungeOpens']], $rows);
    }

    /**
     * Locks the round's row until the transaction ends and reads it again - a decision about it (a player's typed time
     * limit, RoundTimeLimitFromResult) is made on what it is now, after any other writer of it committed.
     *
     * `FOR NO KEY UPDATE`, never `FOR UPDATE` (Doctrine's PESSIMISTIC_WRITE): it waits for another `FOR NO KEY UPDATE`
     * (a second fill, the organiser's round edit - SecretPuzzleHides::lockRoundsForChange()) and for a plain UPDATE of the
     * round, but not for the `FOR KEY SHARE` every foreign key check takes - so nobody's add/edit of a time linked to the
     * round (`puzzle_solving_time.competition_round_id`) ever waits for it (RoundLockKeepsAddsFlowingTest).
     */
    public function lockForChange(CompetitionRound $round): void
    {
        $this->entityManager->getConnection()->executeQuery(
            'SELECT 1 FROM competition_round WHERE id = :id FOR NO KEY UPDATE',
            ['id' => $round->id->toString()],
        );
        $this->entityManager->refresh($round);
    }

    public function save(CompetitionRound $round): void
    {
        $this->entityManager->persist($round);
    }

    public function delete(CompetitionRound $round): void
    {
        $this->entityManager->remove($round);
    }
}
