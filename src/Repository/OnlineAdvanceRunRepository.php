<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\OnlineAdvanceRun;
use SpeedPuzzling\Web\Exceptions\OnlineAdvanceRunNotFound;

/**
 * The runs of solves recorded in advance (docs/features/online-competitions/venue-parts.md §7). Whoever reads them stands in
 * OnlineEntryMediaReadersTest with the reason it may.
 */
readonly final class OnlineAdvanceRunRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @throws OnlineAdvanceRunNotFound
     */
    public function get(string $runId): OnlineAdvanceRun
    {
        if (!Uuid::isValid($runId)) {
            throw new OnlineAdvanceRunNotFound();
        }

        return $this->entityManager->find(OnlineAdvanceRun::class, strtolower($runId)) ?? throw new OnlineAdvanceRunNotFound();
    }

    /**
     * @throws OnlineAdvanceRunNotFound also for a run of another round
     */
    public function getOfRound(string $roundId, string $runId): OnlineAdvanceRun
    {
        $run = $this->get($runId);

        if ($run->onlineEntry->entry->round->id->toString() !== strtolower($roundId)) {
            throw new OnlineAdvanceRunNotFound();
        }

        return $run;
    }

    /**
     * The run to be changed, as the database has it now - for a handler that holds the run's lock (OnlineAdvanceRunLock): the
     * request read the run before it waited, and another one may have sent, accepted or dropped it meanwhile
     *
     * @throws OnlineAdvanceRunNotFound also for a run of another round
     */
    public function getToChange(string $roundId, string $runId): OnlineAdvanceRun
    {
        $run = $this->getOfRound($roundId, $runId);
        $this->entityManager->refresh($run);

        return $run;
    }

    /**
     * The entry's newest run - the one that counts; the ones before it are the hosts' to see
     */
    public function latestOf(string $onlineEntryId): null|OnlineAdvanceRun
    {
        return $this->ofOnlineEntry($onlineEntryId)[0] ?? null;
    }

    /**
     * The runs of a round entry (the team's captain's row) - one statement, asked with every reading of a personal link
     *
     * @return list<OnlineAdvanceRun>
     */
    public function ofRoundEntry(string $entryId): array
    {
        /** @var list<OnlineAdvanceRun> $runs */
        $runs = $this->entityManager->createQueryBuilder()
            ->select('run')
            ->from(OnlineAdvanceRun::class, 'run')
            ->innerJoin('run.onlineEntry', 'onlineEntry')
            ->where('onlineEntry.entry = :entry')
            ->setParameter('entry', $entryId)
            ->getQuery()
            ->getResult();

        return $runs;
    }

    /**
     * @return list<OnlineAdvanceRun> the newest first
     */
    public function ofOnlineEntry(string $onlineEntryId): array
    {
        if (!Uuid::isValid($onlineEntryId)) {
            return [];
        }

        /** @var list<OnlineAdvanceRun> $runs */
        $runs = $this->entityManager->createQueryBuilder()
            ->select('run')
            ->from(OnlineAdvanceRun::class, 'run')
            ->where('run.onlineEntry = :entry')
            ->setParameter('entry', strtolower($onlineEntryId))
            ->orderBy('run.createdAt', 'DESC')
            ->addOrderBy('run.id', 'DESC')
            ->getQuery()
            ->getResult();

        return $runs;
    }

    /**
     * @return list<OnlineAdvanceRun> the newest first
     */
    public function ofRound(string $roundId): array
    {
        if (!Uuid::isValid($roundId)) {
            return [];
        }

        /** @var list<OnlineAdvanceRun> $runs */
        $runs = $this->entityManager->createQueryBuilder()
            ->select('run', 'online_entry', 'entry', 'participant')
            ->from(OnlineAdvanceRun::class, 'run')
            ->innerJoin('run.onlineEntry', 'online_entry')
            ->innerJoin('online_entry.entry', 'entry')
            ->innerJoin('entry.participant', 'participant')
            ->where('entry.round = :round')
            ->setParameter('round', strtolower($roundId))
            ->orderBy('run.createdAt', 'DESC')
            ->addOrderBy('run.id', 'DESC')
            ->getQuery()
            ->getResult();

        return $runs;
    }

    /**
     * The run whose pictures carry this start (the time-lapse's key, OnlineEntryMedia::$runStartedAtMs) - null: the
     * round's own run
     */
    public function startedAt(string $onlineEntryId, int $startedAtMs): null|OnlineAdvanceRun
    {
        return array_find($this->ofOnlineEntry($onlineEntryId), static fn (OnlineAdvanceRun $run): bool => $run->startedAtMs === $startedAtMs);
    }

    /**
     * The accepted runs waiting for the round's end, the oldest first
     *
     * @return list<OnlineAdvanceRun>
     */
    public function heldOfRound(string $roundId): array
    {
        return array_values(array_reverse(array_filter($this->ofRound($roundId), static fn (OnlineAdvanceRun $run): bool => $run->isHeld())));
    }

    /**
     * The runs of these participants' own entries, and the ones they prepared for their pair/team (an account's deletion)
     *
     * @param list<string> $participantIds
     * @return list<OnlineAdvanceRun>
     */
    public function ofParticipants(array $participantIds): array
    {
        if ($participantIds === []) {
            return [];
        }

        /** @var list<OnlineAdvanceRun> $runs */
        $runs = $this->entityManager->createQueryBuilder()
            ->select('run', 'online_entry', 'entry')
            ->from(OnlineAdvanceRun::class, 'run')
            ->innerJoin('run.onlineEntry', 'online_entry')
            ->innerJoin('online_entry.entry', 'entry')
            ->where('entry.participant IN (:participants) OR run.startedBy IN (:participants)')
            ->setParameter('participants', $participantIds, ArrayParameterType::STRING)
            ->getQuery()
            ->getResult();

        return $runs;
    }

    public function save(OnlineAdvanceRun $run): void
    {
        $this->entityManager->persist($run);
    }

    public function delete(OnlineAdvanceRun $run): void
    {
        $this->entityManager->remove($run);
    }
}
