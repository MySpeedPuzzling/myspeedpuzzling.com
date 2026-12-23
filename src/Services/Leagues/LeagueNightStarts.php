<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues;

use DateTimeImmutable;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Entity\LeagueWeekRound;
use SpeedPuzzling\Web\Exceptions\InvalidLocalTime;
use SpeedPuzzling\Web\Exceptions\LeagueNightStartRefused;
use SpeedPuzzling\Web\Message\EditCompetitionRound;
use SpeedPuzzling\Web\Value\League\LeagueNightStart;
use SpeedPuzzling\Web\Value\RoundTimezone;
use SpeedPuzzling\Web\Value\TypedClockTime;

/**
 * A night's day and start time on the league's weeks page (docs/features/leagues/README.md "Weeks page"): each night's
 * "Edit" carries its date and time (`weeks[n][rounds][m][day]` "Y-m-d", `[time]` as typed - "1800", "6 pm"), so a date is
 * set or changed without leaving the league. Only what differs from the round as it is now is a change, read in the
 * night's own time zone; a night shown twice (a make-up for two weeks) takes the first row that changes it. The round
 * is written by its event's own message (EditCompetitionRound: every other field kept, a secret puzzle never revealed
 * earlier without the round page's question) - the league keeps the night in its week whatever the day. A night whose
 * day is not known yet (RoundDay) shows an empty date: left empty only its time changes, a date picked makes the day
 * known, and moved to another week its start goes along (withWeekMoves()). Pure.
 *
 * @phpstan-import-type PostedWeek from LeagueWeekRows
 */
final readonly class LeagueNightStarts
{
    /** A day without a time is noon there (CompetitionRound::$startTimeKnown) */
    private const string NOON = '12:00';

    /**
     * What was typed per night: round id (lower case) => day + time, the first row of a night shown twice that differs
     *
     * @param array<mixed> $postedWeeks the request's `weeks`
     * @param array<string, CompetitionRound> $rounds by round id (lower case)
     *
     * @return array<string, array{day: string, time: string}>
     */
    public static function typed(array $postedWeeks, array $rounds): array
    {
        $typed = [];

        foreach ($postedWeeks as $week) {
            foreach (is_array($week) && is_array($week['rounds'] ?? null) ? $week['rounds'] : [] as $round) {
                if (!is_array($round) || !is_string($round['roundId'] ?? null) || !is_string($round['day'] ?? null)) {
                    continue;
                }

                $roundId = strtolower($round['roundId']);
                $value = ['day' => trim($round['day']), 'time' => is_string($round['time'] ?? null) ? trim($round['time']) : ''];
                $known = isset($rounds[$roundId]) ? self::shown($rounds[$roundId]) : null;

                // The first row that changes it - another row of the same night shows it as it was
                if (!isset($typed[$roundId]) || ($known !== null && $typed[$roundId] === $known && $value !== $known)) {
                    $typed[$roundId] = $value;
                }
            }
        }

        return $typed;
    }

    /**
     * "Also move …" (`weeks[n][rounds][m][alsoMove][]`, round ids): the other nights of one evening - another division's
     * round at the same place on the same day, or in the same week while neither day is known - follow a night whose day
     * was changed (or set), each at its own time, unless its own row changes it. An evening is rarely meant to be split.
     *
     * @param array<string, array{day: string, time: string}> $typed
     * @param array<mixed> $postedWeeks the request's `weeks`
     * @param array<string, CompetitionRound> $rounds by round id (lower case)
     *
     * @return array<string, array{day: string, time: string}>
     */
    public static function withPartners(array $typed, array $postedWeeks, array $rounds): array
    {
        $followed = $typed;

        foreach ($postedWeeks as $week) {
            foreach (is_array($week) && is_array($week['rounds'] ?? null) ? $week['rounds'] : [] as $row) {
                if (!is_array($row) || !is_string($row['roundId'] ?? null) || !is_array($row['alsoMove'] ?? null)) {
                    continue;
                }

                $roundId = strtolower($row['roundId']);
                $round = $rounds[$roundId] ?? null;
                $value = $typed[$roundId] ?? null;

                // Only a new day moves the evening
                if ($round === null || $value === null || $value['day'] === self::shown($round)['day']) {
                    continue;
                }

                foreach ($row['alsoMove'] as $partnerId) {
                    $partnerId = is_string($partnerId) ? strtolower($partnerId) : '';
                    $partner = $rounds[$partnerId] ?? null;

                    if ($partner === null || $partnerId === $roundId) {
                        continue;
                    }

                    $shown = self::shown($partner);

                    // Its own row changed it: that wins
                    if (($typed[$partnerId] ?? $shown) !== $shown || ($followed[$partnerId] ?? $shown) !== $shown) {
                        continue;
                    }

                    $followed[$partnerId] = ['day' => $value['day'], 'time' => $shown['time']];
                }
            }
        }

        return $followed;
    }

    /**
     * The new starts of the nights whose day or time was changed - only nights of events the organiser may edit
     *
     * @param array<string, array{day: string, time: string}> $typed
     * @param array<string, CompetitionRound> $rounds by round id (lower case)
     * @param callable(CompetitionRound): bool $mayEdit
     *
     * @return list<LeagueNightStart>
     *
     * @throws LeagueNightStartRefused
     */
    public static function changes(array $typed, array $rounds, callable $mayEdit): array
    {
        $changes = [];

        foreach ($typed as $roundId => $value) {
            $round = $rounds[$roundId] ?? null;

            // Unchanged: as it is (the page always posts what it shows)
            if ($round === null || $value === self::shown($round) || $mayEdit($round) === false) {
                continue;
            }

            // A night whose day is not known yet keeps it unknown while its date stays empty - only its time changes,
            // at its week's first day (RoundDay); a date picked for it makes its day known
            $dayStaysUnknown = $round->dayKnown === false && $value['day'] === '';
            $dayText = $dayStaysUnknown ? RoundTimezone::toLocal($round->startsAt, $round->displayTimezone())->format('Y-m-d') : $value['day'];
            $day = DateTimeImmutable::createFromFormat('!Y-m-d', $dayText);

            // A night always has a day: an emptied date is asked again, never a silent "kept"
            if ($day === false || $day->format('Y-m-d') !== $dayText) {
                throw new LeagueNightStartRefused($roundId, LeagueNightStartRefused::DAY);
            }

            $time = $value['time'] === '' ? null : TypedClockTime::normalize($value['time']);

            if ($value['time'] !== '' && $time === null) {
                throw new LeagueNightStartRefused($roundId, LeagueNightStartRefused::TIME);
            }

            try {
                $startsAt = RoundTimezone::toInstant($dayText . ' ' . ($time ?? self::NOON), $round->displayTimezone());
            } catch (InvalidLocalTime) {
                throw new LeagueNightStartRefused($roundId, LeagueNightStartRefused::CLOCK_CHANGE);
            }

            if ($startsAt->getTimestamp() !== $round->startsAt->getTimestamp() || ($time !== null) !== $round->startTimeKnown || $dayStaysUnknown === $round->dayKnown) {
                $changes[] = new LeagueNightStart($roundId, $startsAt, $time !== null, dayKnown: !$dayStaysUnknown);
            }
        }

        return $changes;
    }

    /**
     * A night whose day is not known yet is played in the week its start is in (RoundDay): moved to another week, its
     * start moves to that week's first day at the same time - with the time typed for it, if one was. A night given a
     * date, a week without a first day or a night in no regular row is left as it is.
     *
     * @param list<LeagueNightStart> $starts what was typed (changes())
     * @param list<PostedWeek> $before the saved weeks
     * @param list<PostedWeek> $after the weeks as saved now
     * @param array<string, CompetitionRound> $rounds by round id (lower case)
     *
     * @return list<LeagueNightStart>
     */
    public static function withWeekMoves(array $starts, array $before, array $after, array $rounds, callable $mayEdit): array
    {
        $weekBefore = self::regularWeekOf($before);
        $weekAfter = self::regularWeekOf($after);
        $byRound = [];

        foreach ($starts as $start) {
            $byRound[strtolower($start->roundId)] = $start;
        }

        foreach ($rounds as $roundId => $round) {
            $typed = $byRound[$roundId] ?? null;
            $from = $weekBefore[$roundId] ?? null;
            $to = $weekAfter[$roundId] ?? null;

            if ($round->dayKnown || ($typed !== null && $typed->dayKnown) || $from === null || $to === null || $from['id'] === $to['id'] || $to['startsOn'] === '' || $mayEdit($round) === false) {
                continue;
            }

            $timezone = $round->displayTimezone();
            $local = RoundTimezone::toLocal($typed->startsAt ?? $round->startsAt, $timezone);

            try {
                $startsAt = RoundTimezone::toInstant($to['startsOn'] . ' ' . $local->format('H:i'), $timezone);
            } catch (InvalidLocalTime) {
                continue;
            }

            $byRound[$roundId] = new LeagueNightStart($roundId, $startsAt, $typed->timeKnown ?? $round->startTimeKnown, dayKnown: false);
        }

        return array_values($byRound);
    }

    /**
     * @param list<PostedWeek> $weeks
     *
     * @return array<string, array{id: string, startsOn: string}> round id (lower case) => the first week it is a regular night of
     */
    private static function regularWeekOf(array $weeks): array
    {
        $of = [];

        foreach ($weeks as $week) {
            foreach ($week['rounds'] as $round) {
                if ($round['makeUp'] === false) {
                    $of[strtolower($round['roundId'])] ??= ['id' => strtolower($week['id']), 'startsOn' => $week['startsOn']];
                }
            }
        }

        return $of;
    }

    /**
     * The night's day and time as its "Edit" shows them - the time empty when only the day is known, the day empty when
     * it is not known yet (RoundDay)
     *
     * @return array{day: string, time: string}
     */
    public static function shown(CompetitionRound $round): array
    {
        $local = RoundTimezone::toLocal($round->startsAt, $round->displayTimezone());

        return ['day' => $round->dayKnown ? $local->format('Y-m-d') : '', 'time' => $round->startTimeKnown ? $local->format('H:i') : ''];
    }

    /**
     * The event's own edit of the round: only its start, every other field kept as the round has it under the lock
     */
    public static function edit(CompetitionRound $round, LeagueNightStart $start): EditCompetitionRound
    {
        return new EditCompetitionRound(
            roundId: $round->id->toString(),
            competitionId: $round->competition->id->toString(),
            name: $round->name,
            minutesLimit: $round->minutesLimit ?? 0,
            startsAt: $start->startsAt,
            timezone: $round->timezone ?? $round->displayTimezone(),
            badgeBackgroundColor: $round->badgeBackgroundColor,
            badgeTextColor: $round->badgeTextColor,
            category: $round->category,
            resultsLink: $round->resultsLink,
            keepFields: array_values(array_diff(EditCompetitionRound::FIELDS, ['startsAt'])),
            startTimeKnown: $start->timeKnown,
            dayKnown: $start->dayKnown,
        );
    }

    /**
     * The rounds of the league's nights by id (lower case)
     *
     * @param list<LeagueWeekRound> $weekRounds
     *
     * @return array<string, CompetitionRound>
     */
    public static function roundsOf(array $weekRounds): array
    {
        $rounds = [];

        foreach ($weekRounds as $weekRound) {
            $rounds[strtolower($weekRound->round->id->toString())] = $weekRound->round;
        }

        return $rounds;
    }
}
