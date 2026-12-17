<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues\Ranking;

use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\League;
use SpeedPuzzling\Web\Entity\LeagueRankingDecision;
use SpeedPuzzling\Web\Entity\LeagueRankingPerson;
use SpeedPuzzling\Web\Entity\LeagueRankingPoint;
use SpeedPuzzling\Web\Entity\Player;
use SpeedPuzzling\Web\Exceptions\RankingPeopleNotOne;
use SpeedPuzzling\Web\Exceptions\RankingPersonNotFound;
use SpeedPuzzling\Web\Repository\LeagueRankingRepository;
use SpeedPuzzling\Web\Value\League\Ranking\RankingMatch;

/**
 * What the organiser says about who is who in a ranking (docs/features/leagues/ranking.md "Who is who"): moves the lines
 * and keeps the answer (LeagueRankingDecision) - for every line of everybody it was about, also the ones that stay where
 * they are: whichever of them is made again finds its person again. So counting a round again, publishing it again or
 * importing a list again never undoes it. Every check comes before the first change.
 */
readonly final class RankingAnswers
{
    public function __construct(
        private LeagueRankingRepository $repository,
        private RankingPeople $people,
        private RankingKnownLines $knownLines,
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
        $about = [];

        foreach ($waiting as $line) {
            $likely = $line->likelyPerson;
            $person = $people[$line->id->toString()] ?? $this->somebodyNew($league, $line);
            $line->belongsTo($person, RankingMatch::Organiser);
            $about[] = $person;

            // "Somebody else" than them says something about them too
            if ($likely !== null && $likely !== $person) {
                $about[] = $likely;
            }
        }

        $this->settled($league, $all, $this->remember($league, $all, $about));
    }

    public function confirm(League $league, LeagueRankingPerson $person): void
    {
        $all = $this->repository->points($league);

        foreach ($all as $line) {
            if ($line->person === $person && $line->matchedBy === RankingMatch::Name) {
                $line->belongsTo($person, RankingMatch::Organiser);
            }
        }

        $this->settled($league, $all, $this->remember($league, $all, [$person]));
    }

    public function name(League $league, LeagueRankingPerson $person, null|string $shownName): void
    {
        $person->showAs($shownName);
        $this->remember($league, $this->repository->points($league), [$person]);
        $league->rankingChanged($this->clock->now());
    }

    public function account(League $league, LeagueRankingPerson $person, Player $player): void
    {
        $person->linkAccount($player, byOrganiser: true);
        $all = $this->repository->points($league);
        $this->settled($league, $all, $this->remember($league, $all, [$person]));
    }

    /**
     * Two people who may be one (a line of the first points to the second as `likelyPerson`): they are two, says the
     * organiser. Whom the line belongs to holds from now on.
     */
    public function apart(League $league, LeagueRankingPerson $person, LeagueRankingPerson $other): void
    {
        $all = $this->repository->points($league);

        foreach ($all as $line) {
            if ($line->person === $person && $line->likelyPerson === $other) {
                $line->maybeAlso(null);
            }
        }

        $this->settled($league, $all, $this->remember($league, $all, [$person, $other]));
    }

    /**
     * @return LeagueRankingPerson the one that stays: the one with the account, whichever was asked for - an account never
     *     moves between two rows
     *
     * @throws RankingPeopleNotOne
     */
    public function merge(League $league, LeagueRankingPerson $kept, LeagueRankingPerson $merged): LeagueRankingPerson
    {
        if ($kept === $merged) {
            return $kept;
        }

        if ($kept->player !== null && $merged->player !== null) {
            throw new RankingPeopleNotOne(RankingPeopleNotOne::TWO_ACCOUNTS);
        }

        $shownName = $kept->shownName ?? $merged->shownName;

        if ($merged->player !== null) {
            [$kept, $merged] = [$merged, $kept];
        }

        $all = $this->repository->points($league);
        $theirs = array_values(array_filter($all, static fn (LeagueRankingPoint $line): bool => $line->person === $merged));
        $this->checkOneEach($all, $theirs, array_fill_keys(array_map(static fn (LeagueRankingPoint $line): string => $line->id->toString(), $theirs), $kept));
        $kept->showAs($shownName);

        foreach ($all as $line) {
            if ($line->person === $merged) {
                $line->belongsTo($kept, RankingMatch::Organiser);
            }

            if ($line->likelyPerson === $merged) {
                $line->maybeAlso($line->person === $kept ? null : $kept);
            } elseif ($line->person === $kept && $line->likelyPerson === $kept) {
                $line->maybeAlso(null);
            }
        }

        foreach ($this->repository->decisions($league) as $decision) {
            if ($decision->person === $merged) {
                $decision->meansNow($kept);
            }
        }

        $this->repository->delete($merged);
        $answers = $this->remember($league, $all, [$kept]);
        $names = [];
        $others = [];

        foreach ($all as $line) {
            if ($line->person === $kept) {
                $names[$line->nameKey] = true;
            } elseif ($line->person !== null) {
                $others[$line->nameKey] = true;
            }
        }

        // Nobody else carries the name: it says who it is again
        $this->settled($league, $all, $answers, array_map(strval(...), array_keys(array_diff_key($names, $others))));

        return $kept;
    }

    /**
     * @param list<string> $pointIds
     *
     * @throws RankingPeopleNotOne
     */
    public function split(League $league, LeagueRankingPerson $person, array $pointIds): void
    {
        $all = $this->repository->points($league);
        $wanted = array_fill_keys(array_map(strtolower(...), $pointIds), true);
        $theirs = array_filter($all, static fn (LeagueRankingPoint $line): bool => $line->person === $person);
        $lines = array_values(array_filter($theirs, static fn (LeagueRankingPoint $line): bool => isset($wanted[$line->id->toString()])));

        if ($lines === [] || count($lines) === count($theirs)) {
            return;
        }

        // Their account goes with the lines it came with
        if ($person->player !== null) {
            $evidence = $this->knownLines->evidence($lines);

            foreach ($lines as $line) {
                if (($evidence[$line->id->toString()]->playerId ?? null) === $person->player->id->toString()) {
                    throw new RankingPeopleNotOne(RankingPeopleNotOne::TWO_ACCOUNTS);
                }
            }
        }

        $new = $this->somebodyNew($league, $lines[0]);

        foreach ($lines as $line) {
            $line->belongsTo($new, RankingMatch::Organiser);
        }

        $this->settled($league, $all, $this->remember($league, $all, [$person, $new]));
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
        $evidence = $this->knownLines->evidence($all);
        $whoIsWho = new RankingWhoIsWho();
        $moves = [];

        foreach ($moving as $line) {
            $moves[$line->id->toString()] = true;
        }

        foreach ($all as $line) {
            if ($line->person !== null && !isset($moves[$line->id->toString()]) && isset($evidence[$line->id->toString()])) {
                $whoIsWho->addPerson($line->person->id->toString(), $line->person->player?->id->toString());
                $whoIsWho->belongs($line->person->id->toString(), $evidence[$line->id->toString()]);
            }
        }

        foreach ($moving as $line) {
            $person = $people[$line->id->toString()] ?? null;
            $known = $evidence[$line->id->toString()] ?? null;

            if ($person === null || $known === null) {
                continue;
            }

            $personId = $person->id->toString();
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
     * The answer under each line of these people, and - for the events to come - under their names while a name means one
     * person here.
     *
     * @param list<LeagueRankingPoint> $all
     * @param list<LeagueRankingPerson> $about
     *
     * @return array<string, LeagueRankingPerson> scope => person, what was remembered
     */
    private function remember(League $league, array $all, array $about): array
    {
        $decisions = $this->repository->decisions($league);
        $evidence = $this->knownLines->evidence($all);
        $answers = [];
        $names = [];

        foreach ($all as $line) {
            $person = $line->person;

            if ($person === null) {
                continue;
            }

            $names[$line->nameKey][$person->id->toString()] = $person;

            $known = $evidence[$line->id->toString()] ?? null;

            if ($known !== null && in_array($person, $about, true)) {
                $answers[$known->scope] = $person;
            }
        }

        foreach ($names as $nameKey => $people) {
            if (!array_any($people, static fn (LeagueRankingPerson $person): bool => in_array($person, $about, true))) {
                continue;
            }

            $nameScope = RankingWhoIsWho::nameScope((string) $nameKey);

            if (count($people) === 1) {
                $answers[$nameScope] = array_values($people)[0];
            } elseif (isset($decisions[$nameScope])) {
                // It means two people now
                $this->repository->delete($decisions[$nameScope]);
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
        $this->people->settle($league, $lines, oneAgain: $oneAgain, answers: $answers);
        $league->rankingChanged($this->clock->now());
    }
}
