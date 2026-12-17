<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues\Ranking;

use SpeedPuzzling\Web\Entity\League;
use SpeedPuzzling\Web\Entity\LeagueRankingPoint;
use SpeedPuzzling\Web\Repository\LeagueRankingRepository;
use SpeedPuzzling\Web\Results\League\Ranking\RankingDryRunAnswer;
use SpeedPuzzling\Web\Value\League\Ranking\RankingEvidence;

/**
 * Whose lines would be if they came to the ranking now - by the rule and in the order RankingPeople::settle() goes by,
 * without changing anything. For the previews of an import and of changed rules.
 */
readonly final class RankingDryRun
{
    public function __construct(
        private LeagueRankingRepository $repository,
        private RankingPeople $people,
    ) {
    }

    /**
     * @param list<LeagueRankingPoint> $kept the lines that stay as they are
     * @param array<array-key, RankingEvidence> $new
     */
    public function of(League $league, array $kept, array $new): RankingDryRunAnswer
    {
        $decisions = [];

        foreach ($this->repository->decisions($league) as $scope => $decision) {
            $decisions[$scope] = $decision->person->id->toString();
        }

        $whoIsWho = new RankingWhoIsWho(array_fill_keys(array_map(strval(...), array_keys($this->repository->sharedNames($league))), true), $decisions);
        $names = [];

        foreach ($this->repository->people($league) as $personId => $person) {
            $whoIsWho->addPerson($personId, $person->player?->id->toString());
            $names[$personId] = $person->shownName ?? $person->name;
        }

        $evidence = $this->people->evidence($kept);

        foreach ([...array_values($evidence), ...array_values($new)] as $known) {
            $whoIsWho->see($known);
        }

        foreach ($kept as $point) {
            if ($point->person !== null) {
                $whoIsWho->belongs($point->person->id->toString(), $evidence[$point->id->toString()]);
            }
        }

        uasort($new, static fn (RankingEvidence $a, RankingEvidence $b): int => ($a->playerId === null) <=> ($b->playerId === null)
            ?: ($a->from ?? 0) <=> ($b->from ?? 0)
            ?: strcmp($a->scope, $b->scope));
        $who = [];
        $personIds = [];

        foreach ($new as $key => $known) {
            $answer = $whoIsWho->of($known);
            $who[$key] = $answer;

            if ($answer->wait !== null) {
                continue;
            }

            $personId = $answer->personId ?? 'new-' . $key;
            $personIds[$key] = $personId;
            $names[$personId] ??= $known->name;
            $whoIsWho->belongs($personId, $known);
        }

        return new RankingDryRunAnswer($who, $personIds, $names);
    }
}
