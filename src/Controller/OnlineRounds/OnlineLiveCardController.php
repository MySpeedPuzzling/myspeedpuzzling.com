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
 * A person's card for the hosts - control room, studio (docs/features/online-competitions/venue-parts.md §1 "The card's
 * data"): OnlinePeople::cardForOrganiser(), on the rules of the round's control room (OnlineOrganiserApi). Under the
 * round like `online_live_people` (the doc's `/online-competitions/{competitionId}/…` would need a second access rule).
 * A person without a card (no account, a private profile, not in the event) is 404.
 */
final class OnlineLiveCardController extends AbstractController
{
    public function __construct(
        private readonly OnlineOrganiserApi $api,
        private readonly OnlinePeople $onlinePeople,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/online-kola/{roundId}/people/{participantId}/card.json',
            'en' => '/en/online-rounds/{roundId}/people/{participantId}/card.json',
            'es' => '/es/online-rounds/{roundId}/people/{participantId}/card.json',
            'ja' => '/ja/online-rounds/{roundId}/people/{participantId}/card.json',
            'fr' => '/fr/online-rounds/{roundId}/people/{participantId}/card.json',
            'de' => '/de/online-rounds/{roundId}/people/{participantId}/card.json',
        ],
        name: 'online_live_card',
        requirements: ['roundId' => FirstTryConflictsController::ID_REQUIREMENT, 'participantId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['GET'],
    )]
    public function __invoke(Request $request, string $roundId, string $participantId): JsonResponse
    {
        $access = $this->api->authorise($request, $roundId, review: false);

        if ($access instanceof JsonResponse) {
            return $access;
        }

        $card = $this->onlinePeople->cardForOrganiser($access['round'], $participantId);

        if ($card === null) {
            return OfficialResultsApi::json(['error' => 'not_found'], JsonResponse::HTTP_NOT_FOUND);
        }

        return OfficialResultsApi::json($card);
    }
}
