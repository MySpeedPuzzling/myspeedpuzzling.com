<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\StoreBilling;

use Psr\Log\LoggerInterface;
use SpeedPuzzling\Web\Exceptions\InvalidGooglePlayPush;
use SpeedPuzzling\Web\Exceptions\StoreBillingRetryLater;
use SpeedPuzzling\Web\Message\HandleStoreNotification;
use SpeedPuzzling\Web\Services\StoreBilling\Google\GooglePlayNotification;
use SpeedPuzzling\Web\Services\StoreBilling\Google\GooglePlayPushVerifier;
use SpeedPuzzling\Web\Value\StoreKind;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Google Play Real-time developer notifications through a Pub/Sub push subscription (H §12.1, §12.3). Server to server:
 * the `stateless` firewall, no session, no CSRF - Google's OIDC token is the authentication. Only verifies and
 * dispatches; the state comes from `purchases.subscriptionsv2.get`.
 *
 * Answers: 204 = acknowledged (done, duplicate, ignored); 401 = not Google's push / not ours (nothing stored); 503 = the
 * API read failed, Pub/Sub redelivers with its backoff for up to its retention (7 days).
 */
final class GooglePlayNotificationController extends AbstractController
{
    public function __construct(
        private readonly GooglePlayPushVerifier $verifier,
        private readonly MessageBusInterface $messageBus,
        private readonly LoggerInterface $logger,
        #[Autowire('%env(trim:string:GOOGLE_PLAY_PACKAGE_NAME)%')]
        private readonly string $packageName,
        #[Autowire('%env(trim:string:GOOGLE_PLAY_PUBSUB_SUBSCRIPTION)%')]
        private readonly string $pubSubSubscription,
    ) {
    }

    #[Route(path: '/webhooks/google-play', name: 'google_play_notification', methods: ['POST'])]
    public function __invoke(Request $request): Response
    {
        try {
            $this->verifier->verify($request->headers->get('Authorization'));
        } catch (InvalidGooglePlayPush $exception) {
            // Anyone can POST here - routine, never an incident (H §12.8)
            $this->logger->info('Rejected Google Play notification', ['exception' => $exception]);

            return new Response('', Response::HTTP_UNAUTHORIZED);
        }

        try {
            $notification = GooglePlayNotification::fromPushBody($request->getContent(), $this->packageName, $this->pubSubSubscription);
        } catch (InvalidGooglePlayPush $exception) {
            // Google's own push, but not ours (another package or subscription) or not parseable: acknowledged, so
            // Pub/Sub does not redeliver it for 7 days (review N5)
            $this->logger->info('Acknowledged a Google Play push that is not ours', ['exception' => $exception]);

            return new Response('', Response::HTTP_NO_CONTENT);
        }

        try {
            $this->messageBus->dispatch(new HandleStoreNotification(
                store: StoreKind::GooglePlay,
                notificationId: $notification->messageId,
                type: $notification->type,
                subtype: null,
                action: $notification->action,
                storeKey: $notification->purchaseToken,
                signedAt: $notification->eventAt,
                revokedAt: $notification->revokedAt,
            ));
        } catch (HandlerFailedException $exception) {
            if ($exception->getWrappedExceptions(StoreBillingRetryLater::class, true) !== []) {
                return new Response('', Response::HTTP_SERVICE_UNAVAILABLE);
            }

            throw $exception;
        }

        return new Response('', Response::HTTP_NO_CONTENT);
    }
}
