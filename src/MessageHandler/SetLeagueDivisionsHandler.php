<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\LeagueDivision;
use SpeedPuzzling\Web\Exceptions\LeagueDivisionsInUse;
use SpeedPuzzling\Web\Exceptions\LeagueInputRefused;
use SpeedPuzzling\Web\Exceptions\LeagueNotFound;
use SpeedPuzzling\Web\Message\SetLeagueDivisions;
use SpeedPuzzling\Web\Repository\LeagueDivisionRepository;
use SpeedPuzzling\Web\Repository\LeagueEntrantRepository;
use SpeedPuzzling\Web\Repository\LeagueRepository;
use SpeedPuzzling\Web\Repository\LeagueWeekRoundRepository;
use SpeedPuzzling\Web\Services\Leagues\LeagueNamedItems;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
readonly final class SetLeagueDivisionsHandler
{
    public function __construct(
        private LeagueRepository $leagueRepository,
        private LeagueDivisionRepository $leagueDivisionRepository,
        private LeagueEntrantRepository $leagueEntrantRepository,
        private LeagueWeekRoundRepository $leagueWeekRoundRepository,
    ) {
    }

    /**
     * @throws LeagueNotFound
     * @throws LeagueInputRefused
     * @throws LeagueDivisionsInUse
     */
    public function __invoke(SetLeagueDivisions $message): void
    {
        $league = $this->leagueRepository->get($message->leagueId);
        $current = $this->leagueDivisionRepository->ofLeague($league);
        $plan = LeagueNamedItems::plan($current, $message->divisions, 'divisions', LeagueDivision::NAME_MAX_LENGTH, $league::MAX_DIVISIONS);

        $clearedEntrants = [];
        $removedWeekRounds = [];
        $inUseNames = [];

        foreach ($plan->removed as $division) {
            $entrants = $this->leagueEntrantRepository->ofDivision($division);
            $weekRounds = $this->leagueWeekRoundRepository->ofLeagueDivision($division);

            if ($entrants !== [] || $weekRounds !== []) {
                $inUseNames[] = $division->name;
            }

            array_push($clearedEntrants, ...$entrants);
            array_push($removedWeekRounds, ...$weekRounds);
        }

        $reason = LeagueDivisionsInUse::IN_USE;

        // The first division: the week rounds without one would count for nobody
        if ($current === [] && $plan->kept === [] && $message->divisions !== []) {
            foreach ($this->leagueWeekRoundRepository->ofLeague($league) as $weekRound) {
                if ($weekRound->leagueDivision === null) {
                    $removedWeekRounds[] = $weekRound;
                    $reason = LeagueDivisionsInUse::UNMAPPED_ROUNDS;
                }
            }
        }

        if (($clearedEntrants !== [] || $removedWeekRounds !== []) && $message->confirmClearing === false) {
            throw new LeagueDivisionsInUse($reason, $inUseNames, count($clearedEntrants), count($removedWeekRounds));
        }

        foreach ($clearedEntrants as $entrant) {
            $entrant->placeIn(null, $entrant->group);
        }

        foreach ($removedWeekRounds as $weekRound) {
            $this->leagueWeekRoundRepository->delete($weekRound);
        }

        foreach ($plan->removed as $division) {
            $this->leagueDivisionRepository->delete($division);
        }

        foreach ($plan->items as $position => [$division, $name]) {
            if ($division === null) {
                $this->leagueDivisionRepository->save(new LeagueDivision(Uuid::uuid7(), $league, $name, $position + 1));
            } else {
                $division->change($name, $position + 1);
            }
        }
    }
}
