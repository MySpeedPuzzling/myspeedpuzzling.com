<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use SpeedPuzzling\Web\Exceptions\PlayerAvatarUnreadable;
use SpeedPuzzling\Web\FormData\EditProfileFormData;
use SpeedPuzzling\Web\FormType\EditProfileFormType;
use SpeedPuzzling\Web\Message\EditProfile;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Settings → Edit profile (docs/features/settings.md): who the player is - the typed fields, saved with one Save button.
 * Everything else that lived on this page until 2026-12-17 has its own settings page; the addresses people and older
 * pages still use are taken care of here and by settings_page_controller.js (#danger-zone, #result-photos, ...).
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class EditProfileController extends AbstractController
{
    /**
     * Forms this page had before: a page opened before the change still posts them here (the apps keep a page for the
     * whole session). Never saved - "Hide my ..." meant the opposite of today's switches - the player lands where the
     * setting is now.
     */
    private const array MOVED_FORMS = [
        'features_options_form' => 'settings_features',
        'messaging_settings_form' => 'settings_privacy',
        'player_visibility_form' => 'settings_privacy',
        'player_code_form' => 'edit_profile',
    ];

    public function __construct(
        readonly private MessageBusInterface $messageBus,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private TranslatorInterface $translator,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/upravit-profil',
            'en' => '/en/edit-profile',
            'es' => '/es/editar-perfil',
            'ja' => '/ja/プロフィール編集',
            'fr' => '/fr/modifier-profil',
            'de' => '/de/profil-bearbeiten',
        ],
        name: 'edit_profile',
    )]
    public function __invoke(Request $request): Response
    {
        $player = $this->retrieveLoggedUserProfile->getProfile();

        if ($player === null) {
            return $this->redirectToRoute('my_profile');
        }

        // A provider being connected while the page moved: its answer still comes here
        if ($request->query->has('social_link_result')) {
            return $this->redirectToRoute('settings_security', $request->query->all());
        }

        foreach (self::MOVED_FORMS as $form => $route) {
            if ($request->request->has($form)) {
                $this->addFlash('warning', $this->translator->trans('settings.moved_flash'));

                return $this->redirectToRoute($route, status: Response::HTTP_SEE_OTHER);
            }
        }

        $form = $this->createForm(EditProfileFormType::class, EditProfileFormData::fromPlayerProfile($player));
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            try {
                $this->messageBus->dispatch(
                    EditProfile::fromFormData($player->playerId, $form->getData()),
                );

                $this->addFlash('success', $this->translator->trans('flashes.profile_saved'));

                return $this->redirectToRoute('edit_profile', status: Response::HTTP_SEE_OTHER);
            } catch (PlayerAvatarUnreadable) {
                // Nothing is saved; what was typed stays in the form
                $form->get('avatar')->addError(new FormError($this->translator->trans('settings.photo.error_unreadable')));
            }
        }

        return $this->render('settings/edit_profile.html.twig', [
            'player' => $player,
            'form' => $form,
        ]);
    }
}
