<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\InternalApi;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Message\EditLeagueEntrant;
use SpeedPuzzling\Web\Services\InternalApi\LeagueApiReader;
use SpeedPuzzling\Web\Services\Leagues\LeagueLiveUpdates;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * A team's name, division, side and tickets (EditLeagueEntrant - "Edit" on the teams page; docs/features/
 * internal-api.md "Leagues"): a field left out keeps its value; `tickets` is the whole list (a ticket left out is
 * deleted); null `divisionId` / `groupId` clears it. 409 `ticket_taken` / `two_teams_in_division`.
 */
final class UpdateLeagueEntrantController extends AbstractController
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
        methods: ['PATCH'],
    )]
    public function __invoke(string $leagueId, string $entrantId, Request $request): JsonResponse
    {
        $league = $this->reader->get($leagueId);
        $leagueId = $league->id->toString();
        $current = $this->reader->entrant($league, $entrantId);

        if (($current['deleted'] ?? false) === true) {
            throw $this->createNotFoundException('No such team in this league.');
        }

        $input = InternalApiInput::fromRequest($request, ['name', 'divisionId', 'groupId', 'tickets']);
        $name = $input->has('name') ? $input->string('name', required: true) : $current['name'];
        $divisionId = $input->has('divisionId') ? $input->id('divisionId') : $current['divisionId'];
        $groupId = $input->has('groupId') ? $input->id('groupId') : $current['groupId'];
        $tickets = $input->has('tickets')
            ? $input->stringList('tickets') ?? []
            : (is_array($current['tickets'] ?? null) ? array_values(array_filter($current['tickets'], is_string(...))) : []);
        $input->throwIfInvalid();

        $dispatched = LeagueApiRefusal::dispatch($this->messageBus, new EditLeagueEntrant(
            entrantId: strtolower($entrantId),
            leagueId: $leagueId,
            name: is_string($name) ? $name : '',
            divisionId: is_string($divisionId) ? $divisionId : null,
            groupId: is_string($groupId) ? $groupId : null,
            externalIds: $tickets,
        ));

        if ($dispatched instanceof JsonResponse) {
            return $dispatched;
        }

        $this->leagueLiveUpdates->changed($leagueId);

        return new JsonResponse($this->reader->entrant($this->reader->get($leagueId), $entrantId));
    }
}
