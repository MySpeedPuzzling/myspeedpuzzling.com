<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use SpeedPuzzling\Web\Message\ChangeResultPhotosDefault;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\SettingsAutosave;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;
use Symfony\UX\Turbo\TurboBundle;

/**
 * "Show new photos to others" on Settings → Privacy (docs/features/result-photos.md §1, docs/features/settings.md): a
 * plain form with a hidden 0 first, so an unticked switch says "off". The switch saves itself (settings_autosave); a
 * Turbo submit - a page opened before the settings moved - gets a toast, no script the redirect and a flash.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class ResultPhotosDefaultController extends AbstractController
{
    public const string CSRF_TOKEN_ID = 'result_photos_default';

    public function __construct(
        readonly private MessageBusInterface $messageBus,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private TranslatorInterface $translator,
    ) {
    }

    #[Route(
        path: '/{_locale}/result-photos/default',
        name: 'result_photos_default',
        requirements: ['_locale' => 'en|cs|es|ja|fr|de'],
        methods: ['POST'],
    )]
    public function __invoke(Request $request): Response
    {
        $player = $this->retrieveLoggedUserProfile->getProfile();

        if ($player === null) {
            return $this->redirectToRoute('my_profile');
        }

        if (!$this->isCsrfTokenValid(self::CSRF_TOKEN_ID, $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException();
        }

        $this->messageBus->dispatch(new ChangeResultPhotosDefault(
            playerId: $player->playerId,
            showNewPhotos: $request->request->getString('show_new_photos') === '1',
        ));

        if (SettingsAutosave::isAskedBy($request)) {
            return SettingsAutosave::answer(true);
        }

        $saved = $this->translator->trans('flashes.profile_saved');

        if ($request->getPreferredFormat() === TurboBundle::STREAM_FORMAT) {
            $request->setRequestFormat(TurboBundle::STREAM_FORMAT);

            return new Response(
                $this->renderView('_toast_stream.html.twig', ['message' => $saved]),
                headers: ['Content-Type' => TurboBundle::STREAM_MEDIA_TYPE],
            );
        }

        $this->addFlash('success', $saved);

        return $this->redirectToRoute('settings_privacy', ['_fragment' => 'result-photos'], Response::HTTP_SEE_OTHER);
    }
}
