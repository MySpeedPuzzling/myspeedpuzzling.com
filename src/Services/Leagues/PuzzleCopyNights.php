<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues;

use DateTimeImmutable;
use DateTimeZone;
use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Entity\CompetitionRound;
use SpeedPuzzling\Web\Query\GetNightsForPuzzleCopy;
use SpeedPuzzling\Web\Results\LeagueManage\PuzzleCopyNight;
use SpeedPuzzling\Web\Value\PuzzleCopyEffect;
use SpeedPuzzling\Web\Value\RoundDay;
use SpeedPuzzling\Web\Value\RoundPuzzleSet;

/**
 * THE rule for which nights may take the puzzles of another one (docs/features/leagues/puzzle-plan.md "One night's
 * puzzles on others") - asked by the button on the night's Puzzles page, by the page with the list and once more by the
 * handler under its locks: nights of the same league that have not begun (GetNightsForPuzzleCopy: no result, no
 * stopwatch, not online), of events the viewer edits. Later today counts: two places often play on one evening.
 */
readonly final class PuzzleCopyNights
{
    public function __construct(
        private GetNightsForPuzzleCopy $getNightsForPuzzleCopy,
        private LeagueHomeAccess $leagueHomeAccess,
        private LeagueWords $leagueWords,
        private ClockInterface $clock,
    ) {
    }

    /**
     * @return array<string, PuzzleCopyNight> by round id, by start
     */
    public function of(CompetitionRound $round, string $viewerPlayerId): array
    {
        if ($round->competition->isOnline || $round->roundPuzzles->isEmpty()) {
            return [];
        }

        $source = RoundPuzzleSet::ofRound($round);
        $now = $this->clock->now();
        $found = $this->getNightsForPuzzleCopy->ofRound($round->id->toString());
        // A night of two leagues: "Week 3" alone would not say of which
        $severalLeagues = count(array_unique(array_merge(...array_map(static fn (array $night): array => array_column($night['placed'], 'league_id'), array_values($found))))) > 1;
        $nights = [];

        foreach ($found as $roundId => $night) {
            $timezone = new DateTimeZone($night['timezone']);
            $lastStart = RoundDay::latestStart($night['starts_at'], $night['day_known']);

            $toCome = $night['day_known'] && $night['time_known']
                ? $lastStart > $now
                : $lastStart->setTimezone($timezone)->format('Y-m-d') >= $now->setTimezone($timezone)->format('Y-m-d');

            if ($toCome === false || $this->leagueHomeAccess->canEditCompetition($viewerPlayerId, $night['competition_id']) === false) {
                continue;
            }

            $placed = $night['placed'];
            $leagueIds = array_values(array_unique(array_column($placed, 'league_id')));
            $places = array_values(array_unique(array_filter(array_column($placed, 'place'))));
            $words = [];

            foreach ($placed as $one) {
                $week = $one['week_name'] ?? $this->leagueWords->trans('league_manage.week_label', $one['season_word'], ['%n%' => $one['week']]);
                $words[] = $severalLeagues ? $one['league_name'] . ': ' . $week : $week;
            }

            $words = array_values(array_unique([...$words, ...array_filter(array_column($placed, 'division'))]));
            $place = $places === [] ? $night['competition_name'] : implode(', ', $places);
            $day = new DateTimeImmutable($night['starts_at']->setTimezone($timezone)->format('Y-m-d'), new DateTimeZone('UTC'));
            $ownName = LeagueNightName::beyond($night['round_name'], $day, [$night['competition_name'], $place, ...$words]);

            $nights[(string) $roundId] = new PuzzleCopyNight(
                roundId: $night['round_id'],
                competitionId: $night['competition_id'],
                place: $place,
                startsAt: $night['starts_at'],
                timezone: $night['timezone'],
                dayKnown: $night['day_known'],
                words: $ownName === '' ? $words : [...$words, $ownName],
                sameWeek: in_array(true, array_column($placed, 'same_week'), true),
                leagueIds: $leagueIds,
                leagueNames: array_values(array_unique(array_column($placed, 'league_name'))),
                puzzles: $night['puzzles'],
                effect: PuzzleCopyEffect::of($source, $night['puzzles']),
            );
        }

        return $nights;
    }

    /**
     * Something to choose from: a night that does not have exactly these puzzles already
     *
     * @param array<string, PuzzleCopyNight> $nights
     */
    public static function anyToChoose(array $nights): bool
    {
        return array_any($nights, static fn (PuzzleCopyNight $night): bool => $night->effect !== PuzzleCopyEffect::Nothing);
    }
}
