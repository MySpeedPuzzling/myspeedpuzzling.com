<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\InternalApi;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\EventSubscriber\InternalApiAuditSubscriber;
use SpeedPuzzling\Web\Message\AddLeagueEntrant;
use SpeedPuzzling\Web\Services\InternalApi\LeagueApiReader;
use SpeedPuzzling\Web\Services\Leagues\LeagueLiveUpdates;
use SpeedPuzzling\Web\Value\League\LeagueEntrantSource;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * One new team (AddLeagueEntrant - "Add a team" on the teams page; docs/features/internal-api.md "Leagues"): `name`,
 * `divisionId` (required once the league has divisions), `groupId` (side), `tickets`. 201 + the team; 409
 * `ticket_taken`, 422 `division_required` / `unknown` / `duplicate` / ….
 */
final class AddLeagueEntrantController extends AbstractController
{
    public function __construct(
        private readonly MessageBusInterface $messageBus,
        private readonly LeagueApiReader $reader,
        private readonly LeagueLiveUpdates $leagueLiveUpdates,
    ) {
    }

    #[Route(
        path: '/internal-api/leagues/{leagueId}/entrants',
        requirements: ['leagueId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['POST'],
    )]
    public function __invoke(string $leagueId, Request $request): JsonResponse
    {
        $leagueId = $this->reader->get($leagueId)->id->toString();
        $input = InternalApiInput::fromRequest($request, ['name', 'divisionId', 'groupId', 'tickets']);
        $name = $input->string('name', required: true);
        $divisionId = $input->id('divisionId');
        $groupId = $input->id('groupId');
        $tickets = $input->stringList('tickets') ?? [];
        $input->throwIfInvalid();

        $entrantId = Uuid::uuid7();
        $dispatched = LeagueApiRefusal::dispatch($this->messageBus, new AddLeagueEntrant(
            entrantId: $entrantId,
            leagueId: $leagueId,
            name: (string) $name,
            divisionId: $divisionId,
            groupId: $groupId,
            externalIds: $tickets,
            source: LeagueEntrantSource::Api,
        ));

        if ($dispatched instanceof JsonResponse) {
            return $dispatched;
        }

        $this->leagueLiveUpdates->changed($leagueId);
        $request->attributes->set(InternalApiAuditSubscriber::CREATED_ID_ATTRIBUTE, $entrantId->toString());

        return new JsonResponse($this->reader->entrant($this->reader->get($leagueId), $entrantId->toString()), Response::HTTP_CREATED);
    }
}
