<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues;

use DateTimeImmutable;
use DateTimeZone;
use SpeedPuzzling\Web\Entity\LeagueWeekRound;
use SpeedPuzzling\Web\Results\LeagueManage\LeagueNight;
use SpeedPuzzling\Web\Services\EventsPage\EventsPageDates;
use SpeedPuzzling\Web\Services\RoundWeekOf;
use SpeedPuzzling\Web\Value\League\LeaguePlaceName;
use SpeedPuzzling\Web\Value\League\LeagueSeasonWord;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * What a save of the weeks page did, in words ("Tue, 15 Dec is now in Week 4.") and where on the page it is - the
 * organiser lands there (docs/features/organizer-pages.md "After a save"). Several things at once: "Weeks saved.", at the
 * first of them - but a week removed after its nights were moved is told with where they are now.
 *
 * @phpstan-import-type PostedWeek from LeagueWeekRows
 */
readonly final class LeagueWeeksChange
{
    public function __construct(
        private EventsPageDates $eventsPageDates,
        private TranslatorInterface $translator,
        private RoundWeekOf $roundWeekOf,
        private LeagueWords $leagueWords,
    ) {
    }

    /**
     * @param list<PostedWeek> $before
     * @param list<PostedWeek> $after
     * @param list<LeagueWeekRound> $weekRounds the nights before and after
     * @param array<string, string> $renames the place's name before => after (empty: no place was renamed)
     * @param LeagueSeasonWord $word what the league calls a date of its season (moving-divisions.md Part 4)
     *
     * @return array{message: string, target: string}
     */
    public function of(array $before, array $after, array $weekRounds, array $renames, LeagueSeasonWord $word): array
    {
        $labels = [];
        $days = [];

        // The night's place as it is now - the one before only for a night that is gone
        foreach ($weekRounds as $weekRound) {
            $labels[$weekRound->round->id->toString()] = $this->labelOf($weekRound);
            $days[$weekRound->round->id->toString()] = $this->dayOf($weekRound);
        }

        $changes = [];
        $weeksBefore = self::byId($before);
        $weeksAfter = self::byId($after);

        foreach (array_diff_key($weeksAfter, $weeksBefore) as $addedId => $week) {
            $changes[] = ['week_added', ['%week%' => $this->nameOf($week, $word)], 'week-' . $addedId];
        }

        foreach (array_diff_key($weeksBefore, $weeksAfter) as $week) {
            $changes[] = ['week_removed', ['%week%' => $this->nameOf($week, $word)], self::weekAt($after, $week['number'])];
        }

        $nightsBefore = self::nights($weeksBefore, $renames);
        $nightsAfter = self::nights($weeksAfter, []);
        $outOfRemovedWeek = 0;

        foreach ($nightsAfter as $roundId => $night) {
            $was = $nightsBefore[$roundId] ?? null;

            if ($was !== null && $was['weeks'] === $night['weeks'] && $was['choices'] === $night['choices']) {
                continue;
            }

            $moved = $was === null || $was['weeks'] !== $night['weeks'];
            $left = $was !== null && array_diff($was['weeks'], array_keys($weeksAfter)) !== [] && array_diff($night['weeks'], $was['weeks']) !== [];
            $outOfRemovedWeek += $left ? 1 : 0;
            $elsewhere = !$moved && count($night['places']) === 1 && $night['places'] !== $was['places'] && reset($night['places']) !== '';
            $changes[] = [
                $moved ? 'night_in_week' : ($elsewhere ? 'night_at_place' : 'night_saved'),
                ['%night%' => ($elsewhere ? $days[$roundId] ?? null : $labels[$roundId] ?? null) ?? '', '%place%' => reset($night['places']), '%week%' => implode(', ', array_map(fn (string $id): string => $left ? $this->renumberedNameOf($weeksAfter[$id], $weeksBefore[$id] ?? null, $word) : $this->nameOf($weeksAfter[$id], $word), $night['weeks']))],
                LeagueWeekRows::anchor($roundId),
            ];
        }

        foreach (array_diff_key($nightsBefore, $nightsAfter) as $roundId => $night) {
            $left = array_values(array_filter($night['weeks'], static fn (string $id): bool => isset($weeksAfter[$id])));

            // Gone with its week: the week says it
            if ($left !== []) {
                $changes[] = ['night_removed', ['%night%' => $labels[$roundId] ?? ''], 'week-' . $left[0]];
            }
        }

        foreach (array_intersect_key($weeksAfter, $weeksBefore) as $id => $week) {
            if ([$week['name'], $week['startsOn'], $week['counts']] !== [$weeksBefore[$id]['name'], $weeksBefore[$id]['startsOn'], $weeksBefore[$id]['counts']]) {
                $changes[] = ['week_saved', ['%week%' => $this->nameOf($week, $word)], 'week-' . $id];
            }
        }

        $orderBefore = array_keys(array_intersect_key($weeksBefore, $weeksAfter));
        $orderAfter = array_keys(array_intersect_key($weeksAfter, $weeksBefore));

        if ($orderBefore !== $orderAfter) {
            $first = array_keys(array_diff_assoc($orderAfter, $orderBefore))[0];
            $changes[] = ['order_saved', [], 'week-' . $orderAfter[$first]];
        }

        foreach ($renames as $to) {
            $changes[] = ['place_renamed', ['%place%' => $to], 'places'];
        }

        if (count($changes) === 1) {
            [$key, $parameters, $target] = $changes[0];

            return ['message' => $this->leagueWords->trans('league_manage.weeks.done.' . $key, $word, $parameters), 'target' => $target];
        }

        if ($outOfRemovedWeek > 0) {
            $told = array_filter($changes, static fn (array $change): bool => in_array($change[0], ['week_removed', 'night_in_week'], true));
            $sentences = array_map(fn (array $change): string => $this->leagueWords->trans('league_manage.weeks.done.' . $change[0], $word, $change[1]), $told);

            if (count($told) < count($changes)) {
                $sentences[] = $this->leagueWords->trans('league_manage.weeks.saved', $word);
            }

            return ['message' => implode(' ', $sentences), 'target' => $changes[0][2]];
        }

        return ['message' => $this->leagueWords->trans('league_manage.weeks.saved', $word), 'target' => $changes[0][2] ?? ''];
    }

    /**
     * "Tue, 15 Dec, Old Mill Taproom" - how a message names a night
     */
    public function labelOf(LeagueWeekRound $weekRound): string
    {
        return implode(', ', array_filter([$this->dayOf($weekRound), $weekRound->place ?? ''], static fn (string $part): bool => $part !== ''));
    }

    private function dayOf(LeagueWeekRound $weekRound): string
    {
        // Its day not known yet: its week, never a made-up day (RoundDay)
        if ($weekRound->round->dayKnown === false) {
            return $this->roundWeekOf->format($weekRound->round->startsAt, $weekRound->round->displayTimezone(), 'MMMd', inline: true);
        }

        $day = $weekRound->round->startsAt->setTimezone(new DateTimeZone($weekRound->round->displayTimezone()))->format('Y-m-d');

        return $this->eventsPageDates->format(new DateTimeImmutable($day, new DateTimeZone('UTC')), 'MMMEd');
    }

    public function labelOfNew(LeagueNight $night): string
    {
        $day = $night->dayKnown ? $this->eventsPageDates->format($night->day, 'MMMEd') : $this->roundWeekOf->format($night->startsAt, $night->timezone, 'MMMd', inline: true);

        return $day . ', ' . ($night->ownName !== '' ? $night->ownName : $night->competitionName);
    }

    /**
     * "Week 2" - the weeks a night is in; '' when none
     *
     * @param list<PostedWeek> $weeks
     */
    public function weeksOf(string $roundId, array $weeks, LeagueSeasonWord $word): string
    {
        return implode(', ', array_map(
            fn (array $week): string => $this->nameOf($week, $word),
            array_values(array_filter(self::byId($weeks), static fn (array $week): bool => in_array($roundId, array_column($week['rounds'], 'roundId'), true))),
        ));
    }

    /**
     * @param array{name: string, number: int, ...} $week
     */
    private function nameOf(array $week, LeagueSeasonWord $word): string
    {
        return $week['name'] !== '' ? $week['name'] : $this->leagueWords->trans('league_manage.week_label', $word, ['%n%' => $week['number']]);
    }

    /**
     * "Week 1, from Mon, 14 Dec" when the removed week gave this one another number than the organiser chose it by
     *
     * @param array{name: string, number: int, startsOn: string, ...} $week
     * @param null|array{number: int, ...} $before
     */
    private function renumberedNameOf(array $week, null|array $before, LeagueSeasonWord $word): string
    {
        $name = $this->nameOf($week, $word);

        if ($week['name'] !== '' || $week['startsOn'] === '' || $before === null || $before['number'] === $week['number']) {
            return $name;
        }

        $day = $this->eventsPageDates->format(new DateTimeImmutable($week['startsOn'], new DateTimeZone('UTC')), 'MMMEd');

        return $name . ', ' . $this->translator->trans('league_manage.weeks.from', ['%date%' => $day]);
    }

    /**
     * @param list<PostedWeek> $weeks
     *
     * @return array<string, array{id: string, name: string, startsOn: string, counts: bool, rounds: list<array{roundId: string, divisionId: null|string, makeUp: bool, place: string, sideId: null|string}>, number: int}>
     */
    private static function byId(array $weeks): array
    {
        $byId = [];

        foreach ($weeks as $index => $week) {
            $byId[$week['id']] = [...$week, 'number' => $index + 1];
        }

        return $byId;
    }

    /**
     * @param list<PostedWeek> $weeks
     */
    private static function weekAt(array $weeks, int $number): string
    {
        $week = $weeks[$number - 1] ?? $weeks[count($weeks) - 1] ?? null;

        return $week !== null ? 'week-' . $week['id'] : '';
    }

    /**
     * @param array<string, array{rounds: list<array{roundId: string, divisionId: null|string, makeUp: bool, place: string, sideId: null|string}>, ...}> $weeks
     * @param array<string, string> $renames a renamed place is no change of its nights
     *
     * @return array<string, array{weeks: list<string>, choices: list<string>, places: array<string, string>}>
     */
    private static function nights(array $weeks, array $renames): array
    {
        $nights = [];

        foreach ($weeks as $weekId => $week) {
            foreach ($week['rounds'] as $round) {
                $place = $renames[LeaguePlaceName::key($round['place'])] ?? $round['place'];
                $nights[$round['roundId']]['weeks'][$weekId] = $weekId;
                $nights[$round['roundId']]['places'][LeaguePlaceName::key($place)] = $place;
                $nights[$round['roundId']]['choices'][] = implode('|', [$round['divisionId'] ?? '', $round['makeUp'] ? '1' : '0', LeaguePlaceName::key($place), $round['sideId'] ?? '']);
            }
        }

        return array_map(static function (array $night): array {
            sort($night['choices']);

            return ['weeks' => array_values($night['weeks']), 'choices' => $night['choices'], 'places' => $night['places']];
        }, $nights);
    }
}
