<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\InternalApi;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Message\PublishLeague;
use SpeedPuzzling\Web\Message\UnpublishLeague;
use SpeedPuzzling\Web\Services\InternalApi\LeagueApiReader;
use SpeedPuzzling\Web\Services\Leagues\LeagueLiveUpdates;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * A league's public page on / off (PublishLeague / UnpublishLeague - the publish switch; docs/features/internal-api.md
 * "Leagues"); publishing again keeps the first moment. Public also needs a publicly visible home, and a week counts
 * publicly only once its nights' results are published. Answers the league.
 */
final class PublishLeagueController extends AbstractController
{
    public function __construct(
        private readonly MessageBusInterface $messageBus,
        private readonly LeagueApiReader $reader,
        private readonly LeagueLiveUpdates $leagueLiveUpdates,
    ) {
    }

    #[Route(
        path: '/internal-api/leagues/{leagueId}/{action}',
        requirements: ['leagueId' => FirstTryConflictsController::ID_REQUIREMENT, 'action' => 'publish|unpublish'],
        methods: ['POST'],
    )]
    public function __invoke(string $leagueId, string $action): JsonResponse
    {
        $leagueId = $this->reader->get($leagueId)->id->toString();
        $this->messageBus->dispatch($action === 'publish' ? new PublishLeague($leagueId) : new UnpublishLeague($leagueId));
        $this->leagueLiveUpdates->changed($leagueId);

        return new JsonResponse($this->reader->league($this->reader->get($leagueId)));
    }
}
