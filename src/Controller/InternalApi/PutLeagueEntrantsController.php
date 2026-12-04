<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\InternalApi;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\EventSubscriber\InternalApiAuditSubscriber;
use SpeedPuzzling\Web\Message\UpsertLeagueEntrants;
use SpeedPuzzling\Web\Results\League\LeagueEntrantsUpserted;
use SpeedPuzzling\Web\Services\InternalApi\LeagueApiReader;
use SpeedPuzzling\Web\Services\Leagues\LeagueLiveUpdates;
use SpeedPuzzling\Web\Value\League\LeagueEntrantSource;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Teams by ticket, in bulk (UpsertLeagueEntrants - what a roster import does; docs/features/internal-api.md
 * "Leagues"): `entrants` [{"tickets": [...], "name", "divisionId"?, "groupId"?}] - tickets no team holds = a new team; a
 * team holding them gets the new name and its new tickets, its division and side only when it has none. Rows of a
 * removed team or of two teams are skipped and named (`skippedRemoved`, `skippedConflicting`). Idempotent.
 */
final class PutLeagueEntrantsController extends AbstractController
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
        methods: ['PUT'],
    )]
    public function __invoke(string $leagueId, Request $request): JsonResponse
    {
        $leagueId = $this->reader->get($leagueId)->id->toString();
        $body = InternalApiJsonBody::parse($request);
        (new InternalApiInput($body, ['entrants']))->throwIfInvalid();

        $dispatched = LeagueApiRefusal::dispatch($this->messageBus, new UpsertLeagueEntrants($leagueId, LeagueApiBody::entrantUpserts($body), LeagueEntrantSource::Api));

        if ($dispatched instanceof JsonResponse) {
            return $dispatched;
        }

        $upserted = $dispatched->last(HandledStamp::class)?->getResult();
        assert($upserted instanceof LeagueEntrantsUpserted);
        $this->leagueLiveUpdates->changed($leagueId);
        $request->attributes->set(InternalApiAuditSubscriber::SUMMARY_ATTRIBUTE, ['created' => $upserted->created, 'updated' => $upserted->updated]);

        return new JsonResponse([
            'leagueId' => $leagueId,
            'created' => $upserted->created,
            'updated' => $upserted->updated,
            'skippedRemoved' => $upserted->skippedRemoved,
            'skippedConflicting' => $upserted->skippedConflicting,
            'entrants' => $this->reader->entrants($this->reader->get($leagueId)),
        ]);
    }
}
