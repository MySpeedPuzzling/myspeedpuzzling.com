<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\InternalApi;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Message\AddLeaguePlanPuzzlesToNights;
use SpeedPuzzling\Web\Services\Leagues\LeagueLiveUpdates;
use SpeedPuzzling\Web\Services\Leagues\PuzzlePlan\LeaguePuzzlePlanReader;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * "Add the puzzles to the nights" (AddLeaguePlanPuzzlesToNights): every night with `lacksPuzzles` gets its teams' set and
 * "pick 1" - all of them or none. 409 when a puzzle is still secret or a night cannot change its format. Answers the plan.
 */
final class AddLeaguePlanPuzzlesToNightsController extends AbstractController
{
    public function __construct(
        private readonly MessageBusInterface $messageBus,
        private readonly LeagueLiveUpdates $leagueLiveUpdates,
        private readonly LeaguePuzzlePlanReader $planReader,
    ) {
    }

    #[Route(
        path: '/internal-api/leagues/{leagueId}/puzzle-plan/nights',
        requirements: ['leagueId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['POST'],
    )]
    public function __invoke(string $leagueId): JsonResponse
    {
        $plan = $this->planReader->read(strtolower($leagueId), null);
        $nights = [];

        foreach (array_keys($plan->nightsToPrepare) as $roundId) {
            $nights[(string) $roundId] = $plan->nights[$roundId]->competitionId;
        }

        if ($nights !== []) {
            $dispatched = LeagueApiRefusal::dispatch($this->messageBus, new AddLeaguePlanPuzzlesToNights($plan->leagueId, $nights, null));

            if ($dispatched instanceof JsonResponse) {
                return $dispatched;
            }

            // The public page's "Puzzles this season" follows the nights
            $this->leagueLiveUpdates->changed($plan->leagueId);
        }

        return LeaguePuzzlePlanJson::response($this->planReader->read($plan->leagueId, null));
    }
}
