<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Compete;

use SpeedPuzzling\Web\Exceptions\OnlineGiveawayNotFound;
use SpeedPuzzling\Web\Exceptions\OnlineGiveawayRefused;
use SpeedPuzzling\Web\Message\ChooseGiveawayPrize;
use SpeedPuzzling\Web\Services\OnlineGiveaways\OnlineGiveawaySignal;
use SpeedPuzzling\Web\Services\OnlineGiveaways\OnlineGiveawayWins;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineParticipantApi;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * "You won! Choose your prize" (docs/features/online-competitions/venue-parts.md §6 "Steps" 4, "Rules"): `POST
 * /api/compete/{token}/giveaways` `{winnerId, prizeId}` → `{chosen: true, wins}`, or `{chosen: false, refused, wins}`
 * (OnlineGiveawayRefused - answered 200, so a refusal is no connection trouble; `gone` = somebody took the last piece a
 * moment earlier: `wins` is what is left now). Only the link's own win (ChooseGiveawayPrize checks the participant).
 * The event's phones are told after the commit (OnlineGiveawaySignal).
 */
final class ApiChooseGiveawayPrizeController extends AbstractController
{
    public function __construct(
        private readonly OnlineParticipantApi $api,
        private readonly MessageBusInterface $messageBus,
        private readonly OnlineGiveawayWins $onlineGiveawayWins,
        private readonly OnlineGiveawaySignal $signal,
    ) {
    }

    #[Route(path: '/api/compete/{token}/giveaways', name: 'compete_api_choose_giveaway_prize', methods: ['POST'])]
    public function __invoke(Request $request, string $token): JsonResponse
    {
        $refusal = $this->api->admit($request, $token) ?? $this->api->admitEvents($token);

        if ($refusal !== null) {
            return $refusal;
        }

        $access = $this->api->access($token);

        if ($access instanceof JsonResponse) {
            return $access;
        }

        $body = $this->api->body($request);

        if ($body instanceof JsonResponse) {
            return $body;
        }

        $winnerId = $body['winnerId'] ?? null;
        $prizeId = $body['prizeId'] ?? null;

        if (!is_string($winnerId) || !is_string($prizeId) || $prizeId === '') {
            return $this->api->error('invalid_fields', JsonResponse::HTTP_UNPROCESSABLE_ENTITY);
        }

        $participantId = $access->participant->id->toString();
        $competitionId = $access->competition->id->toString();

        try {
            $this->messageBus->dispatch(new ChooseGiveawayPrize(
                winnerId: $winnerId,
                competitionId: $competitionId,
                prizeId: $prizeId,
                participantId: $participantId,
            ));
        } catch (HandlerFailedException $failed) {
            $previous = $failed->getPrevious();

            if ($previous instanceof OnlineGiveawayRefused) {
                return $this->api->json(['chosen' => false, 'refused' => $previous->reason, 'wins' => $this->onlineGiveawayWins->ofParticipant($participantId)]);
            }

            if ($previous instanceof OnlineGiveawayNotFound) {
                return $this->api->json(['chosen' => false, 'refused' => 'not_yours', 'wins' => $this->onlineGiveawayWins->ofParticipant($participantId)]);
            }

            throw $failed;
        }

        $this->signal->changed($competitionId);

        return $this->api->json(['chosen' => true, 'wins' => $this->onlineGiveawayWins->ofParticipant($participantId)]);
    }
}
