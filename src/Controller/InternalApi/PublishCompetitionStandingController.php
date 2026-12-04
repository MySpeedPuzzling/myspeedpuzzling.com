<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\InternalApi;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Message\PublishCompetitionStanding;
use SpeedPuzzling\Web\Message\UnpublishCompetitionStanding;
use SpeedPuzzling\Web\Query\GetCompetitionStandings;
use SpeedPuzzling\Web\Services\CompetitionToolkit\CompetitionDisplayLiveUpdates;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * A standing's public page on / off (PublishCompetitionStanding / UnpublishCompetitionStanding; docs/features/
 * internal-api.md "Standings") - publishing again keeps the first moment. The public page counts only rounds whose
 * results are published. Answers the standing.
 */
final class PublishCompetitionStandingController extends AbstractController
{
    public function __construct(
        private readonly GetCompetitionStandings $getCompetitionStandings,
        private readonly MessageBusInterface $messageBus,
        private readonly CompetitionDisplayLiveUpdates $displayLiveUpdates,
    ) {
    }

    #[Route(
        path: '/internal-api/standings/{standingId}/{action}',
        requirements: ['standingId' => FirstTryConflictsController::ID_REQUIREMENT, 'action' => 'publish|unpublish'],
        methods: ['POST'],
    )]
    public function __invoke(string $standingId, string $action): JsonResponse
    {
        $standing = $this->getCompetitionStandings->byId($standingId);

        $this->messageBus->dispatch($action === 'publish'
            ? new PublishCompetitionStanding($standing->id, $standing->competitionId)
            : new UnpublishCompetitionStanding($standing->id, $standing->competitionId));
        $this->displayLiveUpdates->standingsChanged($standing->competitionId);

        return new JsonResponse(StandingInput::toArray($this->getCompetitionStandings->byId($standing->id)));
    }
}
