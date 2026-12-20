<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues\Ranking;

use DateTimeImmutable;
use Psr\Clock\ClockInterface;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\CompetitionParticipantRound;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Entity\League;
use SpeedPuzzling\Web\Entity\LeagueRankingPoint;
use SpeedPuzzling\Web\Query\GetLeagueRoundEntries;
use SpeedPuzzling\Web\Query\GetRankingRounds;
use SpeedPuzzling\Web\Repository\LeagueRankingRepository;
use SpeedPuzzling\Web\Results\League\Ranking\RankingRound;
use SpeedPuzzling\Web\Services\ParticipantImport\Plan\ParticipantNameKey;

/**
 * Makes a ranking's lines of points from the published official results (docs/features/leagues/ranking.md) and keeps them
 * as the results are: counted again after every change, gone with the results. Idempotent - the nightly check is the same
 * call over every round. Runs inside a handler, under LeagueLock.
 */
readonly final class RankingRounds
{
    public function __construct(
        private LeagueRankingRepository $repository,
        private GetRankingRounds $getRankingRounds,
        private GetLeagueRoundEntries $getLeagueRoundEntries,
        private RankingRuleBook $ruleBook,
        private RankingPeople $people,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @param null|list<string> $roundIds null = every round
     * @param null|list<string> $leftOut the rounds left out when they are only being saved; null = as saved
     *
     * @return bool whether anything changed
     */
    public function countAgain(League $league, null|array $roundIds = null, null|array $leftOut = null): bool
    {
        $rules = $this->ruleBook->resolve($league->rankingRules());
        $roundIds = $roundIds !== null ? array_map(strtolower(...), $roundIds) : null;
        $rounds = $rules->scoringMode() !== null
            ? array_filter($this->getRankingRounds->ofLeague($league->id->toString(), $roundIds), static fn (RankingRound $round): bool => $leftOut !== null ? !in_array($round->roundId, $leftOut, true) : $round->leftOut === false)
            : [];
        $entries = $this->getLeagueRoundEntries->forRounds(array_map(strval(...), array_keys($rounds)));

        /** @var array<string, LeagueRankingPoint> $stored entry id => line, of the rounds counted now */
        $stored = [];
        $lines = [];

        foreach ($this->repository->points($league) as $line) {
            if ($line->entry !== null && $line->round !== null && ($roundIds === null || in_array($line->round->id->toString(), $roundIds, true))) {
                $stored[$line->entry->id->toString()] = $line;
            } else {
                $lines[] = $line;
            }
        }

        $changed = false;
        $renamed = [];

        foreach ($rounds as $roundId => $round) {
            $results = [];
            $names = [];

            foreach ($entries[$roundId] ?? [] as $entry) {
                if ($entry['ref']->isTeam() === false && isset($entry['members'][0])) {
                    $results[strtolower($entry['ref']->id)] = $entry['result'];
                    $names[strtolower($entry['ref']->id)] = $entry['members'][0]['name'];
                }
            }

            $day = new DateTimeImmutable($round->day);

            foreach (RankingRoundPoints::of($rules, (string) $roundId, $round->minutesLimit, $results) as $entryId => $facts) {
                $name = $names[$entryId];
                $nameKey = ParticipantNameKey::of($name);
                $line = $stored[$entryId] ?? null;
                unset($stored[$entryId]);

                if ($line === null) {
                    $line = LeagueRankingPoint::ofRound(Uuid::uuid7(), $league, $this->repository->reference(CompetitionRound::class, (string) $roundId), $this->repository->reference(CompetitionParticipantRound::class, (string) $entryId), $name, $nameKey, $day, $facts);
                    $this->repository->save($line);
                    $changed = true;
                } else {
                    if ($line->nameKey !== $nameKey) {
                        $renamed[$line->id->toString()] = true;
                    }

                    $changed = $line->countedAgain($name, $nameKey, $day, $facts) || $changed;
                }

                $lines[] = $line;
            }
        }

        foreach ($stored as $gone) {
            $this->repository->delete($gone);
            $changed = true;
        }

        $changed = $this->people->settle($league, $lines, $renamed) || $changed;

        if ($changed) {
            $league->rankingChanged($this->clock->now());
        }

        return $changed;
    }
}
