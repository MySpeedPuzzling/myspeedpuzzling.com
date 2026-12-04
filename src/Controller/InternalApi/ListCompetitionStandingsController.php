<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\InternalApi;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Query\GetCompetitionStandings;
use SpeedPuzzling\Web\Repository\CompetitionRepository;
use SpeedPuzzling\Web\Results\CompetitionStandingOverview;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

/**
 * An event's standings (docs/features/internal-api.md "Standings"), in their order - published or not, with their rounds
 * and rules (StandingInput::toArray()).
 */
final class ListCompetitionStandingsController extends AbstractController
{
    public function __construct(
        private readonly CompetitionRepository $competitionRepository,
        private readonly GetCompetitionStandings $getCompetitionStandings,
    ) {
    }

    #[Route(
        path: '/internal-api/competitions/{competitionId}/standings',
        requirements: ['competitionId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['GET'],
    )]
    public function __invoke(string $competitionId): JsonResponse
    {
        $competitionId = $this->competitionRepository->get($competitionId)->id->toString();

        return new JsonResponse([
            'competitionId' => $competitionId,
            'standings' => array_map(
                static fn (CompetitionStandingOverview $standing): array => StandingInput::toArray($standing),
                $this->getCompetitionStandings->ofCompetition($competitionId),
            ),
        ]);
    }
}
