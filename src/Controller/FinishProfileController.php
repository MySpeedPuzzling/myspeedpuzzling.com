<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use SpeedPuzzling\Web\Controller\Native\NativeHistoricalLocationController;
use SpeedPuzzling\Web\Exceptions\PlayerAvatarUnreadable;
use SpeedPuzzling\Web\FormData\EditProfileFormData;
use SpeedPuzzling\Web\FormType\EditProfileFormType;
use SpeedPuzzling\Web\Message\EditProfile;
use SpeedPuzzling\Web\Services\PlatformDetector;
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
 * The newcomer's short way to a profile (docs/features/getting-started-guide.md): the same
 * form and the same message as "Edit profile", on a page that shows name, photo and
 * country instead of every setting the account has.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class FinishProfileController extends AbstractController
{
    public function __construct(
        readonly private MessageBusInterface $messageBus,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private TranslatorInterface $translator,
        readonly private PlatformDetector $platformDetector,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/dokoncit-profil',
            'en' => '/en/finish-profile',
            'es' => '/es/completar-perfil',
            'ja' => '/ja/プロフィール完成',
            'fr' => '/fr/completer-profil',
            'de' => '/de/profil-vervollstaendigen',
        ],
        name: 'finish_profile',
    )]
    public function __invoke(Request $request): Response
    {
        $player = $this->retrieveLoggedUserProfile->getProfile();

        if ($player === null) {
            return $this->redirectToRoute('my_profile');
        }

        // The apps go back to where the form was opened: Home would be laid over it, and Back would show the form. After signing up
        // that is the page with the choices, so there Home comes as on the website, in place of the form
        $goesBack = $this->platformDetector->isNativeApp() && $request->query->getString('from') !== 'welcome';

        // No year of birth here: we do not ask for age at sign-up (privacy policy, section 20) - it lives in Edit profile only
        $form = $this->createForm(EditProfileFormType::class, EditProfileFormData::fromPlayerProfile($player), [
            'birth_year' => false,
        ]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            try {
                $this->messageBus->dispatch(
                    EditProfile::fromFormData($player->playerId, $form->getData()),
                );

                $this->addFlash('success', $this->translator->trans('flashes.profile_saved'));

                return $goesBack ? $this->redirect(NativeHistoricalLocationController::RECEDE) : $this->redirectToRoute('hub');
            } catch (PlayerAvatarUnreadable) {
                // Nothing is saved; what was typed stays in the form
                $form->get('avatar')->addError(new FormError($this->translator->trans('settings.photo.error_unreadable')));
            }
        }

        return $this->render('onboarding/finish_profile.html.twig', [
            'player' => $player,
            'form' => $form,
            'goes_back' => $goesBack,
        ]);
    }
}
