<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\InternalApi;

use SpeedPuzzling\Web\Results\League\LeaguePuzzlePlan;
use SpeedPuzzling\Web\Results\League\LeaguePuzzlePlanCell;
use SpeedPuzzling\Web\Results\League\LeaguePuzzlePlanIssue;
use SpeedPuzzling\Web\Results\League\LeaguePuzzlePlanNight;
use SpeedPuzzling\Web\Results\League\LeaguePuzzlePlanPuzzle;
use SpeedPuzzling\Web\Results\League\LeaguePuzzlePlanTeam;
use SpeedPuzzling\Web\Value\League\LeaguePuzzlePlanProblemKind;
use Symfony\Component\HttpFoundation\JsonResponse;

/**
 * A league's puzzle plan as the internal API answers it (docs/features/internal-api.md "Leagues",
 * docs/features/leagues/puzzle-plan.md) - the same plan as the organiser's page. A puzzle is named by its key
 * everywhere (`puzzleId`; for one that is still secret the id of its place on a night, with no name).
 */
final class LeaguePuzzlePlanJson
{
    public static function response(LeaguePuzzlePlan $plan): JsonResponse
    {
        $response = new JsonResponse(self::of($plan));
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-store');

        return $response;
    }

    /**
     * @return array<string, mixed>
     */
    public static function of(LeaguePuzzlePlan $plan): array
    {
        $sets = [];
        $nights = [];
        $weeks = [];

        foreach ($plan->weeks as $weekId => $week) {
            $weeks[] = ['weekId' => (string) $weekId, 'position' => $week['position'], 'name' => $week['name'], 'startsOn' => $week['startsOn']?->format('Y-m-d')];
        }

        foreach ($plan->sets as $setKey => $set) {
            $sets[] = [
                'divisionId' => $set->divisionId,
                'puzzles' => array_values(array_map(self::puzzle(...), $set->puzzles)),
                'others' => array_values(array_map(self::puzzle(...), $set->others)),
            ];

            foreach ($plan->nights as $night) {
                $nights[$night->roundId] ??= self::night($plan, $night);

                foreach ($set->puzzles as $puzzle) {
                    $used = $plan->used($night, (string) $setKey, $puzzle->id);

                    if ($used > 0) {
                        $nights[$night->roundId]['used'][] = ['divisionId' => $set->divisionId, 'puzzleId' => $puzzle->key, 'teams' => $used, 'copies' => $puzzle->copies];
                    }
                }
            }
        }

        return [
            'leagueId' => $plan->leagueId,
            'wholeLeague' => $plan->wholeLeague,
            'setsSaved' => $plan->setsSaved,
            'sets' => $sets,
            'weeks' => $weeks,
            'nights' => array_values($nights),
            'teams' => array_map(static fn (LeaguePuzzlePlanTeam $team): array => self::team($plan, $team), $plan->teams),
            'openPlaces' => $plan->openCells(),
            'fillablePlaces' => $plan->fillableCells,
            'teamsWithoutDivision' => $plan->teamsWithoutDivision,
            'conflictPlaces' => $plan->conflictCells(),
            'issues' => array_map(static fn (LeaguePuzzlePlanIssue $issue): array => [
                'kind' => $issue->kind->value,
                'weekIds' => $issue->weekIds,
                'roundIds' => $issue->roundIds,
                'divisionId' => $issue->divisionId,
                'entrantId' => $issue->teamId,
                'puzzleId' => $issue->puzzle?->key,
                'needed' => $issue->needed,
                'available' => $issue->available,
                'without' => $issue->without,
            ], $plan->issues),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function puzzle(LeaguePuzzlePlanPuzzle $puzzle): array
    {
        return [
            'puzzleId' => $puzzle->key,
            'letter' => $puzzle->letter,
            'copies' => $puzzle->copies,
            'secret' => $puzzle->secret,
            'name' => $puzzle->name,
            'piecesCount' => $puzzle->pieces,
            'brand' => $puzzle->brand,
        ];
    }

    /**
     * @return array{roundId: string, weekId: string, competitionId: string, startsAt: string, dayKnown: bool, place: null|string, groupId: null|string, recorded: bool, lacksPuzzles: bool, used: list<array<string, mixed>>}
     */
    private static function night(LeaguePuzzlePlan $plan, LeaguePuzzlePlanNight $night): array
    {
        return [
            'roundId' => $night->roundId,
            'weekId' => $night->weekId,
            'competitionId' => $night->competitionId,
            'startsAt' => $night->startsAt->format(DATE_ATOM),
            'dayKnown' => $night->dayKnown,
            'place' => $night->place,
            'groupId' => $night->sideId,
            'recorded' => $night->recorded,
            'lacksPuzzles' => isset($plan->nightsToPrepare[$night->roundId]),
            'used' => [],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function team(LeaguePuzzlePlan $plan, LeaguePuzzlePlanTeam $team): array
    {
        $set = $plan->setOf($team);

        return [
            'entrantId' => $team->id,
            'name' => $team->name,
            'divisionId' => $team->divisionId,
            'places' => array_values(array_map(static fn (LeaguePuzzlePlanCell $cell): array => [
                'weekId' => $cell->weekId,
                'roundId' => $cell->roundId,
                'state' => $cell->state->value,
                'puzzleId' => $cell->puzzleId !== null ? $set->puzzle($cell->puzzleId)?->key : null,
                'letter' => $cell->puzzleId !== null ? $set->puzzle($cell->puzzleId)?->letter : null,
                'byHand' => $cell->byHand,
                'madeUp' => $cell->madeUp,
                'conflicts' => array_map(static fn (LeaguePuzzlePlanProblemKind $kind): string => $kind->value, $cell->conflicts),
            ], $team->cells)),
            'nightUnknownWeekIds' => $team->unknownWeekIds,
        ];
    }
}
