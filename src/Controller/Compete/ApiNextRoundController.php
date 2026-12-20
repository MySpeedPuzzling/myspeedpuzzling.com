<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Compete;

use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Services\OnlineRounds\NextRoundTaps;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineAccessLight;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineEntryLiveSignal;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineParticipantApi;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * "Get ready for …" on the page of a round that is over (README §5.4 "After a round", panel `next_round_panel.js`): POST
 * `{roundId}` = the state's `nextRound`. From then on the link opens that round, in every browser (NextRoundTaps,
 * OnlineAccess::roundToStayOn()) - the page reads its state after it. Anything else than the round that is next changes
 * nothing and is no error: the page moved on already, or the schedule changed. Not stored (redis-state is gone): 503, the page
 * keeps the button.
 */
final class ApiNextRoundController extends AbstractController
{
    public function __construct(
        private readonly OnlineParticipantApi $api,
        private readonly NextRoundTaps $nextRoundTaps,
        private readonly OnlineAccessLight $onlineAccessLight,
        private readonly OnlineEntryLiveSignal $onlineEntryLiveSignal,
        private readonly LoggerInterface $logger,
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
            try {
                $this->nextRoundTaps->record($access->participant->id->toString(), $access->nextRound->id->toString(), $this->api->nowMs() + NextRoundTaps::END_ROUNDED_UP_MS);
            } catch (\Throwable $e) {
                $this->logger->info('A tap to the next round was not stored - the page says to try again', ['exception' => $e]);

                return $this->api->error('try_again', JsonResponse::HTTP_SERVICE_UNAVAILABLE);
            }

            // The heartbeat names the next round from now on, on every device of the link - and the ones paired with this
            // one read their state at once
            $this->onlineAccessLight->forget($token);

            if ($access->entry !== null) {
                $this->onlineEntryLiveSignal->changed(OnlineEntryLiveSignal::keyOf($access->entry));
            }
        }

        return $this->api->json(['goesOn' => $goesOn]);
    }
}
