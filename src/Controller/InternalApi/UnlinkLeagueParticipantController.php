<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\InternalApi;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Message\UnlinkLeagueParticipant;
use SpeedPuzzling\Web\Services\InternalApi\LeagueApiReader;
use SpeedPuzzling\Web\Services\Leagues\LeagueLiveUpdates;
use SpeedPuzzling\Web\Value\League\LeagueLinkVia;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * "Not this team" (UnlinkLeagueParticipant; docs/features/internal-api.md "Leagues"): `participantId`, `entrantId` -
 * always ends in a `refused` link for the pair, so neither a stored link nor the same ticket / same player derives it
 * again; POST …/links lifts it. Answers the stored links.
 */
final class UnlinkLeagueParticipantController extends AbstractController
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
        methods: ['DELETE'],
    )]
    public function __invoke(string $leagueId, Request $request): JsonResponse
    {
        $leagueId = $this->reader->get($leagueId)->id->toString();
        $input = InternalApiInput::fromRequest($request, ['participantId', 'entrantId']);
        $participantId = $input->id('participantId', required: true);
        $entrantId = $input->id('entrantId', required: true);
        $input->throwIfInvalid();

        $dispatched = LeagueApiRefusal::dispatch($this->messageBus, new UnlinkLeagueParticipant(
            leagueId: $leagueId,
            participantId: (string) $participantId,
            entrantId: (string) $entrantId,
            via: LeagueLinkVia::Api,
        ));

        if ($dispatched instanceof JsonResponse) {
            return $dispatched;
        }

        $this->leagueLiveUpdates->changed($leagueId);

        return new JsonResponse(['leagueId' => $leagueId, 'links' => $this->reader->links($this->reader->get($leagueId))]);
    }
}
