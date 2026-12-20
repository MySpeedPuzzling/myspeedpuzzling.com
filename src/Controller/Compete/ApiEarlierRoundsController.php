<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Compete;

use SpeedPuzzling\Web\Services\OnlineRounds\OnlineEarlierRounds;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineParticipantApi;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * "Your earlier rounds" on the compete page (README §5.4 "After a round", panel `earlier_rounds_panel.js`): the link's own
 * rounds of the event that are over, besides the one the page is about - `{rounds: [{id, name, endedAtMs, result,
 * timelapse, resultsUrl}]}` (OnlineEarlierRounds). Nobody else's: the personal link is the access right.
 */
final class ApiEarlierRoundsController extends AbstractController
{
    public function __construct(
        private readonly OnlineParticipantApi $api,
        private readonly OnlineEarlierRounds $onlineEarlierRounds,
    ) {
    }

    // The language of the page that asks: the answer carries links
    #[Route(path: '/api/compete/{token}/earlier-rounds/{_locale}', name: 'compete_api_earlier_rounds', requirements: ['_locale' => 'en|cs|es|ja|fr|de'], methods: ['GET'])]
    public function __invoke(Request $request, string $token): JsonResponse
    {
        $refusal = $this->api->admit($request, $token);

        if ($refusal !== null) {
            return $refusal;
        }

        $access = $this->api->access($token);

        return $access instanceof JsonResponse ? $access : $this->api->json(['rounds' => $this->onlineEarlierRounds->of($access)]);
    }
}
