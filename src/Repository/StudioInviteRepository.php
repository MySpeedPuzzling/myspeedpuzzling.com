<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\StudioInvite;
use SpeedPuzzling\Web\Exceptions\StudioInviteNotFound;
use SpeedPuzzling\Web\Value\StudioInviteStatus;
use SpeedPuzzling\Web\Value\StudioPlace;

/**
 * Every method but the stage's ones (openOnStage(), getOnStageForUpdate()) and the plain get / getForUpdate() reads
 * invitations to a **studio** only - a stage invitation never gives a studio key, a studio state or a heartbeat signal
 * (StudioPlace). The handlers that get an invitation by its id check its place themselves.
 */
readonly final class StudioInviteRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @throws StudioInviteNotFound
     */
    public function get(string $inviteId): StudioInvite
    {
        if (!Uuid::isValid($inviteId)) {
            throw new StudioInviteNotFound();
        }

        $invite = $this->entityManager->find(StudioInvite::class, $inviteId);

        return $invite ?? throw new StudioInviteNotFound();
    }

    /**
     * For a write: the row is locked until the handler's transaction ends and read again (SELECT … FOR UPDATE), so an
     * answer, the host's end and the guest's key about the same invitation take turns - none of them overwrites what
     * another one just decided. In a transaction only (every handler has one).
     *
     * @throws StudioInviteNotFound
     */
    public function getForUpdate(string $inviteId): StudioInvite
    {
        if (!Uuid::isValid($inviteId)) {
            throw new StudioInviteNotFound();
        }

        $invite = $this->entityManager->createQueryBuilder()
            ->select('invite')
            ->from(StudioInvite::class, 'invite')
            ->where('invite.id = :id')
            ->setParameter('id', $inviteId)
            ->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();

        return $invite instanceof StudioInvite ? $invite : throw new StudioInviteNotFound();
    }

    /**
     * The participant's latest invitation to the round's studio - null when they were never invited
     */
    public function latestOf(string $roundId, string $participantId): null|StudioInvite
    {
        if (!Uuid::isValid($roundId) || !Uuid::isValid($participantId)) {
            return null;
        }

        $invite = $this->entityManager->createQueryBuilder()
            ->select('invite')
            ->from(StudioInvite::class, 'invite')
            ->where('invite.round = :roundId')
            ->andWhere('invite.participant = :participantId')
            ->andWhere('invite.place = :studio')
            ->setParameter('roundId', $roundId)
            ->setParameter('participantId', $participantId)
            ->setParameter('studio', StudioPlace::Studio->value)
            ->orderBy('invite.invitedAt', 'DESC')
            ->addOrderBy('invite.id', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return $invite instanceof StudioInvite ? $invite : null;
    }

    /**
     * Whether the participant is on air in the round's studio by what the database says now - an invitation this request
     * read before may have ended since
     */
    public function isJoinedNow(string $roundId, string $participantId): bool
    {
        if (!Uuid::isValid($roundId) || !Uuid::isValid($participantId)) {
            return false;
        }

        $joined = $this->entityManager->createQueryBuilder()
            ->select('COUNT(invite.id)')
            ->from(StudioInvite::class, 'invite')
            ->where('invite.round = :roundId')
            ->andWhere('invite.participant = :participantId')
            ->andWhere('invite.status = :joined')
            ->andWhere('invite.place = :studio')
            ->setParameter('roundId', $roundId)
            ->setParameter('participantId', $participantId)
            ->setParameter('joined', StudioInviteStatus::Joined->value)
            ->setParameter('studio', StudioPlace::Studio->value)
            ->getQuery()
            ->getSingleScalarResult();

        return (int) $joined > 0;
    }

    /**
     * The participant's invitation that is on air in the round's studio (`joined`), locked for the write like
     * getForUpdate() - null when there is none
     */
    public function joinedOfForUpdate(string $roundId, string $participantId): null|StudioInvite
    {
        if (!Uuid::isValid($roundId) || !Uuid::isValid($participantId)) {
            return null;
        }

        $invite = $this->entityManager->createQueryBuilder()
            ->select('invite')
            ->from(StudioInvite::class, 'invite')
            ->where('invite.round = :roundId')
            ->andWhere('invite.participant = :participantId')
            ->andWhere('invite.status = :joined')
            ->andWhere('invite.place = :studio')
            ->setParameter('roundId', $roundId)
            ->setParameter('participantId', $participantId)
            ->setParameter('joined', StudioInviteStatus::Joined->value)
            ->setParameter('studio', StudioPlace::Studio->value)
            ->orderBy('invite.invitedAt', 'DESC')
            ->addOrderBy('invite.id', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();

        return $invite instanceof StudioInvite ? $invite : null;
    }

    /**
     * The stage invitations of an event day that are open in the database (`invited` - perhaps run out already: ask
     * isOpenAt() - or `joined`), the oldest first - venue-parts.md §3 "People on the stage"
     *
     * @param list<string> $roundIds the day's rounds (LoungeDay::roundIds())
     * @return list<StudioInvite>
     */
    public function openOnStage(array $roundIds): array
    {
        $roundIds = array_values(array_filter($roundIds, static fn (string $id): bool => Uuid::isValid($id)));

        if ($roundIds === []) {
            return [];
        }

        /** @var list<StudioInvite> $invites */
        $invites = $this->entityManager->createQueryBuilder()
            ->select('invite')
            ->from(StudioInvite::class, 'invite')
            ->where('invite.round IN (:roundIds)')
            ->andWhere('invite.place = :stage')
            ->andWhere('invite.status IN (:open)')
            ->setParameter('roundIds', $roundIds)
            ->setParameter('stage', StudioPlace::Stage->value)
            ->setParameter('open', [StudioInviteStatus::Invited->value, StudioInviteStatus::Joined->value])
            ->orderBy('invite.invitedAt', 'ASC')
            ->addOrderBy('invite.id', 'ASC')
            ->getQuery()
            ->getResult();

        return $invites;
    }

    /**
     * Every invitation of these participant rows that is open in the database (`invited` or `joined`), studio and stage
     * alike, the oldest first - who is removed from the video leaves them all (RemovedGuestsLeave)
     *
     * @param list<string> $participantIds
     * @return list<StudioInvite>
     */
    public function openOfParticipants(array $participantIds): array
    {
        $participantIds = array_values(array_filter($participantIds, static fn (string $id): bool => Uuid::isValid($id)));

        if ($participantIds === []) {
            return [];
        }

        /** @var list<StudioInvite> $invites */
        $invites = $this->entityManager->createQueryBuilder()
            ->select('invite')
            ->from(StudioInvite::class, 'invite')
            ->where('invite.participant IN (:participantIds)')
            ->andWhere('invite.status IN (:open)')
            ->setParameter('participantIds', $participantIds)
            ->setParameter('open', [StudioInviteStatus::Invited->value, StudioInviteStatus::Joined->value])
            ->orderBy('invite.invitedAt', 'ASC')
            ->addOrderBy('invite.id', 'ASC')
            ->getQuery()
            ->getResult();

        return $invites;
    }

    /**
     * A studio invitation for a write, locked like getForUpdate() - not found for an invitation to the stage
     *
     * @throws StudioInviteNotFound
     */
    public function getInStudioForUpdate(string $inviteId): StudioInvite
    {
        $invite = $this->getForUpdate($inviteId);

        return $invite->place === StudioPlace::Studio ? $invite : throw new StudioInviteNotFound();
    }

    /**
     * A stage invitation for a write, locked like getForUpdate() - not found for an invitation to a studio
     *
     * @throws StudioInviteNotFound
     */
    public function getOnStageForUpdate(string $inviteId): StudioInvite
    {
        $invite = $this->getForUpdate($inviteId);

        return $invite->place === StudioPlace::Stage ? $invite : throw new StudioInviteNotFound();
    }

    public function save(StudioInvite $invite): void
    {
        $this->entityManager->persist($invite);
    }

    public function delete(StudioInvite $invite): void
    {
        $this->entityManager->remove($invite);
    }
}
