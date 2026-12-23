<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\League;
use SpeedPuzzling\Web\Entity\LeagueWeek;
use SpeedPuzzling\Web\Exceptions\LeagueAccessDenied;
use SpeedPuzzling\Web\Exceptions\LeagueInputRefused;
use SpeedPuzzling\Web\Exceptions\LeagueNotFound;
use SpeedPuzzling\Web\Exceptions\LeagueRoundRefused;
use SpeedPuzzling\Web\Exceptions\LeagueWeeksChanged;
use SpeedPuzzling\Web\Message\SetLeagueWeeks;
use SpeedPuzzling\Web\Repository\LeagueRepository;
use SpeedPuzzling\Web\Repository\LeagueWeekRepository;
use SpeedPuzzling\Web\Repository\LeagueWeekRoundRepository;
use SpeedPuzzling\Web\Services\Leagues\LeagueRounds;
use SpeedPuzzling\Web\Value\League\LeagueWeeksVersion;
use SpeedPuzzling\Web\Value\League\LeagueWeekSetting;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Replaces a league's weeks and their rounds as a whole (docs/features/leagues/README.md "Weeks"). The week rows keep
 * their ids (the reader's week keys); the week rounds are written anew.
 */
#[AsMessageHandler]
readonly final class SetLeagueWeeksHandler
{
    public function __construct(
        private LeagueRepository $leagueRepository,
        private LeagueWeekRepository $leagueWeekRepository,
        private LeagueWeekRoundRepository $leagueWeekRoundRepository,
        private LeagueRounds $leagueRounds,
    ) {
    }

    /**
     * @throws LeagueNotFound
     * @throws LeagueWeeksChanged
     * @throws LeagueInputRefused
     * @throws LeagueRoundRefused
     * @throws LeagueAccessDenied
     */
    public function __invoke(SetLeagueWeeks $message): void
    {
        $league = $this->leagueRepository->get($message->leagueId);
        $weeks = $this->leagueWeekRepository->ofLeague($league);
        $weekRounds = $this->leagueWeekRoundRepository->ofLeague($league);

        $currentVersion = LeagueWeeksVersion::of(LeagueWeeksVersion::settingsOf($weeks, $weekRounds));

        if (!hash_equals($currentVersion, $message->expectedVersion)) {
            throw new LeagueWeeksChanged($currentVersion);
        }

        self::checkLimits($message->weeks);

        $roundIdsInLeague = [];

        foreach ($weekRounds as $weekRound) {
            $roundIdsInLeague[$weekRound->round->id->toString()] = true;
        }

        $weeksById = [];

        foreach ($weeks as $week) {
            $weeksById[$week->id->toString()] = $week;
        }

        // Everything is checked before anything changes - a refused message leaves no entity half changed behind
        // (the transaction rolls back, the unit of work does not forget)
        $changes = [];
        $newWeeks = [];
        $newWeekRounds = [];
        $mapped = [];

        foreach ($message->weeks as $index => $setting) {
            $name = $setting->name === null || trim($setting->name) === '' ? null : League::cleanName($setting->name, 'weeks', LeagueWeek::NAME_MAX_LENGTH);

            if ($setting->id !== null) {
                $week = $weeksById[strtolower($setting->id)] ?? throw new LeagueInputRefused('weeks', LeagueInputRefused::UNKNOWN);
                unset($weeksById[strtolower($setting->id)]);
                $changes[] = [$week, $index + 1, $name, $setting];
            } else {
                $week = new LeagueWeek(Uuid::uuid7(), $league, $index + 1, $name, $setting->startsOn, $setting->counts);
                $newWeeks[] = $week;
            }

            foreach ($setting->rounds as $roundSetting) {
                $key = strtolower($roundSetting->roundId) . '|' . strtolower((string) $roundSetting->leagueDivisionId);

                if (isset($mapped[$key])) {
                    throw new LeagueRoundRefused($roundSetting->roundId, LeagueRoundRefused::DUPLICATE);
                }

                $mapped[$key] = true;
                $newWeekRounds[] = $this->leagueRounds->weekRound($league, $week, $roundSetting, $roundIdsInLeague, $message->actingPlayerId);
            }
        }

        $kept = [];

        foreach ($newWeekRounds as $weekRound) {
            $kept[$weekRound->round->id->toString()] = true;
        }

        $this->leagueRounds->assertMayLeave($league, $weekRounds, $kept, $message->actingPlayerId);

        // The week rounds are written anew
        foreach ($weekRounds as $weekRound) {
            $this->leagueWeekRoundRepository->delete($weekRound);
        }

        foreach ($changes as [$week, $position, $name, $setting]) {
            $week->change($position, $name, $setting->startsOn, $setting->counts);
        }

        foreach ($newWeeks as $week) {
            $this->leagueWeekRepository->save($week);
        }

        foreach ($newWeekRounds as $weekRound) {
            $this->leagueWeekRoundRepository->save($weekRound);
        }

        // A week left out goes with its rounds
        foreach ($weeksById as $week) {
            $this->leagueWeekRepository->delete($week);
        }
    }

    /**
     * @param list<LeagueWeekSetting> $weeks
     *
     * @throws LeagueInputRefused
     */
    private static function checkLimits(array $weeks): void
    {
        if (count($weeks) > League::MAX_WEEKS) {
            throw new LeagueInputRefused('weeks', LeagueInputRefused::TOO_MANY);
        }

        $rounds = [];

        foreach ($weeks as $week) {
            foreach ($week->rounds as $round) {
                $rounds[strtolower($round->roundId)] = true;
            }
        }

        if (count($rounds) > League::MAX_WEEK_ROUNDS) {
            throw new LeagueInputRefused('rounds', LeagueInputRefused::TOO_MANY);
        }
    }
}
