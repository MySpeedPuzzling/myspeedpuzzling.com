<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues;

use SpeedPuzzling\Web\Results\League\LeagueRow;
use SpeedPuzzling\Web\Results\League\LeagueTable;
use SpeedPuzzling\Web\Results\League\LeagueView;
use SpeedPuzzling\Web\Results\League\LeagueViewPerson;
use SpeedPuzzling\Web\Value\League\LeagueCellStatus;

/**
 * Which of a league's divisions is the viewer's: the one they are in now, that is the one of the latest week they have a
 * result in. Players move up and down, so the one played most is history. Two in the same week, or nothing played yet: the
 * first in the organiser's order that lists them. The league's page opens with it (docs/features/leagues/README.md "The
 * choice of a division").
 *
 * It reads what the view already shows this viewer: a row hidden from them or a person without a link is not found.
 */
final class LeagueOwnDivision
{
    /** The key of the overall table, as in `?division=`; a division's is its number in the organiser's order */
    public const string OVERALL = 'overall';

    public static function key(LeagueView $view, string $playerId): null|string
    {
        $positions = [];

        foreach ($view->weeks as $week) {
            $positions[$week->id] = $week->position;
        }

        $own = null;
        $latest = -1;

        foreach ($view->result->tables as $index => $table) {
            foreach (self::rows($view, $table, $playerId) as $row) {
                $played = [0];

                foreach ($row->cells as $weekId => $cell) {
                    if ($cell->roundId !== null && $cell->status !== LeagueCellStatus::PlayedElsewhere) {
                        $played[] = $positions[$weekId] ?? 0;
                    }
                }

                if (max($played) > $latest) {
                    $latest = max($played);
                    $own = (string) ($index + 1);
                }
            }
        }

        return $own;
    }

    /**
     * @return list<LeagueRow>
     */
    private static function rows(LeagueView $view, LeagueTable $table, string $playerId): array
    {
        return array_values(array_filter(
            $table->rows,
            static fn (LeagueRow $row): bool => array_any(
                ($view->teams[$row->entrantId] ?? null)->people ?? [],
                static fn (LeagueViewPerson $person): bool => $person->linkProfile && $person->playerId === $playerId,
            ),
        ));
    }
}
