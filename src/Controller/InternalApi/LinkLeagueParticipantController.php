<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\InternalApi;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Message\LinkLeagueParticipant;
use SpeedPuzzling\Web\Services\InternalApi\LeagueApiReader;
use SpeedPuzzling\Web\Services\Leagues\LeagueLiveUpdates;
use SpeedPuzzling\Web\Value\League\LeagueLinkVia;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Links an event participant to a team ("Link to …" on the teams page - LinkLeagueParticipant; docs/features/
 * internal-api.md "Leagues"): `participantId`, `entrantId`, `substitute` (a stand-in who still counts for the team).
 * Replaces the participant's other link in the same league division; lifts a "Not this team". 422 `not_in_league` /
 * `team_removed`. Answers the stored links.
 */
final class LinkLeagueParticipantController extends AbstractController
{
    public function __construct(
        private readonly MessageBusInterface $messageBus,
        private readonly LeagueApiReader $reader,
        private readonly LeagueLiveUpdates $leagueLiveUpdates,
    ) {
    }

    #[Route(
        path: '/internal-api/leagues/{leagueId}/links',
        requirements: ['leagueId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['POST'],
    )]
    public function __invoke(string $leagueId, Request $request): JsonResponse
    {
        $leagueId = $this->reader->get($leagueId)->id->toString();
        $input = InternalApiInput::fromRequest($request, ['participantId', 'entrantId', 'substitute']);
        $participantId = $input->id('participantId', required: true);
        $entrantId = $input->id('entrantId', required: true);
        $substitute = $input->bool('substitute') ?? false;
        $input->throwIfInvalid();

        $dispatched = LeagueApiRefusal::dispatch($this->messageBus, new LinkLeagueParticipant(
            leagueId: $leagueId,
            participantId: (string) $participantId,
            entrantId: (string) $entrantId,
            substitute: $substitute,
            via: LeagueLinkVia::Api,
        ));

        if ($dispatched instanceof JsonResponse) {
            return $dispatched;
        }

        $this->leagueLiveUpdates->changed($leagueId);

        return new JsonResponse(['leagueId' => $leagueId, 'links' => $this->reader->links($this->reader->get($leagueId))]);
    }
}
