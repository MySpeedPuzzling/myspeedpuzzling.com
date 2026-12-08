<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\InternalApi;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Services\Leagues\LeagueReader;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

/**
 * A league's "Puzzles this season" (LeaguePuzzlesJson over LeagueReader::organiserView(id, null) - the league's puzzles
 * page; docs/features/internal-api.md "Leagues"). Never cached.
 */
final class GetLeaguePuzzlesController extends AbstractController
{
    public function __construct(
        private readonly LeagueReader $leagueReader,
    ) {
    }

    #[Route(
        path: '/internal-api/leagues/{leagueId}/puzzles',
        requirements: ['leagueId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['GET'],
    )]
    public function __invoke(string $leagueId): JsonResponse
    {
        $response = new JsonResponse(LeaguePuzzlesJson::of($this->leagueReader->organiserView(strtolower($leagueId), null)));
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-store');

        return $response;
    }
}
