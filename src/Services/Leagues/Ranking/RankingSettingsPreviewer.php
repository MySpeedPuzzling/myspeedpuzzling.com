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
use SpeedPuzzling\Web\Value\League\Ranking\RankingKnownLine;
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
        private RankingKnownLines $knownLines,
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
        // What counts as one competition, by entry - the table's rule (GetRankingRounds::sqlCountKey())
        $countKeys = [];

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
                $countKeys[$entryId] = $round->countKey;
            }
        }

        $stored = [];
        $new = $points;

        foreach ($this->repository->points($league) as $line) {
            $entryId = $line->entry?->id->toString();

            if ($entryId === null || isset($points[$entryId])) {
                $stored[$line->id->toString()] = $line;
                unset($new[$entryId ?? '']);
            }
        }

        $evidence = $this->knownLines->evidence(array_values($stored));
        $known = $this->knownLines->known(array_values($stored), $evidence);
        $ofEntries = $new !== [] ? $this->getRankingEvidence->ofRounds(array_map(strval(...), array_keys($rounds))) : [];
        $lists = [];
        $inputs = [];

        foreach ($known as $lineId => $of) {
            $line = $stored[$lineId];
            $entryId = $line->entry?->id->toString();

            if ($line->import !== null) {
                $lists[$lineId] = [$line->import->id->toString(), RankingKnownLines::listOrder($line)];
            }

            $inputs[$lineId] = [$line->day->format('Y-m-d'), $entryId !== null ? $points[$entryId] : $line->points, $line->events];
        }

        foreach (array_intersect_key($ofEntries, $new) as $entryId => $of) {
            $known[$entryId] = new RankingKnownLine($of);
            $inputs[$entryId] = [$days[$entryId], $points[$entryId], 1];
        }

        $answer = $this->dryRun->of($league, $known, $lists);
        $lines = [];

        foreach ($answer->settled->personIds as $key => $personId) {
            [$doubleKey, $doubleRank] = $answer->doubles->doubles[$key] ?? [null, 0];
            $entryId = isset($stored[$key]) ? $stored[$key]->entry?->id->toString() : (string) $key;
            $eventKey = isset($lists[$key]) ? '' : ($entryId !== null && isset($countKeys[$entryId]) ? $countKeys[$entryId] : $known[$key]->evidence->eventKey);
            $lines[$personId][] = new RankingLineInput((string) $key, ...$inputs[$key], eventKey: $eventKey, doubleKey: $doubleKey, doubleRank: $doubleRank, imported: isset($lists[$key]));
        }

        $waiting = count($known) - count($answer->settled->personIds);
        $people = [];

        foreach ($lines as $personId => $theirs) {
            usort($theirs, static fn (RankingLineInput $a, RankingLineInput $b): int => $b->day <=> $a->day);
            $people[] = new RankingPersonInput((string) $personId, $theirs);
        }

        return new RankingSettingsPreview(RankingCalculator::compute($resolved, $people, $today), $answer->names, $waiting);
    }
}
