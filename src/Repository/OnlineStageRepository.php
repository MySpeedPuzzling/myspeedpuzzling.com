<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use SpeedPuzzling\Web\Entity\OnlineSlide;
use SpeedPuzzling\Web\Entity\OnlineStage;
use SpeedPuzzling\Web\Value\StageKind;

readonly final class OnlineStageRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * The day's stage of that label (null = the day's one stage) and kind (the Stage unless said - every caller from before
     * the Broadcast means it) - found or made under StageLock only: there is no unique index, a NULL label is distinct for
     * Postgres
     */
    public function ofDay(string $competitionId, DateTimeImmutable $day, null|string $label = null, StageKind $kind = StageKind::Stage): null|OnlineStage
    {
        $builder = $this->entityManager->createQueryBuilder()
            ->select('stage')
            ->from(OnlineStage::class, 'stage')
            ->where('stage.competition = :competition')
            ->andWhere('stage.day = :day')
            ->andWhere('stage.kind = :kind')
            ->setParameter('competition', strtolower($competitionId))
            ->setParameter('day', $day->format('Y-m-d'))
            ->setParameter('kind', $kind->value)
            ->orderBy('stage.id')
            ->setMaxResults(1);

        if ($label === null) {
            $builder->andWhere('stage.label IS NULL');
        } else {
            $builder->andWhere('stage.label = :label')->setParameter('label', $label);
        }

        $stage = $builder->getQuery()->getOneOrNullResult();

        return $stage instanceof OnlineStage ? $stage : null;
    }

    /**
     * @return list<OnlineStage>
     */
    public function showingSlide(OnlineSlide $slide): array
    {
        /** @var list<OnlineStage> $stages */
        $stages = $this->entityManager->getRepository(OnlineStage::class)->findBy(['slide' => $slide->id->toString()]);

        return $stages;
    }

    /**
     * @return list<OnlineStage>
     */
    public function ofCompetition(string $competitionId): array
    {
        /** @var list<OnlineStage> $stages */
        $stages = $this->entityManager->getRepository(OnlineStage::class)->findBy(['competition' => strtolower($competitionId)]);

        return $stages;
    }

    public function delete(OnlineStage $stage): void
    {
        $this->entityManager->remove($stage);
    }

    public function save(OnlineStage $stage): void
    {
        $this->entityManager->persist($stage);
    }
}
