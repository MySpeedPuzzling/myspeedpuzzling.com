<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\InternalApi;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Message\SetLeagueEventDivisions;
use SpeedPuzzling\Web\Services\InternalApi\LeagueApiReader;
use SpeedPuzzling\Web\Services\Leagues\LeagueLiveUpdates;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Which league division each event division is (SetLeagueEventDivisions - the divisions page; moving-divisions.md
 * Part 1): `divisions` {"<event division id>": "<league division id>" | null}; the event divisions not named keep their
 * mapping. Answers the whole list (`eventDivisions`, as GET /internal-api/leagues/{id}).
 */
final class PutLeagueEventDivisionsController extends AbstractController
{
    public function __construct(
        private readonly MessageBusInterface $messageBus,
        private readonly LeagueApiReader $reader,
        private readonly LeagueLiveUpdates $leagueLiveUpdates,
    ) {
    }

    #[Route(
        path: '/internal-api/leagues/{leagueId}/event-divisions',
        requirements: ['leagueId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['PUT'],
    )]
    public function __invoke(string $leagueId, Request $request): JsonResponse
    {
        $league = $this->reader->get($leagueId);
        $body = InternalApiJsonBody::parse($request);
        $input = new InternalApiInput($body, ['divisions']);
        $input->throwIfInvalid();
        $divisions = [];

        foreach (is_array($body['divisions'] ?? null) ? $body['divisions'] : [] as $eventDivisionId => $leagueDivisionId) {
            if (!is_string($leagueDivisionId) && $leagueDivisionId !== null) {
                return new JsonResponse(['code' => 'invalid_input', 'message' => 'divisions maps an event division id to a league division id or null.', 'field' => 'divisions'], 422);
            }

            $divisions[(string) $eventDivisionId] = $leagueDivisionId;
        }

        $dispatched = LeagueApiRefusal::dispatch($this->messageBus, new SetLeagueEventDivisions($league->id->toString(), $divisions));

        if ($dispatched instanceof JsonResponse) {
            return $dispatched;
        }

        $this->leagueLiveUpdates->changed($league->id->toString());
        $league = $this->reader->get($league->id->toString());

        return new JsonResponse([
            'leagueId' => $league->id->toString(),
            'eventDivisions' => $this->reader->eventDivisions($league),
        ]);
    }
}
