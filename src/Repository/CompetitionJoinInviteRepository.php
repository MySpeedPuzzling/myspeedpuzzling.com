<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\CompetitionJoinInvite;
use SpeedPuzzling\Web\Exceptions\CompetitionJoinInviteNotFound;

/**
 * The join link's co-puzzler picks (CompetitionJoinInvite, docs/features/online-competitions/join-link.md D5)
 */
readonly final class CompetitionJoinInviteRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @throws CompetitionJoinInviteNotFound
     */
    public function get(string $inviteId): CompetitionJoinInvite
    {
        if (!Uuid::isValid($inviteId)) {
            throw new CompetitionJoinInviteNotFound();
        }

        $invite = $this->entityManager->find(CompetitionJoinInvite::class, $inviteId);

        if ($invite === null) {
            throw new CompetitionJoinInviteNotFound();
        }

        return $invite;
    }

    /**
     * @return list<CompetitionJoinInvite> the picks made for one member row, oldest first
     */
    public function ofParticipantRound(string $participantRoundId): array
    {
        if (!Uuid::isValid($participantRoundId)) {
            return [];
        }

        /** @var list<CompetitionJoinInvite> $invites */
        $invites = $this->entityManager->getRepository(CompetitionJoinInvite::class)->findBy(
            ['participantRound' => strtolower($participantRoundId)],
            ['createdAt' => 'ASC'],
        );

        return $invites;
    }

    /**
     * The newest invite of this player for a member row (the invite page's lookup: its URL names the member's
     * participant, the signed-in player is the other half - nobody else's invite is ever found)
     */
    public function findForPlayer(string $memberParticipantId, string $playerId): null|CompetitionJoinInvite
    {
        if (!Uuid::isValid($memberParticipantId) || !Uuid::isValid($playerId)) {
            return null;
        }

        /** @var null|CompetitionJoinInvite $invite */
        $invite = $this->entityManager->createQueryBuilder()
            ->select('invite')
            ->from(CompetitionJoinInvite::class, 'invite')
            ->innerJoin('invite.participantRound', 'entry')
            ->where('entry.participant = :participantId')
            ->andWhere('invite.invitedPlayer = :playerId')
            ->setParameter('participantId', strtolower($memberParticipantId))
            ->setParameter('playerId', strtolower($playerId))
            ->orderBy('invite.createdAt', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return $invite;
    }

    public function save(CompetitionJoinInvite $invite): void
    {
        $this->entityManager->persist($invite);
    }
}
