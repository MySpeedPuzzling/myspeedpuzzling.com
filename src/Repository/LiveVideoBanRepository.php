<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use Doctrine\ORM\EntityManagerInterface;

use DateTimeImmutable;
use SpeedPuzzling\Web\Entity\LiveVideoBan;

readonly final class LiveVideoBanRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * Whether a ban of the event keeps this participant (or their player) out now
     */
    public function isBanned(string $competitionId, string $participantId, null|string $playerId, DateTimeImmutable $now): bool
    {
        $builder = $this->entityManager->createQueryBuilder()
            ->select('COUNT(ban.id)')
            ->from(LiveVideoBan::class, 'ban')
            ->where('ban.competition = :competitionId')
            ->andWhere('ban.until IS NULL OR ban.until > :now')
            ->setParameter('competitionId', strtolower($competitionId))
            ->setParameter('now', $now);

        if ($playerId === null) {
            $builder->andWhere('ban.participant = :participantId');
        } else {
            $builder->andWhere('ban.participant = :participantId OR ban.player = :playerId')
                ->setParameter('playerId', strtolower($playerId));
        }

        return (int) $builder->setParameter('participantId', strtolower($participantId))->getQuery()->getSingleScalarResult() > 0;
    }

    public function save(LiveVideoBan $ban): void
    {
        $this->entityManager->persist($ban);
    }
}
