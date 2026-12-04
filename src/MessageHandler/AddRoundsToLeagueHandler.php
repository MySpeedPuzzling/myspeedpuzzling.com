<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\MessageHandler;

use DateTimeImmutable;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\League;
use SpeedPuzzling\Web\Entity\LeagueWeek;
use SpeedPuzzling\Web\Entity\LeagueWeekRound;
use SpeedPuzzling\Web\Exceptions\LeagueAccessDenied;
use SpeedPuzzling\Web\Exceptions\LeagueInputRefused;
use SpeedPuzzling\Web\Exceptions\LeagueNotFound;
use SpeedPuzzling\Web\Exceptions\LeagueRoundRefused;
use SpeedPuzzling\Web\Message\AddRoundsToLeague;
use SpeedPuzzling\Web\Repository\LeagueRepository;
use SpeedPuzzling\Web\Repository\LeagueWeekRepository;
use SpeedPuzzling\Web\Repository\LeagueWeekRoundRepository;
use SpeedPuzzling\Web\Services\Leagues\LeagueRounds;
use SpeedPuzzling\Web\Value\League\LeagueWeekRoundSetting;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * "Add these nights to my league" (docs/features/leagues/README.md "Weeks"): appends rounds to weeks. An explicit week
 * wins. Else the puzzle comes first (J15): a round whose puzzles are none of the regular puzzles of its by-date week and
 * are exactly the regular puzzles of one earlier week of its division joins that week as a make-up. Else the date: the
 * week its local day falls in (starts_on ≤ day < starts_on + 7), or a new week starting that day, placed among the
 * dated weeks by date.
 */
#[AsMessageHandler]
readonly final class AddRoundsToLeagueHandler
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
     * @throws LeagueInputRefused
     * @throws LeagueRoundRefused
     * @throws LeagueAccessDenied
     */
    public function __invoke(AddRoundsToLeague $message): void
    {
        $league = $this->leagueRepository->get($message->leagueId);
        $weeks = $this->leagueWeekRepository->ofLeague($league);
        $weekRounds = $this->leagueWeekRoundRepository->ofLeague($league);

        if (count($weekRounds) + count($message->rounds) > League::MAX_WEEK_ROUNDS) {
            throw new LeagueInputRefused('rounds', LeagueInputRefused::TOO_MANY);
        }

        $roundIdsInLeague = [];
        $mapped = [];
        $regularRounds = [];

        foreach ($weekRounds as $weekRound) {
            $roundIdsInLeague[$weekRound->round->id->toString()] = true;
            $mapped[$weekRound->round->id->toString() . '|' . (string) $weekRound->leagueDivision?->id->toString()] = true;

            if ($weekRound->makeUp === false) {
                $regularRounds[] = $weekRound;
            }
        }

        $regular = null;

        // Everything is checked before anything is saved - a refused message leaves nothing half added in the unit of
        // work
        $newWeeks = [];
        $newWeekRounds = [];

        foreach ($message->rounds as $toAdd) {
            $setting = $toAdd->round;
            $key = strtolower($setting->roundId) . '|' . strtolower((string) $setting->leagueDivisionId);

            if (isset($mapped[$key])) {
                throw new LeagueRoundRefused($setting->roundId, LeagueRoundRefused::DUPLICATE);
            }

            $mapped[$key] = true;

            if ($toAdd->weekId !== null) {
                $week = self::weekById($weeks, $toAdd->weekId) ?? throw new LeagueInputRefused('weekId', LeagueInputRefused::UNKNOWN);
            } else {
                $round = $this->leagueRounds->round($setting->roundId);
                $day = LeagueRounds::localDay($round);
                $week = self::weekByDay($weeks, $day);
                $regular ??= $this->regularPuzzles($regularRounds);
                $earlierWeek = self::makeUpWeek($weeks, $week, $day, (string) $setting->leagueDivisionId, $this->leagueRounds->puzzleIds($round), $regular);

                if ($earlierWeek !== null) {
                    $week = $earlierWeek;
                    $setting = new LeagueWeekRoundSetting($setting->roundId, $setting->leagueDivisionId, makeUp: true, place: $setting->place, sideId: $setting->sideId);
                } elseif ($week === null) {
                    if (count($weeks) >= League::MAX_WEEKS) {
                        throw new LeagueInputRefused('weeks', LeagueInputRefused::TOO_MANY);
                    }

                    $week = new LeagueWeek(Uuid::uuid7(), $league, count($weeks) + 1, null, $day);
                    $weeks[] = $week;
                    $newWeeks[] = $week;
                }
            }

            $weekRound = $this->leagueRounds->weekRound($league, $week, $setting, $roundIdsInLeague, $message->actingPlayerId);
            $newWeekRounds[] = $weekRound;

            if ($weekRound->makeUp === false) {
                $regularRounds[] = $weekRound;

                if ($regular !== null) {
                    foreach ($this->leagueRounds->puzzleIds($weekRound->round) as $puzzleId) {
                        $regular[self::weekKey($week, $setting->leagueDivisionId)][$puzzleId] = true;
                    }
                }
            }
        }

        foreach ($newWeeks as $week) {
            $this->leagueWeekRepository->save($week);
        }

        foreach ($newWeekRounds as $weekRound) {
            $this->leagueWeekRoundRepository->save($weekRound);
        }

        if ($newWeeks !== []) {
            self::renumber($weeks);
        }
    }

    /**
     * @param list<LeagueWeekRound> $regularRounds
     *
     * @return array<string, array<string, true>> week|division => the puzzles of its regular rounds
     */
    private function regularPuzzles(array $regularRounds): array
    {
        $regular = [];

        foreach ($regularRounds as $weekRound) {
            foreach ($this->leagueRounds->puzzleIds($weekRound->round) as $puzzleId) {
                $regular[self::weekKey($weekRound->week, $weekRound->leagueDivision?->id->toString())][$puzzleId] = true;
            }
        }

        return $regular;
    }

    private static function weekKey(LeagueWeek $week, null|string $divisionId): string
    {
        return $week->id->toString() . '|' . strtolower((string) $divisionId);
    }

    /**
     * The earlier week a round is a make-up for (J15, Q17): its puzzles are none of the regular puzzles of its by-date
     * week and exactly the regular puzzles of ONE earlier week of the division. Under rotation (every week holds the
     * same pool) no week matches - the organiser maps make-ups by hand.
     *
     * @param list<LeagueWeek> $weeks
     * @param list<string> $puzzleIds sorted
     * @param array<string, array<string, true>> $regular
     */
    private static function makeUpWeek(array $weeks, null|LeagueWeek $dateWeek, DateTimeImmutable $day, string $divisionId, array $puzzleIds, array $regular): null|LeagueWeek
    {
        if ($puzzleIds === []) {
            return null;
        }

        if ($dateWeek !== null && array_intersect($puzzleIds, array_keys($regular[self::weekKey($dateWeek, $divisionId)] ?? [])) !== []) {
            return null;
        }

        $match = null;

        foreach ($weeks as $week) {
            $earlier = $week->startsOn !== null
                ? $week->startsOn->format('Y-m-d') < $day->format('Y-m-d')
                : $dateWeek !== null && $week->position < $dateWeek->position;

            if ($week === $dateWeek || $earlier === false) {
                continue;
            }

            $weekPuzzles = array_map(strval(...), array_keys($regular[self::weekKey($week, $divisionId)] ?? []));
            sort($weekPuzzles);

            if ($weekPuzzles === $puzzleIds) {
                if ($match !== null) {
                    return null;
                }

                $match = $week;
            }
        }

        return $match;
    }

    /**
     * @param list<LeagueWeek> $weeks
     */
    private static function weekById(array $weeks, string $weekId): null|LeagueWeek
    {
        foreach ($weeks as $week) {
            if ($week->id->toString() === strtolower($weekId)) {
                return $week;
            }
        }

        return null;
    }

    /**
     * @param list<LeagueWeek> $weeks
     */
    private static function weekByDay(array $weeks, DateTimeImmutable $day): null|LeagueWeek
    {
        foreach ($weeks as $week) {
            if (LeagueRounds::weekCovers($week, $day)) {
                return $week;
            }
        }

        return null;
    }

    /**
     * The new weeks placed by date: the dated weeks take the dated weeks' places in the order of their dates; a week
     * without a date keeps its place.
     *
     * @param list<LeagueWeek> $weeks the existing ones by position, then the new ones
     */
    private static function renumber(array $weeks): void
    {
        $dated = array_values(array_filter($weeks, static fn (LeagueWeek $week): bool => $week->startsOn !== null));
        usort($dated, static fn (LeagueWeek $a, LeagueWeek $b): int => [$a->startsOn?->format('Y-m-d'), $a->position] <=> [$b->startsOn?->format('Y-m-d'), $b->position]);

        $next = 0;

        foreach ($weeks as $index => $week) {
            if ($week->startsOn !== null) {
                $weeks[$index] = $dated[$next++];
            }
        }

        foreach ($weeks as $index => $week) {
            $week->moveTo($index + 1);
        }
    }
}
