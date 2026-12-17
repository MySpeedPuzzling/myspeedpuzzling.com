<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use SpeedPuzzling\Web\Entity\LiveVideoMember;
use SpeedPuzzling\Web\Entity\LiveVideoRoom;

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
     * Every participant these people of the event have at RealtimeKit, in all its rooms and on all its days
     *
     * @param list<string> $participantIds
     * @return list<LiveVideoMember>
     */
    public function ofParticipants(string $competitionId, array $participantIds): array
    {
        if ($participantIds === []) {
            return [];
        }

        /** @var list<LiveVideoMember> $members */
        $members = $this->entityManager->createQueryBuilder()
            ->select('live_member', 'room')
            ->from(LiveVideoMember::class, 'live_member')
            ->innerJoin('live_member.room', 'room')
            ->where('room.competition = :competitionId')
            ->andWhere('live_member.participant IN (:participantIds)')
            ->setParameter('competitionId', strtolower($competitionId))
            ->setParameter('participantIds', array_map(strtolower(...), $participantIds))
            ->getQuery()
            ->getResult();

        return $members;
    }

    /**
     * The number (`p:{random}`) the participant carries in the event's rooms of that day - null before their first key
     */
    public function numberOf(string $competitionId, string $participantId, DateTimeImmutable $day): null|string
    {
        /** @var null|string $number */
        $number = $this->entityManager->createQueryBuilder()
            ->select('live_member.customParticipantId')
            ->from(LiveVideoMember::class, 'live_member')
            ->innerJoin('live_member.room', 'room')
            ->where('room.competition = :competitionId')
            ->andWhere('live_member.participant = :participantId')
            ->andWhere('live_member.day = :day')
            ->orderBy('live_member.createdAt', 'ASC')
            ->setMaxResults(1)
            ->setParameter('competitionId', strtolower($competitionId))
            ->setParameter('participantId', strtolower($participantId))
            ->setParameter('day', $day, Types::DATE_IMMUTABLE)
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
