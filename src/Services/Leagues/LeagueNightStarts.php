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
 * earlier without the round page's question) - the league keeps the night in its week whatever the day. Pure.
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
     * round at the same place on the same day - follow a night whose day was changed, each at its own time, unless its
     * own row changes it. A night's evening is rarely meant to be split.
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

            $day = DateTimeImmutable::createFromFormat('!Y-m-d', $value['day']);

            // A night always has a day: an emptied date is asked again, never a silent "kept"
            if ($day === false || $day->format('Y-m-d') !== $value['day']) {
                throw new LeagueNightStartRefused($roundId, LeagueNightStartRefused::DAY);
            }

            $time = $value['time'] === '' ? null : TypedClockTime::normalize($value['time']);

            if ($value['time'] !== '' && $time === null) {
                throw new LeagueNightStartRefused($roundId, LeagueNightStartRefused::TIME);
            }

            try {
                $startsAt = RoundTimezone::toInstant($value['day'] . ' ' . ($time ?? self::NOON), $round->displayTimezone());
            } catch (InvalidLocalTime) {
                throw new LeagueNightStartRefused($roundId, LeagueNightStartRefused::CLOCK_CHANGE);
            }

            if ($startsAt->getTimestamp() !== $round->startsAt->getTimestamp() || ($time !== null) !== $round->startTimeKnown) {
                $changes[] = new LeagueNightStart($roundId, $startsAt, $time !== null);
            }
        }

        return $changes;
    }

    /**
     * The night's day and time as its "Edit" shows them - the time empty when only the day is known
     *
     * @return array{day: string, time: string}
     */
    public static function shown(CompetitionRound $round): array
    {
        $local = RoundTimezone::toLocal($round->startsAt, $round->displayTimezone());

        return ['day' => $local->format('Y-m-d'), 'time' => $round->startTimeKnown ? $local->format('H:i') : ''];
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
