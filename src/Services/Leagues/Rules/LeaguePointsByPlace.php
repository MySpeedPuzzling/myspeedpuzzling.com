<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues\Rules;

/**
 * A scoring mode that gives points by place from a list (docs/features/leagues/moving-divisions.md Part 2) - optional,
 * next to LeagueScoringMode: the settings' points editor draws its list param as boxes with a "Later places" select over
 * its later-places param, and "How scoring works" shows the list as a table. Asked by `instanceof`, never by key (J20).
 */
interface LeaguePointsByPlace
{
    /**
     * The name of its int_list param with the points for 1st, 2nd, 3rd … place.
     */
    public function pointsListParam(): string;

    /**
     * The name of its choice param saying what the places after the list get.
     */
    public function laterPlacesParam(): string;

    /**
     * The points for 1st, 2nd, 3rd … place and what every later place gets.
     *
     * @param array<string, mixed> $params validated
     *
     * @return array{points: list<int>, later: int}
     */
    public function pointsByPlace(array $params): array;

    /**
     * The points every week played brings on top of the place's - 0 = none. A table of places does not show them, so
     * whoever shows the table instead of explain() says them beside it.
     *
     * @param array<string, mixed> $params validated
     */
    public function pointsForPlaying(array $params): int;
}
