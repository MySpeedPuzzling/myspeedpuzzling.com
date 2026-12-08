<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\InternalApi;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Message\SetLeagueDivisionPuzzles;
use SpeedPuzzling\Web\Services\InternalApi\LeagueApiReader;
use SpeedPuzzling\Web\Services\Leagues\LeagueLiveUpdates;
use SpeedPuzzling\Web\Services\Leagues\LeagueReader;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The organiser's "Puzzles this season" choices (SetLeagueDivisionPuzzles - the league's puzzles page;
 * docs/features/internal-api.md "Leagues"): `choices` [{"divisionId", "puzzleId", "shown": true|false|null}] - each pair
 * listed is set, null = back to automatic, pairs not listed keep theirs; `showTopTimes` optional. 422 `unknown` (field
 * `choices[i].divisionId` / `.puzzleId` - not a division of the league, not a puzzle of its nights) or `duplicate`.
 * Answers like the GET.
 */
final class PutLeaguePuzzlesController extends AbstractController
{
    public function __construct(
        private readonly MessageBusInterface $messageBus,
        private readonly LeagueApiReader $reader,
        private readonly LeagueReader $leagueReader,
        private readonly LeagueLiveUpdates $leagueLiveUpdates,
    ) {
    }

    #[Route(
        path: '/internal-api/leagues/{leagueId}/puzzles',
        requirements: ['leagueId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['PUT'],
    )]
    public function __invoke(string $leagueId, Request $request): JsonResponse
    {
        $league = $this->reader->get($leagueId);
        $body = InternalApiJsonBody::parse($request);
        $input = new InternalApiInput($body, ['choices', 'showTopTimes']);
        $showTopTimes = $input->bool('showTopTimes');
        $input->throwIfInvalid();

        $dispatched = LeagueApiRefusal::dispatch($this->messageBus, new SetLeagueDivisionPuzzles(
            $league->id->toString(),
            LeagueApiBody::divisionPuzzleChoices($body),
            $showTopTimes,
        ));

        if ($dispatched instanceof JsonResponse) {
            return $dispatched;
        }

        $this->leagueLiveUpdates->changed($league->id->toString());
        $response = new JsonResponse(LeaguePuzzlesJson::of($this->leagueReader->organiserView($league->id->toString(), null)));
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-store');

        return $response;
    }
}
