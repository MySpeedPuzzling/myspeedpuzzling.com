<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Entity\Stopwatch;
use SpeedPuzzling\Web\Entity\StopwatchPerson;

readonly final class StopwatchPersonRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function find(string $personId): null|StopwatchPerson
    {
        return Uuid::isValid($personId) ? $this->entityManager->find(StopwatchPerson::class, $personId) : null;
    }

    /**
     * Read again once the row of the stopwatch is taken: what was read before may be older than what it waited for
     */
    public function findAsItIsNow(StopwatchPerson $person): null|StopwatchPerson
    {
        $this->entityManager->detach($person);

        return $this->find($person->id->toString());
    }

    /**
     * Everybody, also who is gone (StopwatchPerson::isGone()). What a list shows: GetStopwatchPeople
     *
     * @return list<StopwatchPerson>
     */
    public function withThoseGone(Stopwatch $stopwatch): array
    {
        return $this->entityManager->getRepository(StopwatchPerson::class)->findBy(['stopwatch' => $stopwatch], ['position' => 'ASC']);
    }

    /**
     * This player's row, also when they are gone (StopwatchPerson::isGone())
     */
    public function ofPlayerAlsoGone(Stopwatch $stopwatch, Player $player): null|StopwatchPerson
    {
        return $this->entityManager->getRepository(StopwatchPerson::class)->findOneBy(['stopwatch' => $stopwatch, 'player' => $player]);
    }

    /**
     * Whose clock this is in a stopwatch where everybody has their own, also of somebody who is gone. Ask
     * Stopwatch::hasCommonStart() first: any other stopwatch is nobody's
     */
    public function withClock(Stopwatch $own): null|StopwatchPerson
    {
        return $this->entityManager->getRepository(StopwatchPerson::class)->findOneBy(['ownStopwatch' => $own]);
    }

    public function save(StopwatchPerson $person): void
    {
        $this->entityManager->persist($person);
    }

    public function delete(StopwatchPerson $person): void
    {
        $this->entityManager->remove($person);
    }
}
