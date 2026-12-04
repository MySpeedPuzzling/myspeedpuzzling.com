<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\InternalApi;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Message\SetLeagueWeeks;
use SpeedPuzzling\Web\Services\InternalApi\LeagueApiReader;
use SpeedPuzzling\Web\Services\Leagues\LeagueLiveUpdates;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * A league's weeks with their rounds, the whole list in order (SetLeagueWeeks - the weeks page; docs/features/
 * internal-api.md "Leagues"): `expectedVersion` (the `weeksVersion` read - 409 `weeks_changed` when somebody changed
 * them meanwhile) and `weeks` [{"id"?, "name"?, "startsOn"?, "counts"?, "rounds": [{"roundId", "divisionId"?,
 * "makeUp"?}]}]; a week left out is removed with its rounds. Answers the weeks and their new version.
 */
final class PutLeagueWeeksController extends AbstractController
{
    public function __construct(
        private readonly MessageBusInterface $messageBus,
        private readonly LeagueApiReader $reader,
        private readonly LeagueLiveUpdates $leagueLiveUpdates,
    ) {
    }

    #[Route(
        path: '/internal-api/leagues/{leagueId}/weeks',
        requirements: ['leagueId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['PUT'],
    )]
    public function __invoke(string $leagueId, Request $request): JsonResponse
    {
        $league = $this->reader->get($leagueId);
        $body = InternalApiJsonBody::parse($request);
        $input = new InternalApiInput($body, ['weeks', 'expectedVersion']);
        $expectedVersion = $input->string('expectedVersion', required: true);
        $input->throwIfInvalid();

        $dispatched = LeagueApiRefusal::dispatch($this->messageBus, new SetLeagueWeeks(
            leagueId: $league->id->toString(),
            weeks: LeagueApiBody::weeks($body, LeagueApiBody::keptPlaces($this->reader->weekSettings($league))),
            expectedVersion: (string) $expectedVersion,
            actingPlayerId: null,
        ));

        if ($dispatched instanceof JsonResponse) {
            return $dispatched;
        }

        $this->leagueLiveUpdates->changed($league->id->toString());
        $league = $this->reader->get($league->id->toString());

        return new JsonResponse(['leagueId' => $league->id->toString()] + $this->reader->weeks($league));
    }
}
