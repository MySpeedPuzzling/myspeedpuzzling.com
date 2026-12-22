<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\InternalApi;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Message\SetLeagueDivisions;
use SpeedPuzzling\Web\Services\InternalApi\LeagueApiReader;
use SpeedPuzzling\Web\Services\Leagues\LeagueLiveUpdates;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Routing\Attribute\Route;

/**
 * A league's divisions, the whole list in order (SetLeagueDivisions - the divisions page; docs/features/internal-api.md
 * "Leagues"): `divisions` [{"id"?, "name"}], `confirmClearing`. 409 `divisions_in_use` / `divisions_unmapped_rounds`
 * unless `confirmClearing`; `unlinkedParticipantIds` = people who kept only one of two links that now share a division.
 */
final class PutLeagueDivisionsController extends AbstractController
{
    public function __construct(
        private readonly MessageBusInterface $messageBus,
        private readonly LeagueApiReader $reader,
        private readonly LeagueLiveUpdates $leagueLiveUpdates,
    ) {
    }

    #[Route(
        path: '/internal-api/leagues/{leagueId}/divisions',
        requirements: ['leagueId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['PUT'],
    )]
    public function __invoke(string $leagueId, Request $request): JsonResponse
    {
        $league = $this->reader->get($leagueId);
        $body = InternalApiJsonBody::parse($request);
        $input = new InternalApiInput($body, ['divisions', 'confirmClearing']);
        $confirmClearing = $input->bool('confirmClearing') ?? false;
        $input->throwIfInvalid();

        $dispatched = LeagueApiRefusal::dispatch($this->messageBus, new SetLeagueDivisions(
            $league->id->toString(),
            LeagueApiBody::namedItems($body, 'divisions'),
            actingPlayerId: null,
            confirmClearing: $confirmClearing,
        ));

        if ($dispatched instanceof JsonResponse) {
            return $dispatched;
        }

        /** @var list<string> $unlinked */
        $unlinked = $dispatched->last(HandledStamp::class)?->getResult() ?? [];
        $this->leagueLiveUpdates->changed($league->id->toString());
        $league = $this->reader->get($league->id->toString());

        return new JsonResponse([
            'leagueId' => $league->id->toString(),
            'divisions' => $this->reader->divisions($league),
            'unlinkedParticipantIds' => $unlinked,
        ]);
    }
}
