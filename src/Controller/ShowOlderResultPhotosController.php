<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use SpeedPuzzling\Web\Message\ShowOlderResultPhotosToOthers;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * "Show all N older photos to others" in Edit profile (docs/features/result-photos.md §1) - the one opt-in for the
 * photos uploaded before the "Show to others" switch existed.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class ShowOlderResultPhotosController extends AbstractController
{
    public const string CSRF_TOKEN_ID = 'show_older_result_photos';

    public function __construct(
        readonly private MessageBusInterface $messageBus,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private TranslatorInterface $translator,
    ) {
    }

    #[Route(
        path: '/{_locale}/result-photos/show-older',
        name: 'result_photos_show_older',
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

        $envelope = $this->messageBus->dispatch(new ShowOlderResultPhotosToOthers($player->playerId));
        $results = $envelope->last(HandledStamp::class)?->getResult();

        $this->addFlash('success', $this->translator->trans('edit_profile.result_photos.older_shown', [
            '%count%' => is_int($results) ? $results : 0,
        ]));

        return $this->redirectToRoute('settings_privacy', ['_fragment' => 'result-photos']);
    }
}
