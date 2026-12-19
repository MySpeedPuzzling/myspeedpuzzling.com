<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Compete;

use SpeedPuzzling\Web\Exceptions\OnlineLinkNotFound;
use SpeedPuzzling\Web\Services\OnlineGiveaways\OnlineGiveawayWins;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineAccessLight;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineParticipantApi;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The winner's card (docs/features/online-competitions/venue-parts.md §6 "Who sees what") - `GET
 * /api/compete/{token}/giveaways` → `{serverNowMs, wins: [{winnerId, giveawayId, title, by, chosen, mayChoose,
 * waitingFor, prizes: [{id, name, left}]}]}` (OnlineGiveawayWins): the link's participant's own wins only - nobody
 * else's name, no prize value. Personal and stateless (the personal link is the right, OnlineParticipantApi's limits;
 * the participant from OnlineAccessLight's cache). Read by assets/online/winner_panel.js at once, on the data-free
 * `online.giveaway` signal (spread) and every 20 s without a live stream.
 */
final class ApiGiveawaysController extends AbstractController
{
    public function __construct(
        private readonly OnlineParticipantApi $api,
        private readonly OnlineAccessLight $onlineAccessLight,
        private readonly OnlineGiveawayWins $onlineGiveawayWins,
    ) {
    }

    #[Route(path: '/api/compete/{token}/giveaways', name: 'compete_api_giveaways', methods: ['GET'])]
    public function __invoke(Request $request, string $token): JsonResponse
    {
        $refusal = $this->api->admit($request, $token);

        if ($refusal !== null) {
            return $refusal;
        }

        try {
            $access = $this->onlineAccessLight->forToken($token);
        } catch (OnlineLinkNotFound) {
            return $this->api->error('unknown_link', JsonResponse::HTTP_NOT_FOUND);
        }

        return $this->api->json(['wins' => $this->onlineGiveawayWins->ofParticipant($access->participantId)]);
    }
}
