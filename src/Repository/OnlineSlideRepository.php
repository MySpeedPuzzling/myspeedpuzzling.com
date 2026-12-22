<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\OnlineSlide;

readonly final class OnlineSlideRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * How many slides the event's deck has - one COUNT, nothing loaded
     */
    public function countOf(string $competitionId): int
    {
        return $this->entityManager->getRepository(OnlineSlide::class)->count(['competition' => strtolower($competitionId)]);
    }

    /**
     * The event's deck, in its order
     *
     * @return list<OnlineSlide>
     */
    public function ofCompetition(string $competitionId): array
    {
        /** @var list<OnlineSlide> $slides */
        $slides = $this->entityManager->getRepository(OnlineSlide::class)->findBy(
            ['competition' => strtolower($competitionId)],
            ['position' => 'ASC', 'addedAt' => 'ASC'],
        );

        return $slides;
    }

    /**
     * A slide of that event - null for an unknown id or another event's slide
     */
    public function ofCompetitionById(string $competitionId, string $slideId): null|OnlineSlide
    {
        if (Uuid::isValid($slideId) === false) {
            return null;
        }

        $slide = $this->entityManager->find(OnlineSlide::class, $slideId);

        return $slide !== null && strtolower($slide->competition->id->toString()) === strtolower($competitionId) ? $slide : null;
    }

    /**
     * A slide of any event - who owns an id (a client-chosen id another event has is refused, never a key clash)
     */
    public function byId(string $slideId): null|OnlineSlide
    {
        return Uuid::isValid($slideId) ? $this->entityManager->find(OnlineSlide::class, $slideId) : null;
    }

    public function save(OnlineSlide $slide): void
    {
        $this->entityManager->persist($slide);
    }

    public function delete(OnlineSlide $slide): void
    {
        $this->entityManager->remove($slide);
    }
}
