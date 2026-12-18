<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Repository;

use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\CompetitionParticipantRound;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Entity\League;
use SpeedPuzzling\Web\Entity\LeagueRankingDecision;
use SpeedPuzzling\Web\Entity\LeagueRankingEventPair;
use SpeedPuzzling\Web\Entity\LeagueRankingImport;
use SpeedPuzzling\Web\Entity\LeagueRankingLeftOutRound;
use SpeedPuzzling\Web\Entity\LeagueRankingPerson;
use SpeedPuzzling\Web\Entity\LeagueRankingPoint;
use SpeedPuzzling\Web\Entity\LeagueRankingSharedName;
use SpeedPuzzling\Web\Entity\LeagueRankingTakenOut;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Exceptions\LeagueNotFound;
use SpeedPuzzling\Web\Exceptions\RankingPairNotFound;
use SpeedPuzzling\Web\Exceptions\RankingPersonNotFound;
use SpeedPuzzling\Web\Results\League\Ranking\RankingPairFound;

/**
 * Everything a ranking over time keeps under its league (docs/features/leagues/ranking.md): people, lines of points,
 * imports, the rounds left out and the organiser's answers about who is who.
 */
readonly final class LeagueRankingRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private LeagueRepository $leagueRepository,
    ) {
    }

    /**
     * @throws LeagueNotFound also for a season
     */
    public function ranking(string $leagueId): League
    {
        $league = $this->leagueRepository->get($leagueId);

        return $league->isRanking() ? $league : throw new LeagueNotFound();
    }

    /**
     * @throws RankingPersonNotFound
     */
    public function person(League $league, string $personId): LeagueRankingPerson
    {
        $person = Uuid::isValid($personId) ? $this->entityManager->find(LeagueRankingPerson::class, $personId) : null;

        return $person !== null && $person->league === $league ? $person : throw new RankingPersonNotFound();
    }

    public function personOfPlayer(League $league, Player $player): null|LeagueRankingPerson
    {
        return $this->entityManager->getRepository(LeagueRankingPerson::class)->findOneBy(['league' => $league, 'player' => $player]);
    }

    /**
     * @return array<string, LeagueRankingPerson> id => person
     */
    public function people(League $league): array
    {
        $people = [];

        foreach ($this->entityManager->getRepository(LeagueRankingPerson::class)->findBy(['league' => $league], ['id' => 'ASC']) as $person) {
            $people[$person->id->toString()] = $person;
        }

        return $people;
    }

    /**
     * @return list<LeagueRankingPerson> in every ranking
     */
    public function peopleOfPlayer(Player $player): array
    {
        return $this->entityManager->getRepository(LeagueRankingPerson::class)->findBy(['player' => $player]);
    }

    /**
     * @return list<LeagueRankingPoint> every line with its person; its round and entry are references, only their ids are read
     */
    public function points(League $league): array
    {
        /** @var list<LeagueRankingPoint> $points */
        $points = $this->entityManager->createQueryBuilder()
            ->select('point', 'person', 'import')
            ->from(LeagueRankingPoint::class, 'point')
            ->leftJoin('point.person', 'person')
            ->leftJoin('point.import', 'import')
            ->where('point.league = :league')
            ->setParameter('league', $league)
            ->orderBy('point.day')
            ->addOrderBy('point.id')
            ->getQuery()
            ->getResult();

        return $points;
    }

    /**
     * @param list<string> $ids ids of another ranking are left out
     *
     * @return list<LeagueRankingPoint>
     */
    public function pointsByIds(League $league, array $ids): array
    {
        $ids = array_values(array_filter($ids, Uuid::isValid(...)));

        return $ids === [] ? [] : $this->entityManager->getRepository(LeagueRankingPoint::class)->findBy(['id' => $ids, 'league' => $league], ['day' => 'ASC', 'id' => 'ASC']);
    }

    /**
     * @return list<LeagueRankingPoint>
     */
    public function pointsOfPerson(LeagueRankingPerson $person): array
    {
        return $this->entityManager->getRepository(LeagueRankingPoint::class)->findBy(['person' => $person], ['day' => 'ASC', 'id' => 'ASC']);
    }

    /**
     * @return list<LeagueRankingPoint>
     */
    public function pointsOfImport(LeagueRankingImport $import): array
    {
        return $this->entityManager->getRepository(LeagueRankingPoint::class)->findBy(['import' => $import]);
    }

    /**
     * What a line points to, known to exist from the read it was made of - a reference, so a ranking of thousands of
     * results is counted without loading each of them.
     *
     * @template T of CompetitionRound|CompetitionParticipantRound|Player
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    public function reference(string $class, string $id): object
    {
        return $this->entityManager->getReference($class, Uuid::fromString($id)) ?? throw new \LogicException($class . ' ' . $id . ' is gone');
    }

    public function import(League $league, string $importId): null|LeagueRankingImport
    {
        $import = Uuid::isValid($importId) ? $this->entityManager->find(LeagueRankingImport::class, $importId) : null;

        return $import !== null && $import->league === $league ? $import : null;
    }

    /**
     * @return list<LeagueRankingImport> the newest first
     */
    public function imports(League $league): array
    {
        return $this->entityManager->getRepository(LeagueRankingImport::class)->findBy(['league' => $league], ['importedAt' => 'DESC', 'id' => 'DESC']);
    }

    /**
     * @return list<LeagueRankingLeftOutRound>
     */
    public function leftOutRounds(League $league): array
    {
        return $this->entityManager->getRepository(LeagueRankingLeftOutRound::class)->findBy(['league' => $league]);
    }

    /**
     * @return array<string, LeagueRankingDecision> scope => decision
     */
    public function decisions(League $league): array
    {
        $decisions = [];

        foreach ($this->entityManager->getRepository(LeagueRankingDecision::class)->findBy(['league' => $league]) as $decision) {
            $decisions[$decision->scope] = $decision;
        }

        return $decisions;
    }

    /**
     * @return array<string, LeagueRankingSharedName> name key => row
     */
    public function sharedNames(League $league): array
    {
        $names = [];

        foreach ($this->entityManager->getRepository(LeagueRankingSharedName::class)->findBy(['league' => $league]) as $name) {
            $names[$name->nameKey] = $name;
        }

        return $names;
    }

    /**
     * @return array<string, LeagueRankingEventPair> RankingPairFound::key() => pair
     */
    public function eventPairs(League $league): array
    {
        $pairs = [];

        foreach ($this->entityManager->getRepository(LeagueRankingEventPair::class)->findBy(['league' => $league], ['id' => 'ASC']) as $pair) {
            $pairs[RankingPairFound::keyOf($pair->broughtKey, $pair->otherKey)] = $pair;
        }

        return $pairs;
    }

    /**
     * @throws RankingPairNotFound
     */
    public function eventPair(League $league, string $pairId): LeagueRankingEventPair
    {
        $pair = Uuid::isValid($pairId) ? $this->entityManager->find(LeagueRankingEventPair::class, $pairId) : null;

        return $pair !== null && $pair->league === $league ? $pair : throw new RankingPairNotFound();
    }

    /**
     * @return list<LeagueRankingTakenOut> by name
     */
    public function takenOut(League $league): array
    {
        return $this->entityManager->getRepository(LeagueRankingTakenOut::class)->findBy(['league' => $league], ['name' => 'ASC', 'id' => 'ASC']);
    }

    public function save(LeagueRankingPerson|LeagueRankingPoint|LeagueRankingImport|LeagueRankingLeftOutRound|LeagueRankingDecision|LeagueRankingSharedName|LeagueRankingEventPair|LeagueRankingTakenOut $entity): void
    {
        $this->entityManager->persist($entity);
    }

    public function delete(LeagueRankingPerson|LeagueRankingPoint|LeagueRankingImport|LeagueRankingLeftOutRound|LeagueRankingDecision|LeagueRankingSharedName|LeagueRankingEventPair|LeagueRankingTakenOut $entity): void
    {
        $this->entityManager->remove($entity);
    }
}
