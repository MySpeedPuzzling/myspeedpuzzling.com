<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues\Ranking;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\League;
use SpeedPuzzling\Web\Entity\LeagueRankingDecision;
use SpeedPuzzling\Web\Entity\LeagueRankingPerson;
use SpeedPuzzling\Web\Entity\LeagueRankingPoint;
use SpeedPuzzling\Web\Exceptions\RankingPeopleNotOne;
use SpeedPuzzling\Web\Exceptions\RankingPersonNotFound;
use SpeedPuzzling\Web\Repository\LeagueRankingRepository;
use SpeedPuzzling\Web\Value\League\Ranking\RankingMatch;

/**
 * What the organiser says about who is who in a ranking (docs/features/leagues/ranking.md "Who is who"): moves the lines
 * and keeps the answer (LeagueRankingDecision), so counting a round again or importing a file again never undoes it.
 * Every check comes before the first change.
 */
readonly final class RankingAnswers
{
    public function __construct(
        private LeagueRankingRepository $repository,
        private RankingPeople $people,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @param array<string, null|string> $answers line id => person id, null = somebody else
     *
     * @throws RankingPersonNotFound
     * @throws RankingPeopleNotOne
     */
    public function answer(League $league, array $answers): void
    {
        $all = $this->repository->points($league);
        $waiting = array_filter($this->repository->pointsByIds($league, array_map(strval(...), array_keys($answers))), static fn (LeagueRankingPoint $line): bool => $line->person === null);
        $people = [];

        foreach ($waiting as $line) {
            $personId = $answers[$line->id->toString()] ?? null;
            $people[$line->id->toString()] = $personId !== null ? $this->repository->person($league, $personId) : null;
        }

        $this->checkOneEach($all, $waiting, $people);

        foreach ($waiting as $line) {
            $person = $people[$line->id->toString()] ?? $this->somebodyNew($league, $line);
            $line->belongsTo($person, RankingMatch::Organiser);
        }

        $this->settled($league, $all, $this->remember($league, $waiting));
    }

    public function confirm(League $league, LeagueRankingPerson $person): void
    {
        $lines = array_values(array_filter($this->repository->pointsOfPerson($person), static fn (LeagueRankingPoint $line): bool => $line->matchedBy === RankingMatch::Name));

        foreach ($lines as $line) {
            $line->belongsTo($person, RankingMatch::Organiser);
        }

        $this->remember($league, $lines);
    }

    /**
     * @throws RankingPeopleNotOne
     */
    public function merge(League $league, LeagueRankingPerson $kept, LeagueRankingPerson $merged): void
    {
        if ($kept === $merged) {
            return;
        }

        if ($kept->player !== null && $merged->player !== null) {
            throw new RankingPeopleNotOne(RankingPeopleNotOne::TWO_ACCOUNTS);
        }

        // The one with the account stays, whichever was asked for - an account never moves between two rows
        if ($merged->player !== null) {
            if ($kept->shownName !== null) {
                $merged->showAs($kept->shownName);
            }

            [$kept, $merged] = [$merged, $kept];
        }

        $all = $this->repository->points($league);
        $theirs = array_values(array_filter($all, static fn (LeagueRankingPoint $line): bool => $line->person === $merged));
        $this->checkOneEach($all, $theirs, array_fill_keys(array_map(static fn (LeagueRankingPoint $line): string => $line->id->toString(), $theirs), $kept));

        foreach ($theirs as $line) {
            $line->belongsTo($kept, RankingMatch::Organiser);
        }

        foreach ($this->repository->decisions($league) as $decision) {
            if ($decision->person === $merged) {
                $decision->meansNow($kept);
            }
        }

        $this->repository->delete($merged);
        $answers = $this->remember($league, $theirs);
        $names = array_values(array_unique(array_map(static fn (LeagueRankingPoint $line): string => $line->nameKey, $theirs)));

        // Nobody else carries the name: it says who it is again
        $others = [];

        foreach ($all as $line) {
            if ($line->person !== null && $line->person !== $kept) {
                $others[$line->nameKey] = true;
            }
        }

        $this->settled($league, $all, $answers, array_values(array_filter($names, static fn (string $nameKey): bool => !isset($others[$nameKey]))));
    }

    /**
     * @param list<string> $pointIds
     */
    public function split(League $league, LeagueRankingPerson $person, array $pointIds): void
    {
        $lines = array_values(array_filter($this->repository->pointsByIds($league, $pointIds), static fn (LeagueRankingPoint $line): bool => $line->person === $person));

        if ($lines === [] || count($lines) === count($this->repository->pointsOfPerson($person))) {
            return;
        }

        // Their account goes with the lines it came with
        $accountLines = array_filter($lines, static fn (LeagueRankingPoint $line): bool => $person->player !== null && ($line->entry?->participant->player ?? $line->importedPlayer) === $person->player);

        if ($accountLines !== []) {
            throw new RankingPeopleNotOne(RankingPeopleNotOne::TWO_ACCOUNTS);
        }

        $new = new LeagueRankingPerson(Uuid::uuid7(), $league, $lines[0]->name, $this->clock->now());
        $this->repository->save($new);

        foreach ($lines as $line) {
            $line->belongsTo($new, RankingMatch::Organiser);
        }

        $this->settled($league, $this->repository->points($league), $this->remember($league, $lines));
    }

    /**
     * Two people of one event stay two, whoever says what.
     *
     * @param list<LeagueRankingPoint> $all
     * @param array<array-key, LeagueRankingPoint> $moving
     * @param array<string, null|LeagueRankingPerson> $people line id => the person it is to go to, null = a new one
     *
     * @throws RankingPeopleNotOne
     */
    private function checkOneEach(array $all, array $moving, array $people): void
    {
        $evidence = $this->people->evidence([...$all, ...array_values($moving)]);
        $whoIsWho = new RankingWhoIsWho();
        $moves = [];

        foreach ($moving as $line) {
            $moves[$line->id->toString()] = true;
        }

        foreach ($all as $line) {
            if ($line->person !== null && !isset($moves[$line->id->toString()])) {
                $whoIsWho->addPerson($line->person->id->toString(), $line->person->player?->id->toString());
                $whoIsWho->belongs($line->person->id->toString(), $evidence[$line->id->toString()]);
            }
        }

        foreach ($moving as $line) {
            $person = $people[$line->id->toString()] ?? null;

            if ($person === null) {
                continue;
            }

            $personId = $person->id->toString();
            $known = $evidence[$line->id->toString()];
            $whoIsWho->addPerson($personId, $person->player?->id->toString());

            if ($whoIsWho->isSomebodyElse($personId, $known)) {
                throw new RankingPeopleNotOne($known->playerId !== null && $person->player !== null && $person->player->id->toString() !== $known->playerId ? RankingPeopleNotOne::TWO_ACCOUNTS : RankingPeopleNotOne::SAME_EVENT);
            }

            $whoIsWho->belongs($personId, $known);
        }
    }

    private function somebodyNew(League $league, LeagueRankingPoint $line): LeagueRankingPerson
    {
        $person = new LeagueRankingPerson(Uuid::uuid7(), $league, $line->name, $this->clock->now());
        $this->repository->save($person);

        return $person;
    }

    /**
     * The answer under the line itself, and - for the events to come - under its name while it means one person.
     *
     * @param array<array-key, LeagueRankingPoint> $lines
     *
     * @return array<string, LeagueRankingPerson> scope => person, what was remembered
     */
    private function remember(League $league, array $lines): array
    {
        if ($lines === []) {
            return [];
        }

        $decisions = $this->repository->decisions($league);
        $evidence = $this->people->evidence(array_values($lines));
        $answers = [];
        $names = [];

        foreach ($lines as $line) {
            $known = $evidence[$line->id->toString()];
            $person = $line->person;
            assert($person !== null);
            $answers[$known->scope] = $person;
            $names[$line->nameKey][$person->id->toString()] = $person;
        }

        foreach ($names as $nameKey => $people) {
            if (count($people) === 1) {
                $answers[RankingWhoIsWho::nameScope((string) $nameKey)] = array_values($people)[0];
            }
        }

        foreach ($answers as $scope => $person) {
            $decision = $decisions[$scope] ?? null;

            if ($decision !== null) {
                $decision->meansNow($person);
            } else {
                $this->repository->save(new LeagueRankingDecision(Uuid::uuid7(), $league, $scope, $person));
            }
        }

        return $answers;
    }

    /**
     * @param list<LeagueRankingPoint> $lines
     * @param array<string, LeagueRankingPerson> $answers scope => person
     * @param list<string> $oneAgain name keys
     */
    private function settled(League $league, array $lines, array $answers, array $oneAgain = []): void
    {
        $this->people->settle($league, $lines, [], $oneAgain, $answers);
        $league->rankingChanged($this->clock->now());
    }
}
