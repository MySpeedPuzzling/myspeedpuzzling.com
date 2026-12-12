<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The page's addresses from the time it held only the push switches (2026-12-02 - 12-12): links in older app builds'
 * notes, e-mails and bookmarks land on Notification settings (PushNotificationSettingsController)
 */
final class PushNotificationSettingsRedirectController extends AbstractController
{
    #[Route(
        path: [
            'cs' => '/push-notifikace',
            'en' => '/en/push-notifications',
            'es' => '/es/notificaciones-push',
            'ja' => '/ja/プッシュ通知',
            'fr' => '/fr/notifications-push',
            'de' => '/de/push-benachrichtigungen',
        ],
        name: 'push_notification_settings_old',
        methods: ['GET'],
    )]
    public function __invoke(): Response
    {
        return $this->redirectToRoute('push_notification_settings', status: Response::HTTP_MOVED_PERMANENTLY);
    }
}
