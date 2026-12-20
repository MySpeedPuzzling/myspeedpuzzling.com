<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use SpeedPuzzling\Web\Entity\OnlineLoungeCamera;

readonly final class OnlineLoungeCameraRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function of(string $scope, string $participantId): null|OnlineLoungeCamera
    {
        return $this->entityManager->getRepository(OnlineLoungeCamera::class)->findOneBy([
            'scope' => strtolower($scope),
            'participant' => strtolower($participantId),
        ]);
    }

    /**
     * Every camera row of a lounge (shown and stopped), the first shown first - **as the database has them now**: the rows
     * this request holds from an earlier read are read over (LoungeVenue asks twice in one request, and its answer is
     * everybody's - SharedAnswers). So never for a row with a change that is not saved yet
     *
     * @return list<OnlineLoungeCamera>
     */
    public function allOf(string $scope): array
    {
        /** @var list<OnlineLoungeCamera> $cameras */
        $cameras = $this->entityManager->createQueryBuilder()
            ->select('camera')
            ->from(OnlineLoungeCamera::class, 'camera')
            ->where('camera.scope = :scope')
            ->orderBy('camera.shownAt')
            ->addOrderBy('camera.id')
            ->setParameter('scope', strtolower($scope))
            ->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->getResult();

        return $cameras;
    }

    /**
     * Every camera row of these participants in the event's lounges - a person taken out
     *
     * @param list<string> $participantIds
     * @return list<OnlineLoungeCamera>
     */
    public function ofParticipants(string $competitionId, array $participantIds): array
    {
        if ($participantIds === []) {
            return [];
        }

        /** @var list<OnlineLoungeCamera> $cameras */
        $cameras = $this->entityManager->createQueryBuilder()
            ->select('camera')
            ->from(OnlineLoungeCamera::class, 'camera')
            ->where('camera.competition = :competitionId')
            ->andWhere('camera.participant IN (:participantIds)')
            ->setParameter('competitionId', strtolower($competitionId))
            ->setParameter('participantIds', array_map(strtolower(...), $participantIds))
            ->getQuery()
            ->getResult();

        return $cameras;
    }

    /**
     * The prune: a lounge closes hours after its last round, so a row older than `$before` belongs to a lounge long
     * gone - a bulk statement on purpose (PruneOnlineMessagesHandler, never one by one)
     */
    public function deleteShownBefore(DateTimeImmutable $before): int
    {
        return (int) $this->entityManager->createQueryBuilder()
            ->delete(OnlineLoungeCamera::class, 'camera')
            ->where('camera.shownAt < :before')
            ->setParameter('before', $before)
            ->getQuery()
            ->execute();
    }

    public function save(OnlineLoungeCamera $camera): void
    {
        $this->entityManager->persist($camera);
    }

    public function delete(OnlineLoungeCamera $camera): void
    {
        $this->entityManager->remove($camera);
    }
}
