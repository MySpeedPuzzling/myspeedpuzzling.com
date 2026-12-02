<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use SpeedPuzzling\Web\Message\EditPushSettings;
use SpeedPuzzling\Web\Query\GetPushTargets;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\PushCategory;
use SpeedPuzzling\Web\Value\PushInstallationCookie;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The push switches, one per category (docs/features/mobile-apps/push-notifications.md "What is pushed") - and in an
 * app that can push, the card that turns pushes on for this phone. Linked from the notifications page and Edit profile in
 * the apps; on the web it is reachable too (the switches are the player's, for all their phones).
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class PushNotificationSettingsController extends AbstractController
{
    public const string CSRF_TOKEN_ID = 'push_settings';

    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private GetPushTargets $getPushTargets,
        readonly private MessageBusInterface $messageBus,
        readonly private TranslatorInterface $translator,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/push-notifikace',
            'en' => '/en/push-notifications',
            'es' => '/es/notificaciones-push',
            'ja' => '/ja/プッシュ通知',
            'fr' => '/fr/notifications-push',
            'de' => '/de/push-benachrichtigungen',
        ],
        name: 'push_notification_settings',
        methods: ['GET', 'POST'],
    )]
    public function __invoke(Request $request): Response
    {
        $player = $this->retrieveLoggedUserProfile->getProfile();

        if ($player === null) {
            return $this->redirectToRoute('homepage');
        }

        if ($request->isMethod('POST')) {
            if ($this->isCsrfTokenValid(self::CSRF_TOKEN_ID, $request->request->getString('_token')) === false) {
                $this->addFlash('danger', $this->translator->trans('native_app.push.settings.expired'));

                return $this->redirectToRoute('push_notification_settings', status: Response::HTTP_SEE_OTHER);
            }

            $chosen = $request->request->all('categories');
            $categories = [];

            foreach (PushCategory::cases() as $category) {
                $categories[$category->value] = ($chosen[$category->value] ?? null) === '1';
            }

            $this->messageBus->dispatch(new EditPushSettings($player->playerId, $categories));
            $this->addFlash('success', $this->translator->trans('native_app.push.settings.saved'));

            return $this->redirectToRoute('push_notification_settings', status: Response::HTTP_SEE_OTHER);
        }

        return $this->render('push/settings.html.twig', [
            'categories' => PushCategory::cases(),
            'settings' => $this->getPushTargets->settingsOf($player->playerId),
            'phones' => $this->getPushTargets->phonesOf($player->playerId),
            'this_installation' => PushInstallationCookie::read($request),
        ]);
    }
}
