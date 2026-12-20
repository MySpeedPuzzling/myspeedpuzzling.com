<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Compete;

use SpeedPuzzling\Web\Services\OnlineRounds\NextRoundTaps;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineAccessLight;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineParticipantApi;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * "Get ready for …" on the page of a round that is over (README §5.4 "After a round", panel `next_round_panel.js`): POST
 * `{roundId}` = the state's `nextRound`. From then on the link opens that round, in every browser (NextRoundTaps,
 * OnlineAccess::roundToStayOn()) - the page reads its state after it. Anything else than the round that is next changes
 * nothing and is no error: the page moved on already, or the schedule changed.
 */
final class ApiNextRoundController extends AbstractController
{
    // "End now" stores the end rounded up to the next whole second (CompetitionRound::endStopwatch()), so a tap right after
    // it may come before the stored end - and only a tap that is not older than the end counts (OnlineAccess::roundToStayOn())
    private const int END_ROUNDED_UP_MS = 1000;

    public function __construct(
        private readonly OnlineParticipantApi $api,
        private readonly NextRoundTaps $nextRoundTaps,
        private readonly OnlineAccessLight $onlineAccessLight,
    ) {
    }

    #[Route(path: '/api/compete/{token}/next-round', name: 'compete_api_next_round', methods: ['POST'])]
    public function __invoke(Request $request, string $token): JsonResponse
    {
        $refusal = $this->api->admit($request, $token);

        if ($refusal !== null) {
            return $refusal;
        }

        $body = $this->api->body($request);

        if ($body instanceof JsonResponse) {
            return $body;
        }

        $roundId = $body['roundId'] ?? null;

        if (!is_string($roundId)) {
            return $this->api->error('invalid_fields', JsonResponse::HTTP_UNPROCESSABLE_ENTITY);
        }

        $access = $this->api->access($token);

        if ($access instanceof JsonResponse) {
            return $access;
        }

        $goesOn = $access->nextRound !== null && $access->nextRound->id->toString() === strtolower($roundId);

        if ($goesOn) {
            $this->nextRoundTaps->record($access->participant->id->toString(), $this->api->nowMs() + self::END_ROUNDED_UP_MS);
            // The heartbeat names the next round from now on, on every device of the link
            $this->onlineAccessLight->forget($token);
        }

        return $this->api->json(['goesOn' => $goesOn]);
    }
}
