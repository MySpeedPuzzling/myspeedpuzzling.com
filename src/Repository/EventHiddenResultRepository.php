<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use Doctrine\ORM\EntityManagerInterface;
use SpeedPuzzling\Web\Entity\Competition;
use SpeedPuzzling\Web\Entity\EventHiddenResult;
use SpeedPuzzling\Web\Entity\PuzzleSolvingTime;

/**
 * Write side of the finishes an organiser team hid from its event's Community photos (docs/features/galleries.md §2.2).
 * Removing a hide never touches the result.
 */
readonly final class EventHiddenResultRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function findOne(Competition $competition, PuzzleSolvingTime $result): null|EventHiddenResult
    {
        return $this->entityManager->getRepository(EventHiddenResult::class)->findOneBy([
            'competition' => $competition,
            'puzzleSolvingTime' => $result,
        ]);
    }

    /**
     * Every hide, of any event, of these results
     *
     * @param list<PuzzleSolvingTime> $results
     * @return list<EventHiddenResult>
     */
    public function ofResults(array $results): array
    {
        if ($results === []) {
            return [];
        }

        /** @var list<EventHiddenResult> $hides */
        $hides = $this->entityManager->createQueryBuilder()
            ->select('hide')
            ->from(EventHiddenResult::class, 'hide')
            ->where('hide.puzzleSolvingTime IN (:results)')
            ->setParameter('results', $results)
            ->getQuery()
            ->getResult();

        return $hides;
    }

    public function save(EventHiddenResult $hidden): void
    {
        $this->entityManager->persist($hidden);
    }

    public function delete(EventHiddenResult $hidden): void
    {
        $this->entityManager->remove($hidden);
    }
}
