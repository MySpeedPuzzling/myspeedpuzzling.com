<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\InternalApi;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Message\RestoreLeagueEntrant;
use SpeedPuzzling\Web\Services\InternalApi\LeagueApiReader;
use SpeedPuzzling\Web\Services\Leagues\LeagueLiveUpdates;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Brings a removed team back (RestoreLeagueEntrant - "Restore" on the teams page; docs/features/internal-api.md
 * "Leagues"); 409 `two_teams_in_division` when one of its people is linked to another team of its division since.
 */
final class RestoreLeagueEntrantController extends AbstractController
{
    public function __construct(
        private readonly MessageBusInterface $messageBus,
        private readonly LeagueApiReader $reader,
        private readonly LeagueLiveUpdates $leagueLiveUpdates,
    ) {
    }

    #[Route(
        path: '/internal-api/leagues/{leagueId}/entrants/{entrantId}/restore',
        requirements: ['leagueId' => FirstTryConflictsController::ID_REQUIREMENT, 'entrantId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['POST'],
    )]
    public function __invoke(string $leagueId, string $entrantId): JsonResponse
    {
        $leagueId = $this->reader->get($leagueId)->id->toString();
        $dispatched = LeagueApiRefusal::dispatch($this->messageBus, new RestoreLeagueEntrant(strtolower($entrantId), $leagueId));

        if ($dispatched instanceof JsonResponse) {
            return $dispatched;
        }

        $this->leagueLiveUpdates->changed($leagueId);

        return new JsonResponse($this->reader->entrant($this->reader->get($leagueId), $entrantId));
    }
}
