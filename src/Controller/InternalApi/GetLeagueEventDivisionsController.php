<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\InternalApi;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Services\InternalApi\LeagueApiReader;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Which league division each event division is (docs/features/leagues/moving-divisions.md Part 1): every division of the
 * events holding a night of the league, mapped (`leagueDivisionId`) or not (null). Its own read, so GET
 * /internal-api/leagues/{id} keeps its statements.
 */
final class GetLeagueEventDivisionsController extends AbstractController
{
    public function __construct(
        private readonly LeagueApiReader $reader,
    ) {
    }

    #[Route(
        path: '/internal-api/leagues/{leagueId}/event-divisions',
        requirements: ['leagueId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['GET'],
    )]
    public function __invoke(string $leagueId): JsonResponse
    {
        $league = $this->reader->get($leagueId);

        return new JsonResponse([
            'leagueId' => $league->id->toString(),
            'eventDivisions' => $this->reader->eventDivisions($league),
        ]);
    }
}
