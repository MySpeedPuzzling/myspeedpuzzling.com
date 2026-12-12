<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use SpeedPuzzling\Web\FormData\MessagingSettingsFormData;
use SpeedPuzzling\Web\FormType\MessagingSettingsFormType;
use SpeedPuzzling\Web\Message\EditPushSettings;
use SpeedPuzzling\Web\Services\MessagingSettingsForms;
use SpeedPuzzling\Web\Services\PuzzleQa\PuzzleQaFeature;
use SpeedPuzzling\Web\Query\GetPushTargets;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\PushCategory;
use SpeedPuzzling\Web\Value\PushInstallationCookie;
use SpeedPuzzling\Web\Services\ResultSocial\CommentsVisibility;
use SpeedPuzzling\Web\Services\ResultSocial\ReactionsVisibility;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Notification settings (docs/features/notifications.md "Settings", 2026-12-12): one page for the three ways we tell a
 * player something - "In the app" (the bell and its count: which kinds reach it), "On this phone" (push: the phone's
 * permission, the categories - docs/features/mobile-apps/push-notifications.md "What is pushed" - and the phones) and
 * "E-mail". Reached from the ⚙ on the notifications page and from Edit profile (in the apps also through the You page's
 * Edit profile tile - the You page's own list is the web account menu's, kept byte-identical, NativeAccountMenuParityTest,
 * so it gets no tile of its own). The route name stays from
 * the time it held only the push switches; its old addresses redirect here (PushNotificationSettingsRedirectController).
 *
 * Every switch saves as it is flipped (`settings_autosave_controller.js`, header `X-Settings-Autosave`: an answer of
 * JSON, no flash); without the script a form posts and comes back with a flash, as before.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class PushNotificationSettingsController extends AbstractController
{
    public const string CSRF_TOKEN_ID = 'push_settings';
    public const string IN_APP_FORM = 'notification_settings_in_app';
    public const string EMAIL_FORM = 'notification_settings_email';
    public const string AUTOSAVE_HEADER = 'X-Settings-Autosave';

    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private GetPushTargets $getPushTargets,
        readonly private MessageBusInterface $messageBus,
        readonly private TranslatorInterface $translator,
        readonly private ReactionsVisibility $reactionsVisibility,
        readonly private CommentsVisibility $commentsVisibility,
        readonly private PuzzleQaFeature $puzzleQaFeature,
        readonly private MessagingSettingsForms $messagingSettingsForms,
    ) {
    }

    /**
     * Every category, but those of a feature hidden from the player (docs/features/home-feed/phase-4-comments.md)
     *
     * @return list<PushCategory>
     */
    private function shownCategories(): array
    {
        // Applause / comments shown to the player (not opted out - docs/features/home-feed/phase-4-comments.md)
        $reactionsShown = $this->reactionsVisibility->forViewer();
        $commentsShown = $this->commentsVisibility->forViewer();
        // Questions about puzzles while puzzle Q&A is visible (docs/features/home-feed/phase-5-puzzle-qa.md)
        $puzzleQaVisible = $this->puzzleQaFeature->isVisible();

        return array_values(array_filter(
            PushCategory::cases(),
            static fn (PushCategory $category): bool => $category->shownFor($reactionsShown, $commentsShown, $puzzleQaVisible),
        ));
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

        $autosave = $request->headers->get(self::AUTOSAVE_HEADER) === '1';
        $inAppForm = $this->messagingSettingsForms->create($player, MessagingSettingsFormType::SECTION_IN_APP, self::IN_APP_FORM);
        $emailForm = $this->messagingSettingsForms->create($player, MessagingSettingsFormType::SECTION_EMAIL, self::EMAIL_FORM);

        if ($request->isMethod('POST')) {
            foreach ([$inAppForm, $emailForm] as $form) {
                $form->handleRequest($request);

                if ($form->isSubmitted() === false) {
                    continue;
                }

                if ($form->isValid() === false) {
                    if ($autosave) {
                        return $this->autosaveAnswer(false);
                    }

                    // 422 (render() with the submitted forms): Turbo shows the page again with the field errors
                    return $this->renderPage($request, $player->playerId, $inAppForm, $emailForm);
                }

                $this->messagingSettingsForms->save($player, $form);

                return $this->saved($autosave, $form === $inAppForm ? 'in_app' : 'email');
            }

            if ($this->isCsrfTokenValid(self::CSRF_TOKEN_ID, $request->request->getString('_token')) === false) {
                if ($autosave) {
                    return $this->autosaveAnswer(false);
                }

                $this->addFlash('danger', $this->translator->trans('native_app.push.settings.expired'));

                return $this->redirectToRoute('push_notification_settings', status: Response::HTTP_SEE_OTHER);
            }

            $chosen = $request->request->all('categories');
            // Saving keeps the stored value of every category the page did not show (D-push-keep): a hidden category
            // missing from the POST must never read as "switched off"
            $stored = $this->getPushTargets->settingsOf($player->playerId);
            $shown = $this->shownCategories();
            $categories = [];

            foreach (PushCategory::cases() as $category) {
                $categories[$category->value] = in_array($category, $shown, true)
                    ? ($chosen[$category->value] ?? null) === '1'
                    : $stored[$category->value];
            }

            $this->messageBus->dispatch(new EditPushSettings($player->playerId, $categories));

            return $this->saved($autosave, 'push');
        }

        return $this->renderPage($request, $player->playerId, $inAppForm, $emailForm);
    }

    /**
     * @param 'in_app'|'email'|'push' $section the form that was saved (no script: its own flash, back at its section)
     */
    private function saved(bool $autosave, string $section): Response
    {
        if ($autosave) {
            return $this->autosaveAnswer(true);
        }

        [$message, $anchor] = match ($section) {
            'in_app' => ['notification_settings.in_app.saved', 'in-app-notifications'],
            'email' => ['notification_settings.email.saved', 'email-notifications'],
            'push' => ['native_app.push.settings.saved', 'push-notifications'],
        };

        $this->addFlash('success', $this->translator->trans($message));

        return $this->redirectToRoute('push_notification_settings', ['_fragment' => $anchor], Response::HTTP_SEE_OTHER);
    }

    private function autosaveAnswer(bool $saved): JsonResponse
    {
        return new JsonResponse(['saved' => $saved], $saved ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY);
    }

    /**
     * @param FormInterface<MessagingSettingsFormData> $inAppForm
     * @param FormInterface<MessagingSettingsFormData> $emailForm
     */
    private function renderPage(Request $request, string $playerId, FormInterface $inAppForm, FormInterface $emailForm): Response
    {
        return $this->render('push/settings.html.twig', [
            'categories' => $this->shownCategories(),
            'settings' => $this->getPushTargets->settingsOf($playerId),
            'phones' => $this->getPushTargets->phonesOf($playerId),
            'this_installation' => PushInstallationCookie::read($request),
            'in_app_form' => $inAppForm,
            'email_form' => $emailForm,
        ]);
    }
}
