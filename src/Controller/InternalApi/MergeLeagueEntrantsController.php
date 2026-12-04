<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\InternalApi;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Message\MergeLeagueEntrants;
use SpeedPuzzling\Web\Services\InternalApi\LeagueApiReader;
use SpeedPuzzling\Web\Services\Leagues\LeagueLiveUpdates;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * "Same team as …" (MergeLeagueEntrants; docs/features/internal-api.md "Leagues"): `fromEntrantId` into
 * `intoEntrantId` - links, entry overrides and tickets move, `from` is deleted, `into` keeps its name, division and
 * side. Answers the team merged into.
 */
final class MergeLeagueEntrantsController extends AbstractController
{
    public function __construct(
        private readonly MessageBusInterface $messageBus,
        private readonly LeagueApiReader $reader,
        private readonly LeagueLiveUpdates $leagueLiveUpdates,
    ) {
    }

    #[Route(
        path: '/internal-api/leagues/{leagueId}/entrants/merge',
        requirements: ['leagueId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['POST'],
    )]
    public function __invoke(string $leagueId, Request $request): JsonResponse
    {
        $leagueId = $this->reader->get($leagueId)->id->toString();
        $input = InternalApiInput::fromRequest($request, ['fromEntrantId', 'intoEntrantId']);
        $from = $input->id('fromEntrantId', required: true);
        $into = $input->id('intoEntrantId', required: true);
        $input->throwIfInvalid();

        $dispatched = LeagueApiRefusal::dispatch($this->messageBus, new MergeLeagueEntrants($leagueId, (string) $from, (string) $into));

        if ($dispatched instanceof JsonResponse) {
            return $dispatched;
        }

        $this->leagueLiveUpdates->changed($leagueId);

        return new JsonResponse($this->reader->entrant($this->reader->get($leagueId), (string) $into));
    }
}
