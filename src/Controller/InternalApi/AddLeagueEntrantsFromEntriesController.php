<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\InternalApi;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\EventSubscriber\InternalApiAuditSubscriber;
use SpeedPuzzling\Web\Message\AddLeagueEntrantsFromEntries;
use SpeedPuzzling\Web\Services\InternalApi\LeagueApiReader;
use SpeedPuzzling\Web\Services\Leagues\LeagueLiveUpdates;
use SpeedPuzzling\Web\Value\League\LeagueEntrantFromEntry;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * "Add as a new team", one or in bulk (AddLeagueEntrantsFromEntries; docs/features/internal-api.md "Leagues"):
 * `teams` [{"entry": "team:<id>" | "participant_round:<id>", "name", "divisionId"?, "groupId"?}] - the organiser
 * view's `unlinked[].entry`; the entry's people are linked to the new team (a team row without people: the entry itself).
 * 201 + the new teams' ids in order; 409 `two_teams_in_division`, 422 `not_in_league`.
 */
final class AddLeagueEntrantsFromEntriesController extends AbstractController
{
    public function __construct(
        private readonly MessageBusInterface $messageBus,
        private readonly LeagueApiReader $reader,
        private readonly LeagueLiveUpdates $leagueLiveUpdates,
    ) {
    }

    #[Route(
        path: '/internal-api/leagues/{leagueId}/entrants/from-entries',
        requirements: ['leagueId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['POST'],
    )]
    public function __invoke(string $leagueId, Request $request): JsonResponse
    {
        $leagueId = $this->reader->get($leagueId)->id->toString();
        $body = InternalApiJsonBody::parse($request);
        (new InternalApiInput($body, ['teams']))->throwIfInvalid();
        $teams = [];

        foreach (LeagueApiBody::objects($body, 'teams') as $index => $item) {
            $input = new InternalApiInput($item, ['entry', 'name', 'divisionId', 'groupId']);
            $name = $input->string('name', required: true);
            $divisionId = $input->id('divisionId');
            $groupId = $input->id('groupId');
            $input->throwIfInvalid();
            $teams[] = new LeagueEntrantFromEntry(
                entrantId: Uuid::uuid7(),
                entry: LeagueApiBody::entry($item['entry'] ?? null, sprintf('teams[%d].entry', $index)),
                name: (string) $name,
                divisionId: $divisionId,
                groupId: $groupId,
            );
        }

        $dispatched = LeagueApiRefusal::dispatch($this->messageBus, new AddLeagueEntrantsFromEntries($leagueId, $teams));

        if ($dispatched instanceof JsonResponse) {
            return $dispatched;
        }

        $this->leagueLiveUpdates->changed($leagueId);
        $ids = array_map(static fn (LeagueEntrantFromEntry $team): string => $team->entrantId->toString(), $teams);
        $request->attributes->set(InternalApiAuditSubscriber::SUMMARY_ATTRIBUTE, ['created' => count($ids)]);

        return new JsonResponse(['leagueId' => $leagueId, 'entrantIds' => $ids], Response::HTTP_CREATED);
    }
}
