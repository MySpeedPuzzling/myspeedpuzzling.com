<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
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
        methods: ['GET', 'POST'],
    )]
    public function __invoke(Request $request): Response
    {
        // The query string goes along (`?pushed=` of an old push link, a return URL); a POST from a page that was still
        // open keeps its method and body (307), so its switches are saved at the new address
        $url = $this->generateUrl('push_notification_settings');
        $query = $request->getQueryString();

        return $this->redirect(
            $query === null ? $url : $url . '?' . $query,
            $request->isMethod('POST') ? Response::HTTP_TEMPORARY_REDIRECT : Response::HTTP_MOVED_PERMANENTLY,
        );
    }
}
