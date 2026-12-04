<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\InternalApi;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Services\InternalApi\LeagueApiReader;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

/**
 * One league as its organiser pages hold it (docs/features/internal-api.md "Leagues"): settings, home, stored rules,
 * divisions, sides (`groups`), weeks with their rounds and `weeksVersion`.
 */
final class GetLeagueController extends AbstractController
{
    public function __construct(
        private readonly LeagueApiReader $reader,
    ) {
    }

    #[Route(
        path: '/internal-api/leagues/{leagueId}',
        requirements: ['leagueId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['GET'],
    )]
    public function __invoke(string $leagueId): JsonResponse
    {
        return new JsonResponse($this->reader->league($this->reader->get($leagueId)));
    }
}
