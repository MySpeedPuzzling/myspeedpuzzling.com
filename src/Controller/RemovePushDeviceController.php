<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use Ramsey\Uuid\Uuid;
use SpeedPuzzling\Web\Message\RemoveOwnPushDevice;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\UserLocaleListener;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * "Remove" next to a phone on the Notification settings page (docs/features/mobile-apps/push-notifications.md "Devices").
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class RemovePushDeviceController extends AbstractController
{
    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private MessageBusInterface $messageBus,
        readonly private TranslatorInterface $translator,
    ) {
    }

    #[Route(
        path: '/push-notifications/phones/{deviceId}/remove',
        name: 'push_device_remove',
        defaults: [UserLocaleListener::SPEAKS_PLAYER_LOCALE => true],
        methods: ['POST'],
    )]
    public function __invoke(Request $request, string $deviceId): Response
    {
        $player = $this->retrieveLoggedUserProfile->getProfile();

        if ($player === null || Uuid::isValid($deviceId) === false) {
            return $this->redirectToRoute('push_notification_settings', status: Response::HTTP_SEE_OTHER);
        }

        if ($this->isCsrfTokenValid(PushNotificationSettingsController::CSRF_TOKEN_ID, $request->request->getString('_token')) === false) {
            $this->addFlash('danger', $this->translator->trans('native_app.push.settings.expired'));

            return $this->redirectToRoute('push_notification_settings', status: Response::HTTP_SEE_OTHER);
        }

        $this->messageBus->dispatch(new RemoveOwnPushDevice($player->playerId, $deviceId));
        $this->addFlash('success', $this->translator->trans('native_app.push.phones.removed'));

        return $this->redirectToRoute('push_notification_settings', status: Response::HTTP_SEE_OTHER);
    }
}
