<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues\Ranking;

use SpeedPuzzling\Web\Entity\League;
use SpeedPuzzling\Web\Entity\LeagueRankingDecision;
use SpeedPuzzling\Web\Entity\LeagueRankingEventPair;
use SpeedPuzzling\Web\Repository\LeagueRankingRepository;
use SpeedPuzzling\Web\Results\League\Ranking\RankingDryRunAnswer;
use SpeedPuzzling\Web\Results\League\Ranking\RankingSourceLine;
use SpeedPuzzling\Web\Value\League\Ranking\RankingKnownLine;

/**
 * Whose the lines of a ranking would be if they were these - RankingSettlement and RankingDoubles as RankingPeople asks
 * them, without changing anything. For the previews of an import and of changed rules.
 */
readonly final class RankingDryRun
{
    public function __construct(
        private LeagueRankingRepository $repository,
        private RankingKnownLines $knownLines,
    ) {
    }

    /**
     * @param array<array-key, RankingKnownLine> $lines every line as it would be
     * @param array<array-key, array{string, string}> $lists line key => the list it is of and that list's order among the
     *     others (RankingSourceLine); none = results of a round
     */
    public function of(League $league, array $lines, array $lists): RankingDryRunAnswer
    {
        $people = $this->repository->people($league);
        $settled = RankingSettlement::of(
            $this->knownLines->people($people),
            $lines,
            array_fill_keys(array_map(strval(...), array_keys($this->repository->sharedNames($league))), true),
            array_map(static fn (LeagueRankingDecision $decision): string => $decision->person->id->toString(), $this->repository->decisions($league)),
        );
        $names = [];

        foreach ($people as $personId => $person) {
            $names[$personId] = $person->shownName ?? $person->name;
        }

        foreach ($settled->newPeople as $personId => $key) {
            $names[$personId] = $lines[$key]->evidence->name;
        }

        $sources = [];

        foreach ($settled->personIds as $key => $personId) {
            $known = $lines[$key]->evidence;
            $sources[$key] = new RankingSourceLine($personId, $known->eventKey, $known->eventName, $known->day, $lists[$key][0] ?? null, $lists[$key][1] ?? '');
        }

        $answers = array_filter(array_map(static fn (LeagueRankingEventPair $pair) => $pair->answer, $this->repository->eventPairs($league)));

        return new RankingDryRunAnswer($settled, $names, RankingDoubles::of($sources, $answers));
    }
}
