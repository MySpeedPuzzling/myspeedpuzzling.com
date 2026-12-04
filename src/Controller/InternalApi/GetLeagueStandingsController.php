<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\InternalApi;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Services\Leagues\LeagueReader;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The organiser view of a league (LeagueReader::organiserView(id, null) - the league page's preview; docs/features/
 * internal-api.md "Leagues"): every round read as organiser (unpublished results too), the tables with their format,
 * warnings, entries not in the league yet, removed teams, tickets and the puzzle of each cell (LeagueOrganiserJson).
 * Never cached.
 */
final class GetLeagueStandingsController extends AbstractController
{
    public function __construct(
        private readonly LeagueReader $leagueReader,
    ) {
    }

    #[Route(
        path: '/internal-api/leagues/{leagueId}/standings',
        requirements: ['leagueId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['GET'],
    )]
    public function __invoke(string $leagueId): JsonResponse
    {
        $response = new JsonResponse(LeagueOrganiserJson::of($this->leagueReader->organiserView(strtolower($leagueId), null)));
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-store');

        return $response;
    }
}
