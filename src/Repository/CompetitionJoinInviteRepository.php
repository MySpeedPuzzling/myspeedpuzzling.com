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

    public function save(CompetitionJoinInvite $invite): void
    {
        $this->entityManager->persist($invite);
    }
}
