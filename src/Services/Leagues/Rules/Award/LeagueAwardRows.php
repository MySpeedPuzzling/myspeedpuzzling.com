<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\Leagues\Rules\Award;

use SpeedPuzzling\Web\Results\League\LeagueAwardEntry;
use SpeedPuzzling\Web\Results\League\LeagueInput;
use SpeedPuzzling\Web\Results\League\LeagueRoundCell;
use SpeedPuzzling\Web\Results\League\LeagueRow;
use SpeedPuzzling\Web\Results\League\LeagueTable;
use SpeedPuzzling\Web\Value\League\LeagueCellStatus;
use SpeedPuzzling\Web\Value\StandingScoreStatus;

/**
 * What the award lines share: the rows a line may name (hidden teams skipped before the line is cut, plan §3.2.9), the
 * round cell behind each played week of a row, and cutting a line to its best entries.
 */
final readonly class LeagueAwardRows
{
    /**
     * The rows of the table the viewer may see, in table order.
     *
     * @return list<LeagueRow>
     */
    public static function visible(LeagueTable $table, LeagueInput $input): array
    {
        return array_values(array_filter(
            $table->rows,
            static fn (LeagueRow $row): bool => ($input->entrants[$row->entrantId] ?? null)?->hiddenFromViewer !== true,
        ));
    }

    /**
     * The round cells of a row's played weeks (its week cell's round), finished ones only, in week order.
     *
     * @return list<LeagueRoundCell>
     */
    public static function finishedWeekCells(LeagueRow $row, LeagueInput $input): array
    {
        $byKey = [];

        foreach ($input->cells as $cell) {
            if ($cell->entrantId === $row->entrantId) {
                $byKey[$cell->weekId . '|' . $cell->roundId][] = $cell;
            }
        }

        $cells = [];

        foreach ($row->cells as $weekId => $weekCell) {
            if ($weekCell->roundId === null || ($weekCell->status !== LeagueCellStatus::Scored && $weekCell->status !== LeagueCellStatus::Dropped)) {
                continue;
            }

            foreach ($byKey[$weekId . '|' . $weekCell->roundId] ?? [] as $cell) {
                if ($cell->score->status === StandingScoreStatus::Finished && $cell->score->scoreSeconds !== null && $cell->score->scoreSeconds > 0) {
                    $cells[] = $cell;

                    break;
                }
            }
        }

        return $cells;
    }

    /**
     * The entries by value (best first), equal values in table order, at most `$top`.
     *
     * @param list<LeagueAwardEntry> $entries in table order
     *
     * @return list<LeagueAwardEntry>
     */
    public static function best(array $entries, bool $lowerIsBetter, int $top): array
    {
        $order = array_flip(array_map(static fn (LeagueAwardEntry $entry): string => $entry->entrantId, $entries));
        usort($entries, static fn (LeagueAwardEntry $a, LeagueAwardEntry $b): int => ($lowerIsBetter ? $a->value <=> $b->value : $b->value <=> $a->value)
            ?: $order[$a->entrantId] <=> $order[$b->entrantId]);

        return array_slice($entries, 0, $top);
    }
}
