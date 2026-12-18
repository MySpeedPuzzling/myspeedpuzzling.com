<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Compete;

use SpeedPuzzling\Web\Message\ChangeOnlineTimelapseConsent;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineParticipantApi;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineTimelapseSettings;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Routing\Attribute\Route;

/**
 * "Make my time-lapse" (docs/features/online-competitions/venue.md §5): `{consent: true|false}` → `{timelapse: bool}` -
 * whether time-lapse pictures are taken now (the switch, unless the media consent was withdrawn). The person's own
 * consent, kept on the server (CompetitionParticipant::$onlineTimelapseConsentAt) and handed to every device of the link
 * in the state (`participant.timelapse`). Limited per link like event batches; `invalid_fields` 422 for anything but a
 * boolean; `timelapse_off` 404 while the time-lapse is not offered (OnlineTimelapseSettings).
 */
final class ApiTimelapseController extends AbstractController
{
    public function __construct(
        private readonly OnlineParticipantApi $api,
        private readonly MessageBusInterface $messageBus,
        private readonly OnlineTimelapseSettings $onlineTimelapseSettings,
    ) {
    }

    #[Route(path: '/api/compete/{token}/timelapse', name: 'compete_api_timelapse', methods: ['POST'])]
    public function __invoke(Request $request, string $token): JsonResponse
    {
        // Not offered (ONLINE_TIMELAPSE off): there is no switch to change
        if ($this->onlineTimelapseSettings->isOn() === false) {
            return $this->api->error('timelapse_off', JsonResponse::HTTP_NOT_FOUND);
        }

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

        $consent = $body['consent'] ?? null;

        if (!is_bool($consent)) {
            return $this->api->error('invalid_fields', JsonResponse::HTTP_UNPROCESSABLE_ENTITY);
        }

        $wanted = $this->messageBus->dispatch(new ChangeOnlineTimelapseConsent(
            competitionId: $access->competition->id->toString(),
            participantId: $access->participant->id->toString(),
            given: $consent,
        ))->last(HandledStamp::class)?->getResult();

        return $this->api->json(['timelapse' => $wanted === true]);
    }
}
