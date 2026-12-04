<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\InternalApi;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Message\SetLeagueGroups;
use SpeedPuzzling\Web\Services\InternalApi\LeagueApiReader;
use SpeedPuzzling\Web\Services\Leagues\LeagueLiveUpdates;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * A league's sides ("groups"), the whole list in order (SetLeagueGroups - the sides part of the divisions page;
 * docs/features/internal-api.md "Leagues"): `groups` [{"id"?, "name"}]. A side left out leaves its teams without one.
 */
final class PutLeagueGroupsController extends AbstractController
{
    public function __construct(
        private readonly MessageBusInterface $messageBus,
        private readonly LeagueApiReader $reader,
        private readonly LeagueLiveUpdates $leagueLiveUpdates,
    ) {
    }

    #[Route(
        path: '/internal-api/leagues/{leagueId}/groups',
        requirements: ['leagueId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['PUT'],
    )]
    public function __invoke(string $leagueId, Request $request): JsonResponse
    {
        $league = $this->reader->get($leagueId);
        $body = InternalApiJsonBody::parse($request);
        (new InternalApiInput($body, ['groups']))->throwIfInvalid();

        $dispatched = LeagueApiRefusal::dispatch($this->messageBus, new SetLeagueGroups($league->id->toString(), LeagueApiBody::namedItems($body, 'groups')));

        if ($dispatched instanceof JsonResponse) {
            return $dispatched;
        }

        $this->leagueLiveUpdates->changed($league->id->toString());
        $league = $this->reader->get($league->id->toString());

        return new JsonResponse(['leagueId' => $league->id->toString(), 'groups' => $this->reader->groups($league)]);
    }
}
