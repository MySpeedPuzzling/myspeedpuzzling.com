<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues\Ranking;

use DateTimeImmutable;
use SpeedPuzzling\Web\Entity\League;
use SpeedPuzzling\Web\Query\GetLeagueRoundEntries;
use SpeedPuzzling\Web\Query\GetRankingEvidence;
use SpeedPuzzling\Web\Query\GetRankingRounds;
use SpeedPuzzling\Web\Repository\LeagueRankingRepository;
use SpeedPuzzling\Web\Results\League\Ranking\RankingLineInput;
use SpeedPuzzling\Web\Results\League\Ranking\RankingPersonInput;
use SpeedPuzzling\Web\Results\League\Ranking\RankingSettingsPreview;
use SpeedPuzzling\Web\Value\League\Ranking\RankingRules;

/**
 * "See the table with these rules" (docs/features/leagues/ranking.md "Settings"): every round counted again by rules that
 * are not saved, a round that was left out so far included. Reads only.
 */
readonly final class RankingSettingsPreviewer
{
    public function __construct(
        private LeagueRankingRepository $repository,
        private GetRankingRounds $getRankingRounds,
        private GetLeagueRoundEntries $getLeagueRoundEntries,
        private GetRankingEvidence $getRankingEvidence,
        private RankingRuleBook $ruleBook,
        private RankingDryRun $dryRun,
    ) {
    }

    /**
     * @param list<string> $leftOutRoundIds
     */
    public function of(League $league, RankingRules $rules, array $leftOutRoundIds, DateTimeImmutable $today): RankingSettingsPreview
    {
        $resolved = $this->ruleBook->resolve($rules);
        $rounds = $resolved->scoringMode() === null ? [] : array_diff_key($this->getRankingRounds->ofLeague($league->id->toString()), array_fill_keys($leftOutRoundIds, true));
        $entries = $this->getLeagueRoundEntries->forRounds(array_map(strval(...), array_keys($rounds)));
        $points = [];
        $days = [];

        foreach ($rounds as $roundId => $round) {
            $results = [];

            foreach ($entries[$roundId] ?? [] as $entry) {
                if ($entry['ref']->isTeam() === false) {
                    $results[strtolower($entry['ref']->id)] = $entry['result'];
                }
            }

            foreach (RankingRoundPoints::of($resolved, (string) $roundId, $round->minutesLimit, $results) as $entryId => $facts) {
                $points[$entryId] = $facts->points;
                $days[$entryId] = $round->day;
            }
        }

        $lines = [];
        $kept = [];
        $waiting = 0;
        $new = $points;

        foreach ($this->repository->points($league) as $line) {
            $entryId = $line->entry?->id->toString();

            if ($entryId !== null && !isset($points[$entryId])) {
                continue;
            }

            $kept[] = $line;
            unset($new[$entryId ?? '']);

            if ($line->person === null) {
                $waiting++;

                continue;
            }

            $lines[$line->person->id->toString()][] = new RankingLineInput($line->id->toString(), $line->day->format('Y-m-d'), $entryId !== null ? $points[$entryId] : $line->points, $line->events);
        }

        $answer = $this->dryRun->of($league, $kept, $this->getRankingEvidence->ofEntries(array_map(strval(...), array_keys($new))));

        foreach (array_keys($new) as $entryId) {
            $personId = $answer->personIds[$entryId] ?? null;

            if ($personId === null) {
                $waiting++;
            } else {
                $lines[$personId][] = new RankingLineInput((string) $entryId, $days[$entryId], $points[$entryId]);
            }
        }

        $people = [];

        foreach ($lines as $personId => $theirs) {
            usort($theirs, static fn (RankingLineInput $a, RankingLineInput $b): int => $b->day <=> $a->day);
            $people[] = new RankingPersonInput((string) $personId, $theirs);
        }

        return new RankingSettingsPreview(RankingCalculator::compute($resolved, $people, $today), $answer->names, $waiting);
    }
}
