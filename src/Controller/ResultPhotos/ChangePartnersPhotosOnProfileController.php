<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\ResultPhotos;

use SpeedPuzzling\Web\Message\ChangePartnersPhotosOnProfile;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\SettingsAutosave;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * "Show my partners' photos on my profile" on Settings → Privacy (docs/features/result-photos.md "Hide from my profile"): a
 * plain form with a hidden 0 first, so an unticked switch says "off". The switch saves itself (settings_autosave).
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class ChangePartnersPhotosOnProfileController extends AbstractController
{
    public const string CSRF_TOKEN_ID = 'partners_photos_on_profile';

    public function __construct(
        readonly private MessageBusInterface $messageBus,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private TranslatorInterface $translator,
    ) {
    }

    #[Route(
        path: '/{_locale}/photos-on-my-profile/partners',
        name: 'profile_partners_photos',
        requirements: ['_locale' => 'en|cs|es|ja|fr|de'],
        methods: ['POST'],
    )]
    public function __invoke(Request $request): Response
    {
        $player = $this->retrieveLoggedUserProfile->getProfile();

        if ($player === null) {
            return $this->redirectToRoute('my_profile');
        }

        if ($this->isCsrfTokenValid(self::CSRF_TOKEN_ID, $request->request->getString('_token')) === false) {
            throw $this->createAccessDeniedException();
        }

        $this->messageBus->dispatch(new ChangePartnersPhotosOnProfile(
            playerId: $player->playerId,
            show: $request->request->getString('show_partners_photos') === '1',
        ));

        if (SettingsAutosave::isAskedBy($request)) {
            return SettingsAutosave::answer(true);
        }

        $this->addFlash('success', $this->translator->trans('settings.saved_flash'));

        return $this->redirectToRoute('settings_privacy', ['_fragment' => 'partners-photos'], Response::HTTP_SEE_OTHER);
    }
}
