<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\InternalApi;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Message\DeleteCompetitionStanding;
use SpeedPuzzling\Web\Query\GetCompetitionStandings;
use SpeedPuzzling\Web\Services\CompetitionToolkit\CompetitionDisplayLiveUpdates;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Deletes a standing (DeleteCompetitionStanding; docs/features/internal-api.md "Standings") - the rounds and their
 * results stay. 204.
 */
final class DeleteCompetitionStandingController extends AbstractController
{
    public function __construct(
        private readonly GetCompetitionStandings $getCompetitionStandings,
        private readonly MessageBusInterface $messageBus,
        private readonly CompetitionDisplayLiveUpdates $displayLiveUpdates,
    ) {
    }

    #[Route(
        path: '/internal-api/standings/{standingId}',
        requirements: ['standingId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['DELETE'],
    )]
    public function __invoke(string $standingId): Response
    {
        $standing = $this->getCompetitionStandings->byId($standingId);

        $this->messageBus->dispatch(new DeleteCompetitionStanding($standing->id, $standing->competitionId));
        $this->displayLiveUpdates->standingsChanged($standing->competitionId);

        return new Response(null, Response::HTTP_NO_CONTENT);
    }
}
