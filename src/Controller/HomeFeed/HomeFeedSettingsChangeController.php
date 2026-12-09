<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\HomeFeed;

use SpeedPuzzling\Web\Exceptions\InvalidFeedSetting;
use SpeedPuzzling\Web\Message\ChangeFeedSetting;
use SpeedPuzzling\Web\Services\HomeFeed\HomeFeedFeature;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\Exception\HandlerFailedException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Saves one Customize feed switch or selector (autosave, D-design 3), "Show fewer like this"'s Undo and "Stop showing
 * these"'s Undo: 204 for a script, 303 back to where it came from without one, 422 for a value that is no choice
 */
final class HomeFeedSettingsChangeController extends AbstractController
{
    public const string CSRF_TOKEN_ID = 'home_feed';

    public function __construct(
        readonly private HomeFeedFeature $homeFeedFeature,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private MessageBusInterface $messageBus,
    ) {
    }

    #[Route(path: '/{_locale}/hub/feed/settings/change', name: 'hub_feed_settings_change', methods: ['POST'])]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(Request $request): Response
    {
        $viewer = $this->retrieveLoggedUserProfile->getProfile();

        if ($viewer === null || $this->homeFeedFeature->isVisible() === false) {
            throw $this->createNotFoundException();
        }

        if ($this->isCsrfTokenValid(self::CSRF_TOKEN_ID, $request->request->getString('_token')) === false) {
            return new Response('', Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $setting = $request->request->getString('setting');
        $value = $setting === ChangeFeedSetting::PIECES
            ? array_values(array_filter($request->request->all('value'), 'is_string'))
            : $request->request->getString('value');

        try {
            $this->messageBus->dispatch(new ChangeFeedSetting($viewer->playerId, $setting, $value));
        } catch (HandlerFailedException $exception) {
            if ($exception->getPrevious() instanceof InvalidFeedSetting) {
                return new Response('', Response::HTTP_UNPROCESSABLE_ENTITY);
            }

            throw $exception;
        }

        if ($request->request->getBoolean('script')) {
            return new Response('', Response::HTTP_NO_CONTENT);
        }

        return $this->redirectToRoute($request->request->getString('back') === 'settings' ? 'hub_feed_settings' : 'hub', status: Response::HTTP_SEE_OTHER);
    }
}
