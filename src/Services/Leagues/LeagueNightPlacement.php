<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues;

use DateTimeImmutable;
use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Entity\League;
use SpeedPuzzling\Web\Entity\LeagueWeek;
use SpeedPuzzling\Web\Entity\LeagueWeekRound;
use SpeedPuzzling\Web\Exceptions\LeagueInputRefused;
use SpeedPuzzling\Web\Exceptions\LeagueRoundRefused;
use SpeedPuzzling\Web\Results\League\LeagueNightPlaced;
use SpeedPuzzling\Web\Value\League\LeagueRoundToAdd;
use SpeedPuzzling\Web\Value\League\LeagueWeekRoundSetting;

/**
 * Where "Add these nights to my league" puts each night (docs/features/leagues/README.md "Weeks") - the one rule, for
 * AddRoundsToLeague and for the add-nights page, which shows it before saving (moving-divisions.md Part 5). Writes
 * nothing: a new week is an unsaved LeagueWeek the handler saves.
 *
 * An explicit week wins. "A new week of its own" (`LeagueRoundToAdd::$newWeek`) starts a week on the night's day (one
 * for all divisions of the night), never a make-up. Else the puzzle comes first (J15): a round whose puzzles are none of
 * the regular puzzles of its by-date week and are exactly the regular puzzles of one earlier week of its division joins
 * that week as a make-up. Else the date: the week its local day falls in (starts_on ≤ day < starts_on + 7), or a new
 * week starting that day, placed among the dated weeks by date. A season that plays the same puzzles again and again
 * has no make-ups to find: there the date alone decides (rotating()).
 */
readonly final class LeagueNightPlacement
{
    // The same puzzles in so many different weeks are the season's way to play, not make-ups of one week
    private const int WEEKS_OF_A_ROTATION = 3;

    public function __construct(
        private LeagueRounds $leagueRounds,
    ) {
    }

    /**
     * @param list<LeagueWeek> $weeks the league's weeks by position
     * @param list<LeagueWeekRound> $weekRounds the league's nights
     * @param list<LeagueRoundToAdd> $toAdd
     *
     * @return array{placed: list<LeagueNightPlaced>, weeks: list<LeagueWeek>, newWeeks: list<LeagueWeek>} `weeks` = the
     *     existing ones by position, then the new ones
     *
     * @throws LeagueInputRefused
     * @throws LeagueRoundRefused
     */
    public function plan(League $league, array $weeks, array $weekRounds, array $toAdd): array
    {
        $mapped = [];
        $regularRounds = [];

        foreach ($weekRounds as $weekRound) {
            $mapped[$weekRound->round->id->toString() . '|' . (string) $weekRound->leagueDivision?->id->toString()] = true;

            if ($weekRound->makeUp === false) {
                $regularRounds[] = $weekRound;
            }
        }

        $regular = null;
        // Regular nights this message placed before the regular puzzles were read - they count for a later automatic
        // night's make-up check as the existing ones do (week, division, round id - read only when such a night comes)
        $placedRegular = [];
        $rotating = null;
        $newWeeks = [];
        $ownWeeks = [];
        $placed = [];

        foreach ($toAdd as $one) {
            $setting = $one->round;
            $key = strtolower($setting->roundId) . '|' . strtolower((string) $setting->leagueDivisionId);

            if (isset($mapped[$key])) {
                throw new LeagueRoundRefused($setting->roundId, LeagueRoundRefused::DUPLICATE);
            }

            $mapped[$key] = true;
            $round = null;

            if ($one->weekId !== null) {
                if ($one->newWeek) {
                    throw new LeagueInputRefused('newWeek', LeagueInputRefused::UNKNOWN);
                }

                $week = self::weekById($weeks, $one->weekId) ?? throw new LeagueInputRefused('weekId', LeagueInputRefused::UNKNOWN);
            } elseif ($one->newWeek) {
                // One new week for the night, whatever division it is added for
                $round = $this->leagueRounds->round($setting->roundId);
                $week = $ownWeeks[$round->id->toString()] ?? null;

                if ($week === null) {
                    if (count($weeks) >= League::MAX_WEEKS) {
                        throw new LeagueInputRefused('weeks', LeagueInputRefused::TOO_MANY);
                    }

                    $week = new LeagueWeek(Uuid::uuid7(), $league, count($weeks) + 1, null, LeagueRounds::localDay($round));
                    $weeks[] = $week;
                    $newWeeks[] = $week;
                    $ownWeeks[$round->id->toString()] = $week;
                }

                $setting = new LeagueWeekRoundSetting($setting->roundId, $setting->leagueDivisionId, makeUp: false, place: $setting->place, sideId: $setting->sideId);
            } else {
                $round = $this->leagueRounds->round($setting->roundId);
                $day = LeagueRounds::localDay($round);
                $week = self::weekByDay($weeks, $day);
                if ($regular === null) {
                    $regular = $this->regularPuzzles($regularRounds);

                    foreach ($placedRegular as [$placedWeek, $placedDivisionId, $placedRoundId]) {
                        foreach ($this->leagueRounds->puzzleIds($this->leagueRounds->round($placedRoundId)) as $puzzleId) {
                            $regular[self::weekKey($placedWeek, $placedDivisionId)][$puzzleId] = true;
                        }
                    }
                }

                $rotating ??= $this->rotating($weeks, $weekRounds, $toAdd);
                $earlierWeek = isset($rotating[$key])
                    ? null
                    : self::makeUpWeek($weeks, $week, $day, (string) $setting->leagueDivisionId, $this->leagueRounds->puzzleIds($round), $regular);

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

            $placed[] = new LeagueNightPlaced($setting, $week, in_array($week, $newWeeks, true));

            if ($setting->makeUp === false) {
                if ($regular !== null) {
                    foreach ($this->leagueRounds->puzzleIds($round ?? $this->leagueRounds->round($setting->roundId)) as $puzzleId) {
                        $regular[self::weekKey($week, $setting->leagueDivisionId)][$puzzleId] = true;
                    }
                } else {
                    $placedRegular[] = [$week, $setting->leagueDivisionId, $setting->roundId];
                }
            }
        }

        return ['placed' => $placed, 'weeks' => $weeks, 'newWeeks' => $newWeeks];
    }

    /**
     * The nights to add that belong to a rotation - the same puzzles on the tables week after week, so their puzzles say
     * nothing about the week: the night's exact set is held by nights of its division in three or more different weeks, and
     * its own week - or three weeks of them - has no night of the division with other puzzles (one make-up night for all
     * divisions brings another division's puzzles into a week and ends no rotation). Every night counts in the week of its date, those of
     * the league and those of the message together (a week it would start included), so the order of the nights does not
     * matter.
     *
     * @param list<LeagueWeek> $weeks
     * @param list<LeagueWeekRound> $weekRounds
     * @param list<LeagueRoundToAdd> $toAdd
     *
     * @return array<string, true> "round id|division id"
     */
    private function rotating(array $weeks, array $weekRounds, array $toAdd): array
    {
        /** @var list<DateTimeImmutable> $newStarts */
        $newStarts = [];
        /** @var array<string, array<string, array<string, true>>> $setsOf division => week => sets of puzzles on its nights */
        $setsOf = [];
        $places = [];
        $puzzlesOfRound = [];

        // The message first: its weeks start on its own nights, in their order
        $nights = [
            ...array_map(fn (LeagueRoundToAdd $one): array => [$this->leagueRounds->round($one->round->roundId), $one->round->leagueDivisionId, null], $toAdd),
            ...array_map(static fn (LeagueWeekRound $one): array => [$one->round, $one->leagueDivision?->id->toString(), $one->week->startsOn === null ? $one->week : null], $weekRounds),
        ];

        foreach ($nights as [$round, $divisionId, $undatedWeek]) {
            $roundId = $round->id->toString();
            $puzzlesOfRound[$roundId] ??= implode('|', $this->leagueRounds->puzzleIds($round));

            if ($puzzlesOfRound[$roundId] === '') {
                continue;
            }

            $day = LeagueRounds::localDay($round);
            // A week without a date holds its nights whatever their day
            $week = $undatedWeek ?? self::weekByDay($weeks, $day);

            if ($week !== null) {
                $weekKey = $week->id->toString();
            } else {
                $start = array_find($newStarts, static fn (DateTimeImmutable $start): bool => $start <= $day && $day < $start->modify('+7 days'));

                if ($start === null) {
                    $start = $day;
                    $newStarts[] = $day;
                }

                $weekKey = $start->format('Y-m-d');
            }

            $divisionId = strtolower((string) $divisionId);
            $setsOf[$divisionId][$weekKey][$puzzlesOfRound[$roundId]] = true;
            $places[$roundId . '|' . $divisionId] = [$divisionId, $weekKey, $puzzlesOfRound[$roundId]];
        }

        $rotating = [];

        foreach ($toAdd as $one) {
            $key = strtolower($one->round->roundId) . '|' . strtolower((string) $one->round->leagueDivisionId);

            if (!isset($places[$key])) {
                continue;
            }

            [$divisionId, $weekKey, $set] = $places[$key];
            $weeksWithIt = array_filter($setsOf[$divisionId], static fn (array $sets): bool => isset($sets[$set]));
            $weeksOfItAlone = array_filter($weeksWithIt, static fn (array $sets): bool => count($sets) === 1);

            if (count($weeksWithIt) >= self::WEEKS_OF_A_ROTATION && (isset($weeksOfItAlone[$weekKey]) || count($weeksOfItAlone) >= self::WEEKS_OF_A_ROTATION)) {
                $rotating[$key] = true;
            }
        }

        return $rotating;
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
     * week and exactly the regular puzzles of ONE earlier week of the division. Under rotation nobody asks here
     * (rotating()) - the organiser maps make-ups by hand.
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
    public static function renumber(array $weeks): void
    {
        foreach (self::positions($weeks) as $weekId => $position) {
            foreach ($weeks as $week) {
                if ($week->id->toString() === $weekId) {
                    $week->moveTo($position);
                }
            }
        }
    }

    /**
     * The positions renumber() gives - for the page, which shows them before saving.
     *
     * @param list<LeagueWeek> $weeks the existing ones by position, then the new ones
     *
     * @return array<string, int> week id => position
     */
    public static function positions(array $weeks): array
    {
        $dated = array_values(array_filter($weeks, static fn (LeagueWeek $week): bool => $week->startsOn !== null));
        usort($dated, static fn (LeagueWeek $a, LeagueWeek $b): int => [$a->startsOn?->format('Y-m-d'), $a->position] <=> [$b->startsOn?->format('Y-m-d'), $b->position]);

        $next = 0;

        foreach ($weeks as $index => $week) {
            if ($week->startsOn !== null) {
                $weeks[$index] = $dated[$next++];
            }
        }

        $positions = [];

        foreach ($weeks as $index => $week) {
            $positions[$week->id->toString()] = $index + 1;
        }

        return $positions;
    }
}
