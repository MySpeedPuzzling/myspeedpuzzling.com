<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Compete;

use Psr\Clock\ClockInterface;
use SpeedPuzzling\Web\Exceptions\OnlineLinkNotFound;
use SpeedPuzzling\Web\Query\GetPartnersAtEvent;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineAccessLight;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineParticipantApi;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Whom the link's participant plays with in the event's pair and team rounds to come (docs/features/online-competitions/
 * venue-parts.md §9) - `GET /api/compete/{token}/partners` → `{serverNowMs, partners: [{roundId, round, state, names}]}`
 * (PartnersAtEvent). Before the organiser confirmed a pair it answers what the person typed, never whom it may be nor why
 * it waits. Personal and stateless (the personal link is the right, OnlineParticipantApi's limits; the participant from
 * OnlineAccessLight's cache). Read by assets/online/partners_panel.js on the data-free `online.people` signal (spread) and
 * every 20 s without a live stream - only on pages of an event with such a round.
 */
final class ApiPartnersController extends AbstractController
{
    public function __construct(
        private readonly OnlineParticipantApi $api,
        private readonly OnlineAccessLight $onlineAccessLight,
        private readonly GetPartnersAtEvent $getPartnersAtEvent,
        private readonly ClockInterface $clock,
    ) {
    }

    #[Route(path: '/api/compete/{token}/partners', name: 'compete_api_partners', methods: ['GET'])]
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

        return $this->api->json(['partners' => $this->getPartnersAtEvent->ofParticipant($access->participantId, $this->clock->now())]);
    }
}
