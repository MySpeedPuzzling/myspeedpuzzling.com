<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\InternalApi;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Message\AddRoundsToLeague;
use SpeedPuzzling\Web\Services\InternalApi\LeagueApiReader;
use SpeedPuzzling\Web\Services\Leagues\LeagueLiveUpdates;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * "Add these nights to my league" (AddRoundsToLeague; docs/features/internal-api.md "Leagues"): `rounds` [{"roundId",
 * "divisionId"?, "makeUp"?, "weekId"?}] - into the week named, else a make-up of the earlier week whose puzzle it is
 * (puzzle first), else the week its date falls in (a new week when none does). Rounds of any event of the league's
 * category - outside its home too (labelled on the organiser view). Answers the weeks.
 */
final class AddLeagueRoundsController extends AbstractController
{
    public function __construct(
        private readonly MessageBusInterface $messageBus,
        private readonly LeagueApiReader $reader,
        private readonly LeagueLiveUpdates $leagueLiveUpdates,
    ) {
    }

    #[Route(
        path: '/internal-api/leagues/{leagueId}/rounds',
        requirements: ['leagueId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['POST'],
    )]
    public function __invoke(string $leagueId, Request $request): JsonResponse
    {
        $league = $this->reader->get($leagueId);
        $body = InternalApiJsonBody::parse($request);
        (new InternalApiInput($body, ['rounds']))->throwIfInvalid();

        $dispatched = LeagueApiRefusal::dispatch($this->messageBus, new AddRoundsToLeague($league->id->toString(), LeagueApiBody::roundsToAdd($body), null));

        if ($dispatched instanceof JsonResponse) {
            return $dispatched;
        }

        $this->leagueLiveUpdates->changed($league->id->toString());
        $league = $this->reader->get($league->id->toString());

        return new JsonResponse(['leagueId' => $league->id->toString()] + $this->reader->weeks($league));
    }
}
