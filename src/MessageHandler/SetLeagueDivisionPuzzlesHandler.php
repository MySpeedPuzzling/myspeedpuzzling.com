<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\LeagueDivision;
use SpeedPuzzling\Web\Entity\LeagueDivisionPuzzle;
use SpeedPuzzling\Web\Exceptions\LeagueInputRefused;
use SpeedPuzzling\Web\Exceptions\LeagueNotFound;
use SpeedPuzzling\Web\Exceptions\PuzzleNotFound;
use SpeedPuzzling\Web\Message\SetLeagueDivisionPuzzles;
use SpeedPuzzling\Web\Query\GetLeagueNightPuzzleIds;
use SpeedPuzzling\Web\Repository\LeagueDivisionPuzzleRepository;
use SpeedPuzzling\Web\Repository\LeagueDivisionRepository;
use SpeedPuzzling\Web\Repository\LeagueRepository;
use SpeedPuzzling\Web\Repository\PuzzleRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * "Puzzles this season" choices (docs/features/leagues/README.md "Puzzles per division"): checks every choice first -
 * a division of this league, a puzzle of the league's nights (clearing a stored choice of a puzzle no night holds any
 * more is fine), each pair once - then sets each pair in place (a row per division and puzzle, never deleted and
 * inserted again in one flush), clears the ones back to automatic and the top-times setting.
 */
#[AsMessageHandler]
readonly final class SetLeagueDivisionPuzzlesHandler
{
    public function __construct(
        private LeagueRepository $leagueRepository,
        private LeagueDivisionRepository $leagueDivisionRepository,
        private LeagueDivisionPuzzleRepository $leagueDivisionPuzzleRepository,
        private GetLeagueNightPuzzleIds $getLeagueNightPuzzleIds,
        private PuzzleRepository $puzzleRepository,
    ) {
    }

    /**
     * @throws LeagueNotFound
     * @throws LeagueInputRefused
     * @throws PuzzleNotFound
     */
    public function __invoke(SetLeagueDivisionPuzzles $message): void
    {
        $league = $this->leagueRepository->get($message->leagueId);
        /** @var array<string, LeagueDivision> $divisions */
        $divisions = [];

        foreach ($this->leagueDivisionRepository->ofLeague($league) as $division) {
            $divisions[$division->id->toString()] = $division;
        }

        /** @var array<string, LeagueDivisionPuzzle> $stored "division|puzzle" => row */
        $stored = [];

        foreach ($this->leagueDivisionPuzzleRepository->ofLeague($league) as $row) {
            $stored[$row->leagueDivision->id->toString() . '|' . $row->puzzle->id->toString()] = $row;
        }

        $nightPuzzles = array_fill_keys($this->getLeagueNightPuzzleIds->ofLeague($league->id->toString()), true);
        $planned = [];

        foreach ($message->choices as $index => $choice) {
            $divisionId = strtolower($choice->divisionId);
            $puzzleId = strtolower($choice->puzzleId);
            $key = $divisionId . '|' . $puzzleId;

            if (!isset($divisions[$divisionId])) {
                throw new LeagueInputRefused(sprintf('choices[%d].divisionId', $index), LeagueInputRefused::UNKNOWN);
            }

            if (!isset($nightPuzzles[$puzzleId]) && ($choice->shown !== null || !isset($stored[$key]))) {
                throw new LeagueInputRefused(sprintf('choices[%d].puzzleId', $index), LeagueInputRefused::UNKNOWN);
            }

            if (array_key_exists($key, $planned)) {
                throw new LeagueInputRefused(sprintf('choices[%d]', $index), LeagueInputRefused::DUPLICATE);
            }

            // A new row's puzzle is loaded here, before anything changes
            $puzzle = $choice->shown !== null && !isset($stored[$key]) ? $this->puzzleRepository->get($puzzleId) : null;
            $planned[$key] = [$divisions[$divisionId], $puzzle, $choice->shown];
        }

        foreach ($planned as $key => [$division, $puzzle, $shown]) {
            $row = $stored[$key] ?? null;

            if ($shown === null) {
                if ($row !== null) {
                    $this->leagueDivisionPuzzleRepository->delete($row);
                }
            } elseif ($row !== null) {
                $row->choose($shown);
            } elseif ($puzzle !== null) {
                $this->leagueDivisionPuzzleRepository->save(new LeagueDivisionPuzzle(Uuid::uuid7(), $league, $division, $puzzle, $shown));
            }
        }

        if ($message->showTopTimes !== null) {
            $league->showPuzzleTopTimes($message->showTopTimes);
        }
    }
}
