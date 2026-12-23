<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use SpeedPuzzling\Web\Entity\CompetitionParticipant;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Competition;
use SpeedPuzzling\Web\Entity\CompetitionParticipantRound;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Entity\CompetitionTeam;
use SpeedPuzzling\Web\Entity\OnlineEntry;

readonly final class CompetitionParticipantRoundRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function get(string $id): CompetitionParticipantRound
    {
        if (!Uuid::isValid($id)) {
            throw new \RuntimeException('Invalid participant round ID');
        }

        $participantRound = $this->entityManager->find(CompetitionParticipantRound::class, $id);

        return $participantRound ?? throw new \RuntimeException('Participant round not found');
    }

    /**
     * Every round entry in the team - also those of removed (soft-deleted) participants, which the pages hide.
     *
     * @return list<CompetitionParticipantRound>
     */
    public function findByTeam(CompetitionTeam $team): array
    {
        return $this->entityManager->getRepository(CompetitionParticipantRound::class)->findBy(['team' => $team]);
    }

    /**
     * The participant's entries, by the rounds' start (the join page's "You're in", docs/features/online-competitions/
     * join-link.md §3.4)
     *
     * @return list<CompetitionParticipantRound>
     */
    public function ofParticipant(string $participantId): array
    {
        if (!Uuid::isValid($participantId)) {
            return [];
        }

        /** @var list<CompetitionParticipantRound> $entries */
        $entries = $this->entityManager->createQueryBuilder()
            ->select('entry', 'round')
            ->from(CompetitionParticipantRound::class, 'entry')
            ->innerJoin('entry.round', 'round')
            ->where('entry.participant = :participantId')
            ->setParameter('participantId', $participantId)
            ->orderBy('round.startsAt', 'ASC')
            ->addOrderBy('round.id', 'ASC')
            ->getQuery()
            ->getResult();

        return $entries;
    }

    /**
     * @param list<CompetitionParticipant> $participants
     *
     * @return array<string, list<CompetitionParticipantRound>> participant id => their entries
     */
    public function ofParticipants(array $participants): array
    {
        if ($participants === []) {
            return [];
        }

        /** @var list<CompetitionParticipantRound> $entries */
        $entries = $this->entityManager->createQueryBuilder()
            ->select('entry')
            ->from(CompetitionParticipantRound::class, 'entry')
            ->where('entry.participant IN (:participantIds)')
            ->setParameter('participantIds', array_map(static fn (CompetitionParticipant $participant): string => $participant->id->toString(), $participants))
            ->getQuery()
            ->getResult();
        $people = [];

        foreach ($entries as $entry) {
            $people[$entry->participant->id->toString()][] = $entry;
        }

        return $people;
    }

    public function find(string $id): null|CompetitionParticipantRound
    {
        if (!Uuid::isValid($id)) {
            return null;
        }

        return $this->entityManager->find(CompetitionParticipantRound::class, $id);
    }

    /**
     * The participant's entry in the round - null when they are not entered in it.
     */
    public function findOfParticipantInRound(string $participantId, string $roundId): null|CompetitionParticipantRound
    {
        if (!Uuid::isValid($participantId) || !Uuid::isValid($roundId)) {
            return null;
        }

        return $this->entityManager->getRepository(CompetitionParticipantRound::class)->findOneBy([
            'participant' => $participantId,
            'round' => $roundId,
        ]);
    }

    /**
     * The participant's entries in these rounds, in no order - one statement whatever the number of rounds
     *
     * @param list<string> $roundIds
     * @return list<CompetitionParticipantRound>
     */
    public function findOfParticipantInRounds(string $participantId, array $roundIds): array
    {
        $roundIds = array_values(array_filter($roundIds, Uuid::isValid(...)));

        if (!Uuid::isValid($participantId) || $roundIds === []) {
            return [];
        }

        return $this->entityManager->getRepository(CompetitionParticipantRound::class)->findBy([
            'participant' => $participantId,
            'round' => $roundIds,
        ]);
    }

    /**
     * Every entry of the round - also those of removed (soft-deleted) participants; callers skip what they hide.
     *
     * @return list<CompetitionParticipantRound>
     */
    public function findByRound(CompetitionRound $round): array
    {
        /** @var list<CompetitionParticipantRound> $entries */
        $entries = $this->entityManager->createQueryBuilder()
            ->select('cpr', 'participant')
            ->from(CompetitionParticipantRound::class, 'cpr')
            ->innerJoin('cpr.participant', 'participant')
            ->where('cpr.round = :round')
            ->setParameter('round', $round->id->toString())
            ->getQuery()
            ->getResult();

        return $entries;
    }

    /**
     * Every entry of the event, with its participant - also those of removed (soft-deleted) people.
     *
     * @return list<CompetitionParticipantRound>
     */
    public function ofCompetition(Competition $competition): array
    {
        /** @var list<CompetitionParticipantRound> $entries */
        $entries = $this->entityManager->createQueryBuilder()
            ->select('entry', 'participant', 'round')
            ->from(CompetitionParticipantRound::class, 'entry')
            ->innerJoin('entry.participant', 'participant')
            ->innerJoin('entry.round', 'round')
            ->where('round.competition = :competition')
            ->setParameter('competition', $competition->id->toString())
            ->getQuery()
            ->getResult();

        return $entries;
    }

    /**
     * The event's entries that carry a division (shared-puzzles-and-divisions.md D1) - also those of removed
     * (soft-deleted) participants, with their participant.
     *
     * @return list<CompetitionParticipantRound>
     */
    public function withDivisionInCompetition(Competition $competition): array
    {
        /** @var list<CompetitionParticipantRound> $entries */
        $entries = $this->entityManager->createQueryBuilder()
            ->select('cpr', 'participant')
            ->from(CompetitionParticipantRound::class, 'cpr')
            ->innerJoin('cpr.participant', 'participant')
            ->innerJoin('cpr.round', 'round')
            ->where('round.competition = :competition')
            ->andWhere('cpr.division IS NOT NULL')
            ->setParameter('competition', $competition->id->toString())
            ->getQuery()
            ->getResult();

        return $entries;
    }

    /** An online record of any kind hangs on the entry (also one recorded in advance) */
    public function hasOnlineRecord(CompetitionParticipantRound $entry): bool
    {
        return $this->entityManager->getRepository(OnlineEntry::class)->count(['entry' => $entry]) > 0;
    }

    public function save(CompetitionParticipantRound $participantRound): void
    {
        $this->entityManager->persist($participantRound);
    }

    public function delete(CompetitionParticipantRound $participantRound): void
    {
        $this->entityManager->remove($participantRound);
    }
}
