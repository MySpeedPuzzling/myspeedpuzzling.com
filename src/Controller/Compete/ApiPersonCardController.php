<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Compete;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineParticipantApi;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlinePeople;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * A person's card on the compete page (docs/features/online-competitions/venue-parts.md §1 "The card's data",
 * assets/online/player_card.js): `{id, name, country, avatar, profileUrl, level, rating}` of a person this link's
 * `people` answer gives `card: true` (OnlinePeople::cardFor()) - anybody else is one `not_found` 404, whatever the reason.
 * The personal link is the right, limited like `people`.
 */
final class ApiPersonCardController extends AbstractController
{
    public function __construct(
        private readonly OnlineParticipantApi $api,
        private readonly OnlinePeople $onlinePeople,
    ) {
    }

    #[Route(
        path: '/api/compete/{token}/people/{participantId}/card',
        name: 'compete_api_person_card',
        requirements: ['participantId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['GET'],
    )]
    public function __invoke(Request $request, string $token, string $participantId): JsonResponse
    {
        $refusal = $this->api->admitPeople($request, $token);

        if ($refusal !== null) {
            return $refusal;
        }

        $access = $this->api->access($token);

        if ($access instanceof JsonResponse) {
            return $access;
        }

        $card = $this->onlinePeople->cardFor($access, $participantId);

        if ($card === null) {
            return $this->api->error('not_found', JsonResponse::HTTP_NOT_FOUND);
        }

        return $this->api->json($card);
    }
}
