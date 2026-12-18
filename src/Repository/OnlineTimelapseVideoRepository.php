<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\OnlineTimelapseVideo;
use SpeedPuzzling\Web\Exceptions\OnlineTimelapseVideoNotFound;

readonly final class OnlineTimelapseVideoRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @throws OnlineTimelapseVideoNotFound
     */
    public function get(string $videoId): OnlineTimelapseVideo
    {
        if (!Uuid::isValid($videoId)) {
            throw new OnlineTimelapseVideoNotFound();
        }

        return $this->entityManager->find(OnlineTimelapseVideo::class, strtolower($videoId)) ?? throw new OnlineTimelapseVideoNotFound();
    }

    /**
     * The video read from the database and locked for the transaction - null when it is gone (a withdrawal deleted it
     * meanwhile: ForgetOnlineTimelapseVideos waits for this transaction, or this one finds nothing)
     */
    public function findForUpdate(string $videoId): null|OnlineTimelapseVideo
    {
        if (!Uuid::isValid($videoId)) {
            return null;
        }

        return $this->entityManager->find(OnlineTimelapseVideo::class, strtolower($videoId), LockMode::PESSIMISTIC_WRITE);
    }

    /**
     * The run's video, locked for the transaction (the claim) - null when there is none yet
     */
    public function ofRunForUpdate(string $onlineEntryId, int $runStartedAtMs): null|OnlineTimelapseVideo
    {
        if (!Uuid::isValid($onlineEntryId)) {
            return null;
        }

        /** @var null|OnlineTimelapseVideo $video */
        $video = $this->entityManager->createQueryBuilder()
            ->select('video')
            ->from(OnlineTimelapseVideo::class, 'video')
            ->where('video.onlineEntry = :onlineEntryId')
            ->andWhere('video.runStartedAtMs = :run')
            ->setParameter('onlineEntryId', strtolower($onlineEntryId))
            ->setParameter('run', $runStartedAtMs)
            ->getQuery()
            ->setLockMode(LockMode::PESSIMISTIC_WRITE)
            ->getOneOrNullResult();

        return $video;
    }

    public function save(OnlineTimelapseVideo $video): void
    {
        $this->entityManager->persist($video);
    }

    public function delete(OnlineTimelapseVideo $video): void
    {
        $this->entityManager->remove($video);
    }
}
