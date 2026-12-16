<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\InternalApi;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Message\SetLeaguePlannedPuzzles;
use SpeedPuzzling\Web\Services\Leagues\PuzzlePlan\LeaguePuzzlePlanReader;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Places of the plan picked by hand (SetLeaguePlannedPuzzles): `choices` [{"entrantId", "roundId", "puzzleId"}] - null
 * empties the place, those not listed stay. A conflict is saved and told in `issues`. 422 `unknown`, `duplicate`,
 * `already_played` (it has a result). Answers the plan.
 */
final class PutLeaguePlannedPuzzlesController extends AbstractController
{
    public function __construct(
        private readonly MessageBusInterface $messageBus,
        private readonly LeaguePuzzlePlanReader $planReader,
    ) {
    }

    #[Route(
        path: '/internal-api/leagues/{leagueId}/puzzle-plan/places',
        requirements: ['leagueId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['PUT'],
    )]
    public function __invoke(string $leagueId, Request $request): JsonResponse
    {
        $plan = $this->planReader->read(strtolower($leagueId), null);
        $body = InternalApiJsonBody::parse($request);
        new InternalApiInput($body, ['choices'])->throwIfInvalid();

        $dispatched = LeagueApiRefusal::dispatch($this->messageBus, new SetLeaguePlannedPuzzles($plan->leagueId, LeagueApiBody::plannedPuzzleChoices($body, $plan)));

        if ($dispatched instanceof JsonResponse) {
            return $dispatched;
        }

        return LeaguePuzzlePlanJson::response($this->planReader->read($plan->leagueId, null));
    }
}
