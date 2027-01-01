<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use SpeedPuzzling\Web\Entity\LiveVideoMember;
use SpeedPuzzling\Web\Entity\LiveVideoRoom;
use SpeedPuzzling\Web\Value\LiveVideoRole;

readonly final class LiveVideoMemberRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function find(string $memberId): null|LiveVideoMember
    {
        return $this->entityManager->find(LiveVideoMember::class, $memberId);
    }

    public function ofRoom(LiveVideoRoom $room, string $customParticipantId): null|LiveVideoMember
    {
        return $this->entityManager->getRepository(LiveVideoMember::class)->findOneBy([
            'room' => $room,
            'customParticipantId' => $customParticipantId,
        ]);
    }

    /**
     * Every participant these people have at RealtimeKit, in all rooms and on all days. Their rows belong to one event;
     * the room is not asked for its own - a round may have brought its studio from another event.
     *
     * @param list<string> $participantIds
     * @return list<LiveVideoMember>
     */
    public function ofParticipants(array $participantIds): array
    {
        if ($participantIds === []) {
            return [];
        }

        /** @var list<LiveVideoMember> $members */
        $members = $this->entityManager->createQueryBuilder()
            ->select('live_member', 'room')
            ->from(LiveVideoMember::class, 'live_member')
            ->innerJoin('live_member.room', 'room')
            ->where('live_member.participant IN (:participantIds)')
            ->setParameter('participantIds', array_map(strtolower(...), $participantIds))
            ->getQuery()
            ->getResult();

        return $members;
    }

    /**
     * The members of the room of a scope with these ids (a host who left a table) - every member with null (a table that closed)
     *
     * @param null|list<string> $customParticipantIds
     * @return list<LiveVideoMember>
     */
    public function ofScope(string $scope, null|array $customParticipantIds): array
    {
        if ($customParticipantIds === []) {
            return [];
        }

        $query = $this->entityManager->createQueryBuilder()
            ->select('live_member', 'room')
            ->from(LiveVideoMember::class, 'live_member')
            ->innerJoin('live_member.room', 'room')
            ->where('room.scope = :scope')
            ->setParameter('scope', strtolower($scope));

        if ($customParticipantIds !== null) {
            $query->andWhere('live_member.customParticipantId IN (:ids)')->setParameter('ids', $customParticipantIds);
        }

        /** @var list<LiveVideoMember> $members */
        $members = $query->getQuery()->getResult();

        return $members;
    }

    /**
     * The number the participant carries in the rooms of that event day - null before their first key: `p:{random}`, the
     * one the others know them by, or with the role `viewer` the one they only listen with (`l:{random}`)
     */
    public function numberOf(string $participantId, DateTimeImmutable $day, LiveVideoRole $role = LiveVideoRole::Puzzler): null|string
    {
        /** @var null|string $number */
        $number = $this->entityManager->createQueryBuilder()
            ->select('live_member.customParticipantId')
            ->from(LiveVideoMember::class, 'live_member')
            ->where('live_member.participant = :participantId')
            ->andWhere('live_member.day = :day')
            ->andWhere('live_member.role = :role')
            ->orderBy('live_member.createdAt', 'ASC')
            ->setMaxResults(1)
            ->setParameter('participantId', strtolower($participantId))
            ->setParameter('day', $day, Types::DATE_IMMUTABLE)
            ->setParameter('role', $role->value)
            ->getQuery()
            ->getOneOrNullResult(Query::HYDRATE_SINGLE_SCALAR);

        return $number;
    }

    public function save(LiveVideoMember $member): void
    {
        $this->entityManager->persist($member);
    }

    public function delete(LiveVideoMember $member): void
    {
        $this->entityManager->remove($member);
    }
}
