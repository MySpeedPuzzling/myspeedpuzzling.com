<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use SpeedPuzzling\Web\Entity\League;
use SpeedPuzzling\Web\Entity\LeagueWeekRound;
use SpeedPuzzling\Web\Exceptions\LeagueAccessDenied;
use SpeedPuzzling\Web\Exceptions\LeagueInputRefused;
use SpeedPuzzling\Web\Exceptions\LeagueNotFound;
use SpeedPuzzling\Web\Exceptions\LeagueRoundRefused;
use SpeedPuzzling\Web\Message\AddRoundsToLeague;
use SpeedPuzzling\Web\Repository\LeagueRepository;
use SpeedPuzzling\Web\Repository\LeagueWeekRepository;
use SpeedPuzzling\Web\Repository\LeagueWeekRoundRepository;
use SpeedPuzzling\Web\Services\Leagues\LeagueEventDivisionMapping;
use SpeedPuzzling\Web\Services\Leagues\LeagueNightPlacement;
use SpeedPuzzling\Web\Services\Leagues\LeagueRounds;
use SpeedPuzzling\Web\Repository\LeagueDivisionRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * "Add these nights to my league" (docs/features/leagues/README.md "Weeks"): appends rounds to weeks - where each goes
 * is LeagueNightPlacement's rule (the page shows it before saving). The events of the added nights get their divisions
 * mapped by name (moving-divisions.md Part 1).
 */
#[AsMessageHandler]
readonly final class AddRoundsToLeagueHandler
{
    public function __construct(
        private LeagueRepository $leagueRepository,
        private LeagueWeekRepository $leagueWeekRepository,
        private LeagueWeekRoundRepository $leagueWeekRoundRepository,
        private LeagueDivisionRepository $leagueDivisionRepository,
        private LeagueRounds $leagueRounds,
        private LeagueNightPlacement $leagueNightPlacement,
        private LeagueEventDivisionMapping $leagueEventDivisionMapping,
    ) {
    }

    /**
     * @return list<array{roundId: string, weekId: string}> the nights added as make-ups, each with the week it makes up for
     *
     * @throws LeagueNotFound
     * @throws LeagueInputRefused
     * @throws LeagueRoundRefused
     * @throws LeagueAccessDenied
     */
    public function __invoke(AddRoundsToLeague $message): array
    {
        $league = $this->leagueRepository->get($message->leagueId);
        $weekRounds = $this->leagueWeekRoundRepository->ofLeague($league);

        $roundIdsInLeague = [];

        foreach ($weekRounds as $weekRound) {
            $roundIdsInLeague[$weekRound->round->id->toString()] = true;
        }

        $roundIds = $roundIdsInLeague;

        foreach ($message->rounds as $roundToAdd) {
            $roundIds[strtolower($roundToAdd->round->roundId)] = true;
        }

        if (count($roundIds) > League::MAX_WEEK_ROUNDS) {
            throw new LeagueInputRefused('rounds', LeagueInputRefused::TOO_MANY);
        }

        // Everything is checked before anything is saved - a refused message leaves nothing half added in the unit of
        // work
        $plan = $this->leagueNightPlacement->plan($league, $this->leagueWeekRepository->ofLeague($league), $weekRounds, $message->rounds);
        $newWeekRounds = [];
        $competitions = [];

        foreach ($plan['placed'] as $placed) {
            $weekRound = $this->leagueRounds->weekRound($league, $placed->week, $placed->round, $roundIdsInLeague, $message->actingPlayerId);
            $newWeekRounds[] = $weekRound;
            $competitions[$weekRound->round->competition->id->toString()] = $weekRound->round->competition;
        }

        foreach ($plan['newWeeks'] as $week) {
            $this->leagueWeekRepository->save($week);
        }

        foreach ($newWeekRounds as $weekRound) {
            $this->leagueWeekRoundRepository->save($weekRound);
        }

        if ($plan['newWeeks'] !== []) {
            LeagueNightPlacement::renumber($plan['weeks']);
        }

        $this->leagueEventDivisionMapping->fill($league, $this->leagueDivisionRepository->ofLeague($league), array_values($competitions));

        return array_map(
            static fn (LeagueWeekRound $weekRound): array => ['roundId' => $weekRound->round->id->toString(), 'weekId' => $weekRound->week->id->toString()],
            array_values(array_filter($newWeekRounds, static fn (LeagueWeekRound $weekRound): bool => $weekRound->makeUp)),
        );
    }
}
