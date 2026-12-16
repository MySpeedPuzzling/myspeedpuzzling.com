<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\InternalApi;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Message\SetLeaguePuzzleSets;
use SpeedPuzzling\Web\Services\Leagues\PuzzlePlan\LeaguePuzzlePlanReader;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The puzzles of the plan and their copies (SetLeaguePuzzleSets): `entries` [{"divisionId"?, "puzzleId", "copies"}] - the
 * whole list, in letter order; every entry without a division (one set for the whole league) or every one with it. 422
 * `unknown`, `duplicate`, `division_required`, `out_of_range`, `too_many`. Answers the plan.
 */
final class PutLeaguePuzzleSetsController extends AbstractController
{
    public function __construct(
        private readonly MessageBusInterface $messageBus,
        private readonly LeaguePuzzlePlanReader $planReader,
    ) {
    }

    #[Route(
        path: '/internal-api/leagues/{leagueId}/puzzle-plan/sets',
        requirements: ['leagueId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['PUT'],
    )]
    public function __invoke(string $leagueId, Request $request): JsonResponse
    {
        $plan = $this->planReader->read(strtolower($leagueId), null);
        $body = InternalApiJsonBody::parse($request);
        new InternalApiInput($body, ['entries'])->throwIfInvalid();

        $dispatched = LeagueApiRefusal::dispatch($this->messageBus, new SetLeaguePuzzleSets($plan->leagueId, LeagueApiBody::puzzleSetEntries($body, $plan)));

        if ($dispatched instanceof JsonResponse) {
            return $dispatched;
        }

        return LeaguePuzzlePlanJson::response($this->planReader->read($plan->leagueId, null));
    }
}
