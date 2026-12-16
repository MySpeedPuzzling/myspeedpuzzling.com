<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\LeaguePlannedPuzzle;
use SpeedPuzzling\Web\Exceptions\LeagueNotFound;
use SpeedPuzzling\Web\Message\PlanLeaguePuzzles;
use SpeedPuzzling\Web\Repository\CompetitionRoundRepository;
use SpeedPuzzling\Web\Repository\LeagueEntrantRepository;
use SpeedPuzzling\Web\Repository\LeaguePlannedPuzzleRepository;
use SpeedPuzzling\Web\Repository\LeagueRepository;
use SpeedPuzzling\Web\Repository\PuzzleRepository;
use SpeedPuzzling\Web\Results\League\LeaguePuzzlePlan;
use SpeedPuzzling\Web\Results\League\LeaguePuzzlePlanCell;
use SpeedPuzzling\Web\Results\League\LeaguePuzzlePlanSet;
use SpeedPuzzling\Web\Results\League\LeaguePuzzlePlanTeam;
use SpeedPuzzling\Web\Services\Leagues\PuzzlePlan\LeaguePuzzlePlanner;
use SpeedPuzzling\Web\Services\Leagues\PuzzlePlan\LeaguePuzzlePlanReader;
use SpeedPuzzling\Web\Value\League\LeaguePuzzlePlanCellState;
use SpeedPuzzling\Web\Value\League\LeaguePuzzlePlanTask;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Reads the plan with the facts of the nights, lets LeaguePuzzlePlanner fill the open places set by set, writes the
 * difference. The nights to come go first; a missed place without a puzzle then gets one for a make-up from what is left
 * to the team - on its own evening, so no copies are counted for it.
 */
#[AsMessageHandler]
readonly final class PlanLeaguePuzzlesHandler
{
    public function __construct(
        private LeagueRepository $leagueRepository,
        private LeagueEntrantRepository $leagueEntrantRepository,
        private LeaguePlannedPuzzleRepository $leaguePlannedPuzzleRepository,
        private CompetitionRoundRepository $competitionRoundRepository,
        private PuzzleRepository $puzzleRepository,
        private LeaguePuzzlePlanReader $leaguePuzzlePlanReader,
    ) {
    }

    /**
     * @throws LeagueNotFound
     */
    public function __invoke(PlanLeaguePuzzles $message): void
    {
        $league = $this->leagueRepository->get($message->leagueId);
        $plan = $this->leaguePuzzlePlanReader->read($league->id->toString(), null);
        $rows = $this->leaguePlannedPuzzleRepository->ofLeague($league);
        /** @var array<string, null|string> $changes "team id|round id" => puzzle id, null = no puzzle any more */
        $changes = [];

        foreach ($plan->sets as $setKey => $set) {
            if ($set->puzzles !== []) {
                $changes = [...$changes, ...self::changes($plan, (string) $setKey, $set, $message)];
            }
        }

        $puzzles = [];
        $rounds = [];

        foreach ($changes as $key => $puzzleId) {
            $row = $rows[$key] ?? null;

            if ($puzzleId === null) {
                if ($row !== null) {
                    $this->leaguePlannedPuzzleRepository->delete($row);
                }

                continue;
            }

            $puzzle = $puzzles[$puzzleId] ??= $this->puzzleRepository->get($puzzleId);

            if ($row !== null) {
                $row->choose($puzzle, byHand: false);

                continue;
            }

            [$entrantId, $roundId] = explode('|', $key);
            $this->leaguePlannedPuzzleRepository->save(new LeaguePlannedPuzzle(
                Uuid::uuid7(),
                $league,
                $this->leagueEntrantRepository->getOfLeague($league, $entrantId),
                $rounds[$roundId] ??= $this->competitionRoundRepository->get($roundId),
                $puzzle,
            ));
        }
    }

    /**
     * @return array<string, null|string>
     */
    private static function changes(LeaguePuzzlePlan $plan, string $setKey, LeaguePuzzlePlanSet $set, PlanLeaguePuzzles $message): array
    {
        $open = [];
        $missed = [];
        $taken = [];
        $had = [];
        $copies = [];
        $roundOf = [];
        $changes = [];
        $copiesOfSet = array_map(static fn ($puzzle): int => $puzzle->copies, $set->puzzles);

        foreach (self::cellsByNight($plan, $setKey) as [$team, $cell]) {
            $tables = $plan->nights[$cell->roundId]->tablesKey;
            $had[$team->id] ??= $team->alsoHad;
            $replanned = $message->shuffle
                && $cell->state === LeaguePuzzlePlanCellState::Upcoming
                && ($cell->byHand === false || $message->alsoByHand);

            if ($cell->puzzleId !== null && $replanned === false) {
                $had[$team->id][] = $cell->puzzleId;

                if ($cell->state->isOnTheNight() && $cell->madeUp === false) {
                    $taken[$tables][$cell->puzzleId] = ($taken[$tables][$cell->puzzleId] ?? 0) + 1;
                }

                continue;
            }

            if ($cell->state->isFact()) {
                continue;
            }

            if ($cell->state->isOnTheNight() === false) {
                $missed[] = ['team' => $team->id, 'night' => $cell->roundId];

                continue;
            }

            // Two nights of one team on the same tables cannot both be planned - the first one is
            if (isset($roundOf[$team->id][$tables])) {
                continue;
            }

            $open[] = ['team' => $team->id, 'night' => $tables];
            $roundOf[$team->id][$tables] = $cell->roundId;
            $copies[$tables] = $copiesOfSet;

            if ($cell->puzzleId !== null) {
                $changes[$team->id . '|' . $cell->roundId] = null;
            }
        }

        $puzzleIds = array_map(strval(...), array_keys($set->puzzles));

        foreach (LeaguePuzzlePlanner::plan(new LeaguePuzzlePlanTask($puzzleIds, $open, $copies, $taken, $had), $message->seed) as $teamId => $nights) {
            foreach ($nights as $tables => $puzzleId) {
                $changes[$teamId . '|' . $roundOf[$teamId][$tables]] = $puzzleId;
                $had[$teamId][] = $puzzleId;
            }
        }

        $unlimited = array_fill_keys($puzzleIds, count($missed));
        $makeUps = new LeaguePuzzlePlanTask($puzzleIds, $missed, array_fill_keys(array_column($missed, 'night'), $unlimited), [], $had);

        foreach (LeaguePuzzlePlanner::plan($makeUps, $message->seed) as $teamId => $nights) {
            foreach ($nights as $roundId => $puzzleId) {
                $changes[$teamId . '|' . $roundId] = $puzzleId;
            }
        }

        return $changes;
    }

    /**
     * The places of the teams that share a set, the first night first.
     *
     * @return list<array{LeaguePuzzlePlanTeam, LeaguePuzzlePlanCell}>
     */
    private static function cellsByNight(LeaguePuzzlePlan $plan, string $setKey): array
    {
        $cells = [];

        foreach ($plan->teams as $team) {
            if ($plan->setKey($team->divisionId) === $setKey) {
                foreach ($team->cells as $cell) {
                    $cells[] = [$team, $cell];
                }
            }
        }

        usort($cells, static fn (array $one, array $other): int => $plan->nights[$one[1]->roundId]->startsAt <=> $plan->nights[$other[1]->roundId]->startsAt);

        return $cells;
    }
}
