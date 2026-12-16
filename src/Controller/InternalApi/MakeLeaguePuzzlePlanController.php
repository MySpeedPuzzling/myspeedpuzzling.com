<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\InternalApi;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Message\PlanLeaguePuzzles;
use SpeedPuzzling\Web\Services\Leagues\PuzzlePlan\LeaguePuzzlePlanReader;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * "Make the plan" / "Shuffle" (PlanLeaguePuzzles): fills the empty places; `shuffle` plans the nights to come anew, around
 * the places picked by hand unless `alsoByHand`. The same `seed` over the same league gives the same plan (left out = a
 * random one). Answers the plan - what does not fit is in `issues`, never an error.
 */
final class MakeLeaguePuzzlePlanController extends AbstractController
{
    public function __construct(
        private readonly MessageBusInterface $messageBus,
        private readonly LeaguePuzzlePlanReader $planReader,
    ) {
    }

    #[Route(
        path: '/internal-api/leagues/{leagueId}/puzzle-plan/make',
        requirements: ['leagueId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['POST'],
    )]
    public function __invoke(string $leagueId, Request $request): JsonResponse
    {
        $plan = $this->planReader->read(strtolower($leagueId), null);
        $input = InternalApiInput::fromRequest($request, ['seed', 'shuffle', 'alsoByHand']);
        $seed = $input->int('seed', minimum: 0);
        $shuffle = $input->bool('shuffle') ?? false;
        $alsoByHand = $input->bool('alsoByHand') ?? false;
        $input->throwIfInvalid();

        $dispatched = LeagueApiRefusal::dispatch($this->messageBus, new PlanLeaguePuzzles($plan->leagueId, $seed ?? random_int(1, PHP_INT_MAX), shuffle: $shuffle, alsoByHand: $alsoByHand));

        if ($dispatched instanceof JsonResponse) {
            return $dispatched;
        }

        return LeaguePuzzlePlanJson::response($this->planReader->read($plan->leagueId, null));
    }
}
