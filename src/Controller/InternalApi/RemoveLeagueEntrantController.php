<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\InternalApi;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Message\RemoveLeagueEntrant;
use SpeedPuzzling\Web\Services\InternalApi\LeagueApiReader;
use SpeedPuzzling\Web\Services\Leagues\LeagueLiveUpdates;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Removes a team (RemoveLeagueEntrant - "Remove" on the teams page; docs/features/internal-api.md "Leagues"): one with
 * a ticket is kept as removed (`removed: true` - a re-import skips its ticket, POST …/restore brings it back), one
 * without is deleted with its links (`deleted: true`). The results stay on the events.
 */
final class RemoveLeagueEntrantController extends AbstractController
{
    public function __construct(
        private readonly MessageBusInterface $messageBus,
        private readonly LeagueApiReader $reader,
        private readonly LeagueLiveUpdates $leagueLiveUpdates,
    ) {
    }

    #[Route(
        path: '/internal-api/leagues/{leagueId}/entrants/{entrantId}',
        requirements: ['leagueId' => FirstTryConflictsController::ID_REQUIREMENT, 'entrantId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['DELETE'],
    )]
    public function __invoke(string $leagueId, string $entrantId): JsonResponse
    {
        $leagueId = $this->reader->get($leagueId)->id->toString();
        $this->messageBus->dispatch(new RemoveLeagueEntrant(strtolower($entrantId), $leagueId));
        $this->leagueLiveUpdates->changed($leagueId);

        return new JsonResponse($this->reader->entrant($this->reader->get($leagueId), $entrantId));
    }
}
