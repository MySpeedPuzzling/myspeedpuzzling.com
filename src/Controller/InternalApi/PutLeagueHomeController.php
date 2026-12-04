<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\InternalApi;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Message\MoveLeagueHome;
use SpeedPuzzling\Web\Services\InternalApi\LeagueApiReader;
use SpeedPuzzling\Web\Services\Leagues\LeagueLiveUpdates;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Puts a league under another home (MoveLeagueHome - the settings page's Home; docs/features/internal-api.md
 * "Leagues"): exactly one of `seriesId` / `organizationId` (else 422 `home_invalid`). Its rounds stay where they are.
 */
final class PutLeagueHomeController extends AbstractController
{
    public function __construct(
        private readonly MessageBusInterface $messageBus,
        private readonly LeagueApiReader $reader,
        private readonly LeagueLiveUpdates $leagueLiveUpdates,
    ) {
    }

    #[Route(
        path: '/internal-api/leagues/{leagueId}/home',
        requirements: ['leagueId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['PUT'],
    )]
    public function __invoke(string $leagueId, Request $request): JsonResponse
    {
        $leagueId = $this->reader->get($leagueId)->id->toString();
        $input = InternalApiInput::fromRequest($request, ['seriesId', 'organizationId']);
        $seriesId = $input->id('seriesId');
        $organizationId = $input->id('organizationId');
        $input->throwIfInvalid();

        $dispatched = LeagueApiRefusal::dispatch($this->messageBus, new MoveLeagueHome($leagueId, $seriesId, $organizationId, null));

        if ($dispatched instanceof JsonResponse) {
            return $dispatched;
        }

        $this->leagueLiveUpdates->changed($leagueId);

        return new JsonResponse($this->reader->league($this->reader->get($leagueId)));
    }
}
