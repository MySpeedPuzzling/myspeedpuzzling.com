<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\InternalApi;

use SpeedPuzzling\Web\Results\League\LeagueDivisionPuzzle;
use SpeedPuzzling\Web\Results\League\LeagueView;

/**
 * "Puzzles this season" of a league as the internal API answers it (`GET|PUT /internal-api/leagues/{id}/puzzles`,
 * docs/features/internal-api.md "Leagues") from LeagueReader::organiserView(id, null): per division the puzzles it
 * shows with `source` (night / results / choice), the puzzles not assigned yet, the stored choices that count and
 * `showTopTimes`. A league without divisions has one entry with `divisionId` null.
 */
final class LeaguePuzzlesJson
{
    /**
     * @return array<string, mixed>
     */
    public static function of(LeagueView $view): array
    {
        $puzzle = static fn (string $puzzleId): array => [
            'puzzleId' => $puzzleId,
            'name' => $view->puzzles->puzzles[$puzzleId]->name ?? '',
            'piecesCount' => $view->puzzles->puzzles[$puzzleId]->piecesCount ?? null,
            'brand' => $view->puzzles->puzzles[$puzzleId]->manufacturerName ?? null,
        ];
        $divisions = [];
        $choices = [];

        foreach ($view->divisions !== [] ? $view->divisions : [null] as $division) {
            $divisionId = $division?->id;
            $divisions[] = [
                'divisionId' => $divisionId,
                'name' => $division?->name,
                'puzzles' => array_map(
                    static fn (LeagueDivisionPuzzle $entry): array => $puzzle($entry->puzzleId) + ['source' => $entry->source->value],
                    $view->puzzles->of($divisionId),
                ),
            ];

            foreach ($view->puzzles->decisions[$divisionId ?? ''] ?? [] as $puzzleId => $decision) {
                if ($decision->choice !== null && $divisionId !== null) {
                    $choices[] = ['divisionId' => $divisionId, 'puzzleId' => (string) $puzzleId, 'shown' => $decision->choice];
                }
            }
        }

        return [
            'leagueId' => $view->leagueId,
            'showTopTimes' => $view->puzzles->showTopTimes,
            'divisions' => $divisions,
            'notAssignedYet' => array_map($puzzle, $view->puzzles->notAssigned),
            'choices' => $choices,
        ];
    }
}
