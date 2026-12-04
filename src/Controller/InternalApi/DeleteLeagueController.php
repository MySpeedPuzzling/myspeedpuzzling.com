<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\InternalApi;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Message\DeleteLeague;
use SpeedPuzzling\Web\Services\InternalApi\LeagueApiReader;
use SpeedPuzzling\Web\Services\Leagues\LeagueLiveUpdates;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Deletes a league with its divisions, sides, weeks, teams and links (DeleteLeague - the settings page's danger zone;
 * docs/features/internal-api.md "Leagues"); the events and their results stay. 204.
 */
final class DeleteLeagueController extends AbstractController
{
    public function __construct(
        private readonly MessageBusInterface $messageBus,
        private readonly LeagueApiReader $reader,
        private readonly LeagueLiveUpdates $leagueLiveUpdates,
    ) {
    }

    #[Route(
        path: '/internal-api/leagues/{leagueId}',
        requirements: ['leagueId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['DELETE'],
    )]
    public function __invoke(string $leagueId): Response
    {
        $leagueId = $this->reader->get($leagueId)->id->toString();
        $this->messageBus->dispatch(new DeleteLeague($leagueId));
        $this->leagueLiveUpdates->changed($leagueId);

        return new Response(null, Response::HTTP_NO_CONTENT);
    }
}
