<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use Doctrine\ORM\EntityManagerInterface;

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
     * Every participant of these people at RealtimeKit in the event's rooms
     *
     * @param list<string> $customParticipantIds
     * @return list<LiveVideoMember>
     */
    public function ofCompetition(string $competitionId, array $customParticipantIds): array
    {
        if ($customParticipantIds === []) {
            return [];
        }

        /** @var list<LiveVideoMember> $members */
        $members = $this->entityManager->createQueryBuilder()
            ->select('live_member', 'room')
            ->from(LiveVideoMember::class, 'live_member')
            ->innerJoin('live_member.room', 'room')
            ->where('room.competition = :competitionId')
            ->andWhere('live_member.customParticipantId IN (:ids)')
            ->setParameter('competitionId', strtolower($competitionId))
            ->setParameter('ids', $customParticipantIds)
            ->getQuery()
            ->getResult();

        return $members;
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
