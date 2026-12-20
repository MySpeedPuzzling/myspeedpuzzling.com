<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\OnlineAdvanceRun;
use SpeedPuzzling\Web\Entity\OnlineEntryMedia;
use SpeedPuzzling\Web\Entity\OnlineMediaCheck;
use SpeedPuzzling\Web\Exceptions\OnlineEntryMediaNotFound;
use SpeedPuzzling\Web\Value\OnlineFinishCheckVerdict;
use SpeedPuzzling\Web\Value\OnlineMediaKind;

readonly final class OnlineEntryMediaRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @throws OnlineEntryMediaNotFound
     */
    public function get(string $mediaId): OnlineEntryMedia
    {
        if (!Uuid::isValid($mediaId)) {
            throw new OnlineEntryMediaNotFound();
        }

        $media = $this->entityManager->find(OnlineEntryMedia::class, $mediaId);

        return $media ?? throw new OnlineEntryMediaNotFound();
    }

    /**
     * The entry's latest object of a kind the server verified, taken at or before a moment (the empty mat a finish photo
     * is compared with - the completeness check, OnlineCvInputs)
     */
    public function latestVerified(string $onlineEntryId, OnlineMediaKind $kind, int $takenUntilMs): null|OnlineEntryMedia
    {
        if (!Uuid::isValid($onlineEntryId)) {
            return null;
        }

        $media = $this->entityManager->createQueryBuilder()
            ->select('media')
            ->from(OnlineEntryMedia::class, 'media')
            ->where('media.onlineEntry = :onlineEntryId')
            ->andWhere('media.advanceRun IS NULL')
            ->andWhere('media.kind = :kind')
            ->andWhere('media.verifiedBytes IS NOT NULL')
            ->andWhere('media.takenMs <= :takenUntilMs')
            ->setParameter('onlineEntryId', strtolower($onlineEntryId))
            ->setParameter('kind', $kind)
            ->setParameter('takenUntilMs', $takenUntilMs)
            ->orderBy('media.takenMs', 'DESC')
            ->addOrderBy('media.id', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return $media instanceof OnlineEntryMedia ? $media : null;
    }

    /**
     * The entry's verified finish stills taken between two moments (epoch ms) - bursts, button and end photos, the
     * candidates of the result's photo (OnlineResultPhotoPick)
     *
     * @return list<OnlineEntryMedia>
     */
    public function finishStillsBetween(string $onlineEntryId, int $fromMs, int $toMs): array
    {
        if (!Uuid::isValid($onlineEntryId)) {
            return [];
        }

        /** @var list<OnlineEntryMedia> $media */
        $media = $this->entityManager->createQueryBuilder()
            ->select('media')
            ->from(OnlineEntryMedia::class, 'media')
            ->where('media.onlineEntry = :onlineEntryId')
            ->andWhere('media.advanceRun IS NULL')
            ->andWhere('media.kind IN (:kinds)')
            ->andWhere('media.verifiedBytes IS NOT NULL')
            ->andWhere('media.takenMs BETWEEN :fromMs AND :toMs')
            ->setParameter('onlineEntryId', strtolower($onlineEntryId))
            ->setParameter('kinds', [OnlineMediaKind::Burst->value, OnlineMediaKind::Button->value, OnlineMediaKind::End->value])
            ->setParameter('fromMs', $fromMs)
            ->setParameter('toMs', $toMs)
            ->orderBy('media.takenMs', 'ASC')
            ->addOrderBy('media.id', 'ASC')
            ->getQuery()
            ->getResult();

        return $media;
    }

    /**
     * The verified finish photos (`candidate`, `button`, `end`) of a round, by the moment they were taken - those without
     * a verdict of the completeness check only (none yet, or only a failed check), unless every one is asked for
     *
     * @return list<string>
     */
    public function finishPhotoIdsOfRound(string $roundId, bool $withoutVerdictOnly): array
    {
        if (!Uuid::isValid($roundId)) {
            return [];
        }

        $query = $this->entityManager->createQueryBuilder()
            ->select('media.id')
            ->from(OnlineEntryMedia::class, 'media')
            ->innerJoin('media.onlineEntry', 'onlineEntry')
            ->innerJoin('onlineEntry.entry', 'entry')
            ->where('entry.round = :roundId')
            ->andWhere('media.advanceRun IS NULL')
            ->andWhere('media.kind IN (:kinds)')
            ->andWhere('media.verifiedBytes IS NOT NULL')
            ->setParameter('roundId', strtolower($roundId))
            ->setParameter('kinds', array_values(array_filter(OnlineMediaKind::cases(), static fn (OnlineMediaKind $kind): bool => $kind->isFinishPhoto())))
            ->orderBy('media.takenMs', 'ASC')
            ->addOrderBy('media.id', 'ASC');

        if ($withoutVerdictOnly) {
            $query->andWhere(sprintf(
                'NOT EXISTS (SELECT mediaCheck.id FROM %s mediaCheck WHERE mediaCheck.media = media AND mediaCheck.verdict <> :failed)',
                OnlineMediaCheck::class,
            ))->setParameter('failed', OnlineFinishCheckVerdict::Failed);
        }

        /** @var list<array{id: \Ramsey\Uuid\UuidInterface|string}> $rows */
        $rows = $query->getQuery()->getArrayResult();

        return array_map(static fn (array $row): string => is_string($row['id']) ? $row['id'] : $row['id']->toString(), $rows);
    }

    /**
     * Every picture of a solve recorded in advance (venue-parts.md §7), by the moment it was taken - for the hosts' check,
     * the release and the person's own page only
     *
     * @return list<OnlineEntryMedia>
     */
    public function ofAdvanceRun(string $runId): array
    {
        if (!Uuid::isValid($runId)) {
            return [];
        }

        return $this->entityManager->getRepository(OnlineEntryMedia::class)->findBy(
            ['advanceRun' => strtolower($runId)],
            ['takenMs' => 'ASC', 'id' => 'ASC'],
        );
    }

    /**
     * The picture of the closed box with the run's code that the phone has uploaded - one made before the code was renewed
     * proves nothing
     */
    public function boxPictureOf(OnlineAdvanceRun $run): null|OnlineEntryMedia
    {
        $latest = null;

        foreach ($this->ofAdvanceRun($run->id->toString()) as $media) {
            if ($media->kind === OnlineMediaKind::Start && $media->uploadedAtMs !== null && $media->abandonedAt === null && $media->createdAt >= $run->codeMadeAt) {
                $latest = $media;
            }
        }

        return $latest;
    }

    public function save(OnlineEntryMedia $media): void
    {
        $this->entityManager->persist($media);
    }

    public function delete(OnlineEntryMedia $media): void
    {
        $this->entityManager->remove($media);
    }
}
