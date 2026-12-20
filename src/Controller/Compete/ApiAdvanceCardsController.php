<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Compete;

use SpeedPuzzling\Web\Services\OnlineAdvance\AdvanceCards;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineParticipantApi;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The cards "Solve in advance" of a personal link as they are now (docs/features/online-competitions/venue-parts.md §7) -
 * asked by a page that carries some, when it opens and when it comes back. Who has none gets the 404 of a round that does
 * not exist (AdvanceRunApi::admit()): nobody learns that the feature is used.
 */
final class ApiAdvanceCardsController extends AbstractController
{
    public function __construct(
        private readonly OnlineParticipantApi $api,
        private readonly AdvanceCards $advanceCards,
    ) {
    }

    // The language of the page that asks: the cards carry links
    #[Route(path: '/api/compete/{token}/advance-cards/{_locale}', name: 'compete_api_advance_cards', requirements: ['_locale' => 'en|cs|es|ja|fr|de'], methods: ['GET'])]
    public function __invoke(Request $request, string $token): JsonResponse
    {
        $refusal = $this->api->admit($request, $token);

        if ($refusal !== null) {
            return $refusal;
        }

        $access = $this->api->access($token);

        if ($access instanceof JsonResponse) {
            return $access;
        }

        $cards = $this->advanceCards->of($access->participant, $token);

        return $cards === [] ? $this->api->error('unknown_round', JsonResponse::HTTP_NOT_FOUND) : $this->api->json(['cards' => $cards]);
    }
}
