<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\OnlineRounds;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Services\OfficialResultsApi;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineOrganiserApi;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlinePeople;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Who is who in the event for its hosts - the control room and the studio page know a camera or a voice by it
 * (docs/features/online-competitions/venue-parts.md §0, §1): the organiser's view of OnlinePeople, everybody by the names
 * the organiser typed. JSON on the rules of the round's control room (OnlineOrganiserApi).
 */
final class OnlineLivePeopleController extends AbstractController
{
    public function __construct(
        private readonly OnlineOrganiserApi $api,
        private readonly OnlinePeople $onlinePeople,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/online-kola/{roundId}/people.json',
            'en' => '/en/online-rounds/{roundId}/people.json',
            'es' => '/es/online-rounds/{roundId}/people.json',
            'ja' => '/ja/online-rounds/{roundId}/people.json',
            'fr' => '/fr/online-rounds/{roundId}/people.json',
            'de' => '/de/online-rounds/{roundId}/people.json',
        ],
        name: 'online_live_people',
        requirements: ['roundId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['GET'],
    )]
    public function __invoke(Request $request, string $roundId): JsonResponse
    {
        $access = $this->api->authorise($request, $roundId, review: false);

        if ($access instanceof JsonResponse) {
            return $access;
        }

        return OfficialResultsApi::json($this->onlinePeople->forOrganiser($access['round']));
    }
}
