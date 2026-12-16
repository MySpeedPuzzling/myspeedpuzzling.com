<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\InternalApi;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Services\Leagues\PuzzlePlan\LeaguePuzzlePlanReader;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The league's puzzle plan (the organiser's "Puzzle plan" tab; docs/features/internal-api.md "Leagues"). Never cached.
 */
final class GetLeaguePuzzlePlanController extends AbstractController
{
    public function __construct(
        private readonly LeaguePuzzlePlanReader $planReader,
    ) {
    }

    #[Route(
        path: '/internal-api/leagues/{leagueId}/puzzle-plan',
        requirements: ['leagueId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['GET'],
    )]
    public function __invoke(string $leagueId): JsonResponse
    {
        return LeaguePuzzlePlanJson::response($this->planReader->read(strtolower($leagueId), null));
    }
}
