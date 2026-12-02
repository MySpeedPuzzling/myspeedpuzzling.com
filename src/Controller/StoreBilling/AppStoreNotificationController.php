<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\StoreBilling;

use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Exceptions\InvalidAppStoreSignedData;
use SpeedPuzzling\Web\Exceptions\StoreBillingRetryLater;
use SpeedPuzzling\Web\Message\HandleStoreNotification;
use SpeedPuzzling\Web\Services\StoreBilling\Apple\AppStoreSignedDataVerifier;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * App Store Server Notifications V2 (H §12.1, §12.2) - Apple posts `{"signedPayload": "<JWS>"}` for production and
 * sandbox to this one URL. Server to server: the `stateless` firewall, no session, no CSRF - Apple's signature is the
 * authentication. Only verifies and dispatches; the subscription's state comes from the App Store Server API read the
 * notification triggers.
 *
 * Answers: 200 = done (also duplicates, ignored types); 400 = not Apple's / not ours (nothing stored - Apple retries a
 * genuine one for 3 days, time to fix a configuration); 503 = the API read failed, Apple redelivers (1/12/24/48/72 h).
 */
final class AppStoreNotificationController extends AbstractController
{
    public function __construct(
        private readonly AppStoreSignedDataVerifier $verifier,
        private readonly MessageBusInterface $messageBus,
        private readonly LoggerInterface $logger,
    ) {
    }

    #[Route(path: '/webhooks/app-store', name: 'app_store_notification', methods: ['POST'])]
    public function __invoke(Request $request): Response
    {
        $body = json_decode($request->getContent(), true);
        $signedPayload = is_array($body) ? ($body['signedPayload'] ?? null) : null;

        if (!is_string($signedPayload) || $signedPayload === '') {
            return new Response('', Response::HTTP_BAD_REQUEST);
        }

        try {
            $notification = $this->verifier->verifyNotification($signedPayload);
        } catch (InvalidAppStoreSignedData $exception) {
            if ($exception->wrongApp) {
                // Signed by Apple's chain, but for another bundle / app Apple ID: our configuration refuses a real
                // notification (a typo in APP_STORE_APP_APPLE_ID drops every production notification) - review S4
                $this->logger->warning('A genuine App Store notification failed our app check - check APP_STORE_BUNDLE_ID / APP_STORE_APP_APPLE_ID', [
                    'exception' => $exception,
                ]);
            } else {
                // Anyone can POST here - routine, never an incident (H §12.8)
                $this->logger->info('Rejected App Store notification', ['exception' => $exception]);
            }

            return new Response('', Response::HTTP_BAD_REQUEST);
        }

        try {
            $this->messageBus->dispatch(HandleStoreNotification::fromAppStore($notification));
        } catch (HandlerFailedException $exception) {
            if ($exception->getWrappedExceptions(StoreBillingRetryLater::class, true) !== []) {
                return new Response('', Response::HTTP_SERVICE_UNAVAILABLE);
            }

            throw $exception;
        }

        return new Response('', Response::HTTP_OK);
    }
}
