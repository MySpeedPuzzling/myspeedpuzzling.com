<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use SpeedPuzzling\Web\Query\GetLockScreenSettings;
use SpeedPuzzling\Web\Query\GetPushTargets;
use SpeedPuzzling\Web\Results\NotificationTopicOverview;
use SpeedPuzzling\Web\Results\PlayerProfile;
use SpeedPuzzling\Web\Services\MessagingSettingsForms;
use SpeedPuzzling\Web\Services\PushSettingsForm;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\SettingsAutosave;
use SpeedPuzzling\Web\Services\ShownNotificationKinds;
use SpeedPuzzling\Web\Value\NotificationKind;
use SpeedPuzzling\Web\Value\PushInstallationCookie;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Settings → Notifications (docs/features/notifications.md "Settings"): what the player is told about and where, a line per
 * topic - its switches stand on the topic's own page (NotificationTopicSettingsController). In the apps also this phone's
 * permission, and the phones that receive notifications (docs/features/mobile-apps/push-notifications.md). Reached from
 * the ⚙ on the notifications page and from Settings. The route name stays from the time the page held only the push
 * switches; its old addresses redirect here (PushNotificationSettingsRedirectController).
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class PushNotificationSettingsController extends AbstractController
{
    public const string CSRF_TOKEN_ID = 'push_settings';

    /**
     * Until 2026-12-31 every switch stood on this page, in three forms: the bell's, the e-mails' and one without a name for
     * the phone. A page opened before still posts them here (the apps keep a page for the whole session), and they mean
     * the same: saved.
     */
    public const string FORMER_BELL_FORM = 'notification_settings_in_app';
    public const string FORMER_EMAIL_FORM = 'notification_settings_email';

    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private GetPushTargets $getPushTargets,
        readonly private GetLockScreenSettings $getLockScreenSettings,
        readonly private TranslatorInterface $translator,
        readonly private ShownNotificationKinds $shownNotificationKinds,
        readonly private MessagingSettingsForms $messagingSettingsForms,
        readonly private PushSettingsForm $pushSettingsForm,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/nastaveni-upozorneni',
            'en' => '/en/notification-settings',
            'es' => '/es/ajustes-de-notificaciones',
            'ja' => '/ja/通知設定',
            'fr' => '/fr/parametres-notifications',
            'de' => '/de/benachrichtigungseinstellungen',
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

        $kinds = $this->shownNotificationKinds->of($player);

        if ($request->isMethod('POST')) {
            $saved = $this->saveFormerForm($request, $player, $kinds);

            if (SettingsAutosave::isAskedBy($request)) {
                return SettingsAutosave::answer($saved);
            }

            $this->addFlash($saved ? 'success' : 'danger', $this->translator->trans($saved ? 'settings.saved_flash' : 'native_app.push.settings.expired'));

            return $this->redirectToRoute('push_notification_settings', status: Response::HTTP_SEE_OTHER);
        }

        return $this->render('push/settings.html.twig', [
            'topics' => NotificationTopicOverview::all(
                $kinds,
                $this->messagingSettingsForms->stored($player),
                $this->getPushTargets->settingsOf($player->playerId),
                $this->getLockScreenSettings->ofPlayer($player->playerId),
            ),
            'phones' => $this->getPushTargets->phonesOf($player->playerId),
            'this_installation' => PushInstallationCookie::read($request),
        ]);
    }

    /**
     * @param list<NotificationKind> $kinds
     */
    private function saveFormerForm(Request $request, PlayerProfile $player, array $kinds): bool
    {
        $fields = [
            self::FORMER_BELL_FORM => array_merge(...array_map(static fn (NotificationKind $kind): array => $kind->bellFields(), $kinds)),
            self::FORMER_EMAIL_FORM => array_merge(...array_map(static fn (NotificationKind $kind): array => $kind->emailFields(), $kinds)),
        ];

        foreach ($fields as $name => $shown) {
            $form = $this->messagingSettingsForms->create($player, $shown, $name);
            $form->handleRequest($request);

            if ($form->isSubmitted()) {
                if ($form->isValid()) {
                    $this->messagingSettingsForms->save($player, $form, SettingsAutosave::changedNames($request));
                }

                return $form->isValid();
            }
        }

        if ($this->isCsrfTokenValid(self::CSRF_TOKEN_ID, $request->request->getString('_token')) === false) {
            return false;
        }

        $this->pushSettingsForm->save($player->playerId, $request, NotificationKind::pushCategories($kinds));

        return true;
    }
}
