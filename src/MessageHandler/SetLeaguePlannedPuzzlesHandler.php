<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\LeaguePlannedPuzzle;
use SpeedPuzzling\Web\Exceptions\LeagueInputRefused;
use SpeedPuzzling\Web\Exceptions\LeagueNotFound;
use SpeedPuzzling\Web\Message\SetLeaguePlannedPuzzles;
use SpeedPuzzling\Web\Repository\CompetitionRoundRepository;
use SpeedPuzzling\Web\Repository\LeagueEntrantRepository;
use SpeedPuzzling\Web\Repository\LeaguePlannedPuzzleRepository;
use SpeedPuzzling\Web\Repository\LeagueRepository;
use SpeedPuzzling\Web\Repository\PuzzleRepository;
use SpeedPuzzling\Web\Results\League\LeaguePuzzlePlanCell;
use SpeedPuzzling\Web\Services\Leagues\PuzzlePlan\LeaguePuzzlePlanReader;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Checks every choice against the plan as it is under the lock, then writes them in place.
 */
#[AsMessageHandler]
readonly final class SetLeaguePlannedPuzzlesHandler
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
     * @throws LeagueInputRefused
     */
    public function __invoke(SetLeaguePlannedPuzzles $message): void
    {
        $league = $this->leagueRepository->get($message->leagueId);
        $plan = $this->leaguePuzzlePlanReader->read($league->id->toString(), null);
        $rows = $this->leaguePlannedPuzzleRepository->ofLeague($league);
        $teams = [];

        foreach ($plan->teams as $team) {
            $teams[$team->id] = $team;
        }

        $checked = [];

        foreach ($message->choices as $index => $choice) {
            $field = sprintf('choices[%d]', $index);
            $team = $teams[strtolower($choice->entrantId)] ?? null;
            $puzzleId = $choice->puzzleId !== null ? strtolower($choice->puzzleId) : null;

            if ($team === null) {
                throw new LeagueInputRefused($field . '.entrantId', LeagueInputRefused::UNKNOWN);
            }

            $cell = array_find($team->cells, static fn (LeaguePuzzlePlanCell $cell): bool => $cell->roundId === strtolower($choice->roundId));

            if ($cell === null) {
                throw new LeagueInputRefused($field . '.roundId', LeagueInputRefused::UNKNOWN);
            }

            if ($cell->state->isFact()) {
                throw new LeagueInputRefused($field, LeagueInputRefused::ALREADY_PLAYED);
            }

            if ($puzzleId !== null && !isset($plan->setOf($team)->puzzles[$puzzleId])) {
                throw new LeagueInputRefused($field . '.puzzleId', LeagueInputRefused::UNKNOWN);
            }

            $key = $team->id . '|' . $cell->roundId;

            if (array_key_exists($key, $checked)) {
                throw new LeagueInputRefused($field, LeagueInputRefused::DUPLICATE);
            }

            $checked[$key] = $puzzleId;
        }

        foreach ($checked as $key => $puzzleId) {
            $row = $rows[$key] ?? null;

            if ($puzzleId === null) {
                if ($row !== null) {
                    $this->leaguePlannedPuzzleRepository->delete($row);
                }
            } elseif ($row !== null) {
                $row->choose($this->puzzleRepository->get($puzzleId), byHand: true);
            } else {
                [$entrantId, $roundId] = explode('|', $key);
                $this->leaguePlannedPuzzleRepository->save(new LeaguePlannedPuzzle(
                    Uuid::uuid7(),
                    $league,
                    $this->leagueEntrantRepository->getOfLeague($league, $entrantId),
                    $this->competitionRoundRepository->get($roundId),
                    $this->puzzleRepository->get($puzzleId),
                    byHand: true,
                ));
            }
        }
    }
}
