<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Compete;

use SpeedPuzzling\Web\Exceptions\OnlineLinkNotFound;
use SpeedPuzzling\Web\Message\CreateOnlinePairingCode;
use SpeedPuzzling\Web\Results\OnlinePairingCodeIssued;
use SpeedPuzzling\Web\Services\NameTagQrCode;
use SpeedPuzzling\Web\Services\OnlineRounds\OnlineParticipantApi;
use SpeedPuzzling\Web\Value\OnlineHeartbeat;
use SpeedPuzzling\Web\Value\RoundClock;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * A pairing code for a second device (docs/features/online-competitions/venue.md §4): `{deviceId}` (the device that shows
 * it - the server keeps which two devices a code paired) → `{code, expiresAtMs, pairUrl,
 * qrSvg}` - the code, when it stops working, the address to type it at (`/pair`) and a QR code of that address with the
 * code after `#` (the fragment never reaches a server, so no log holds it; the /pair page reads it). Like every
 * participant API answer `private, no-store`; limited per link like event batches. The code is never stored - only its
 * hash (OnlinePairingCode).
 */
final class ApiPairingCodeController extends AbstractController
{
    public function __construct(
        private readonly OnlineParticipantApi $api,
        private readonly MessageBusInterface $messageBus,
    ) {
    }

    #[Route(path: '/api/compete/{token}/pairing-code', name: 'compete_api_pairing_code', methods: ['POST'])]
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

        $deviceId = OnlineHeartbeat::deviceId($body['deviceId'] ?? null);

        if ($deviceId === null) {
            return $this->api->error('invalid_fields', JsonResponse::HTTP_UNPROCESSABLE_ENTITY);
        }

        try {
            $issued = $this->messageBus->dispatch(new CreateOnlinePairingCode($access->participant->id->toString(), $deviceId))
                ->last(HandledStamp::class)?->getResult();
        } catch (HandlerFailedException $failed) {
            if ($failed->getPrevious() instanceof OnlineLinkNotFound) {
                return $this->api->error('unknown_link', JsonResponse::HTTP_NOT_FOUND);
            }

            throw $failed;
        }

        assert($issued instanceof OnlinePairingCodeIssued);
        $pairUrl = $this->generateUrl('online_pair_link', [], UrlGeneratorInterface::ABSOLUTE_URL);

        return $this->api->json([
            'code' => $issued->code,
            'expiresAtMs' => RoundClock::milliseconds($issued->expiresAt),
            'pairUrl' => $pairUrl,
            'qrSvg' => NameTagQrCode::svgNotKept($pairUrl . '#' . $issued->code),
        ]);
    }
}
