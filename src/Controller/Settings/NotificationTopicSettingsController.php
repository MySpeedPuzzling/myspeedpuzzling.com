<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Settings;

use SpeedPuzzling\Web\Message\EditLockScreenSettings;
use SpeedPuzzling\Web\Query\GetLockScreenSettings;
use SpeedPuzzling\Web\Query\GetPushTargets;
use SpeedPuzzling\Web\Services\MessagingSettingsForms;
use SpeedPuzzling\Web\Services\PostedSwitches;
use SpeedPuzzling\Web\Services\PushSettingsForm;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\SettingsAutosave;
use SpeedPuzzling\Web\Services\ShownNotificationKinds;
use SpeedPuzzling\Web\Value\NotificationKind;
use SpeedPuzzling\Web\Value\NotificationTopic;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Requirement\EnumRequirement;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Settings → Notifications → one topic (docs/features/notifications.md "Settings"): a card per kind with all its switches
 * together - the bell, the phone, e-mail - saved as they are flipped (settings_autosave_controller.js); without the script
 * the form posts and comes back with a flash. The phone's switches are there once a phone of the player receives
 * notifications.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class NotificationTopicSettingsController extends AbstractController
{
    public const string FORM = 'notification_topic';

    /** In the form while it has the phone's switches: without it their absence says nothing */
    public const string PHONE_SHOWN = 'phone_shown';

    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private GetPushTargets $getPushTargets,
        readonly private TranslatorInterface $translator,
        readonly private ShownNotificationKinds $shownNotificationKinds,
        readonly private MessagingSettingsForms $messagingSettingsForms,
        readonly private PushSettingsForm $pushSettingsForm,
        readonly private GetLockScreenSettings $getLockScreenSettings,
        readonly private MessageBusInterface $messageBus,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/nastaveni-upozorneni/{topic}',
            'en' => '/en/notification-settings/{topic}',
            'es' => '/es/ajustes-de-notificaciones/{topic}',
            'ja' => '/ja/通知設定/{topic}',
            'fr' => '/fr/parametres-notifications/{topic}',
            'de' => '/de/benachrichtigungseinstellungen/{topic}',
        ],
        name: 'notification_settings_topic',
        requirements: ['topic' => new EnumRequirement(NotificationTopic::class)],
        methods: ['GET', 'POST'],
    )]
    public function __invoke(Request $request, NotificationTopic $topic): Response
    {
        $player = $this->retrieveLoggedUserProfile->getProfile();

        if ($player === null) {
            return $this->redirectToRoute('homepage');
        }

        $kinds = $this->shownNotificationKinds->of($player, $topic);

        if ($kinds === []) {
            // The lock screen in a browser, or in an app without its cards
            throw $this->createNotFoundException();
        }

        $form = $this->messagingSettingsForms->create($player, NotificationKind::fieldsOf($kinds), self::FORM);
        $form->handleRequest($request);
        $autosave = SettingsAutosave::isAskedBy($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $this->messagingSettingsForms->save($player, $form, SettingsAutosave::changedNames($request));

            if ($request->request->has(self::PHONE_SHOWN)) {
                $this->pushSettingsForm->save($player->playerId, $request, NotificationKind::pushCategories($kinds));
            }

            $this->saveLockScreen($player->playerId, $request, $kinds);

            if ($autosave) {
                return SettingsAutosave::answer(true);
            }

            $this->addFlash('success', $this->translator->trans('settings.saved_flash'));

            return $this->redirectToRoute('notification_settings_topic', ['topic' => $topic->value], Response::HTTP_SEE_OTHER);
        }

        if ($autosave) {
            return SettingsAutosave::answer(false);
        }

        return $this->render('push/topic.html.twig', [
            'topic' => $topic,
            'kinds' => $kinds,
            'form' => $form,
            'push' => $this->getPushTargets->settingsOf($player->playerId),
            'phone_shown' => $this->getPushTargets->hasDevice($player->playerId),
            'lock_screen' => $topic === NotificationTopic::LockScreen ? $this->getLockScreenSettings->ofPlayer($player->playerId) : null,
        ]);
    }

    /**
     * @param list<NotificationKind> $kinds
     */
    private function saveLockScreen(string $playerId, Request $request, array $kinds): void
    {
        $shown = array_values(array_filter(array_map(static fn (NotificationKind $kind): null|string => $kind->lockScreen()?->value, $kinds)));

        if ($shown === []) {
            return;
        }

        $changed = PostedSwitches::changed($request, 'lock_screen', $shown, $this->getLockScreenSettings->ofPlayer($playerId)->all());

        if ($changed !== []) {
            $this->messageBus->dispatch(new EditLockScreenSettings($playerId, $changed));
        }
    }
}
