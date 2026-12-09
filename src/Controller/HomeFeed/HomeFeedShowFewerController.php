<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\HomeFeed;

use SpeedPuzzling\Web\Message\ChangeFeedSetting;
use SpeedPuzzling\Web\Services\HomeFeed\FeedSettingsProvider;
use SpeedPuzzling\Web\Services\HomeFeed\HomeFeedActionResponder;
use SpeedPuzzling\Web\Services\HomeFeed\HomeFeedFeature;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\FeedCardKind;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * "Show fewer like this" (D7): moves one visible Customize setting one step - Finishes from one step narrower, or the
 * card's kind off - and answers with the card gone and a toast saying what changed, with Undo and "Customize feed".
 * Nothing changes that Customize does not show.
 */
final class HomeFeedShowFewerController extends AbstractController
{
    public const array STEPS = ['finishes_from', 'records', 'milestones', 'wishlist', 'events'];

    public function __construct(
        readonly private HomeFeedFeature $homeFeedFeature,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private FeedSettingsProvider $settingsProvider,
        readonly private MessageBusInterface $messageBus,
        readonly private HomeFeedActionResponder $responder,
    ) {
    }

    #[Route(path: '/{_locale}/hub/feed/fewer', name: 'hub_feed_show_fewer', methods: ['POST'])]
    #[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
    public function __invoke(Request $request): Response
    {
        $viewer = $this->retrieveLoggedUserProfile->getProfile();

        if ($viewer === null || $this->homeFeedFeature->isVisible() === false) {
            throw $this->createNotFoundException();
        }

        $step = $request->request->getString('step');

        if (
            $this->isCsrfTokenValid(HomeFeedSettingsChangeController::CSRF_TOKEN_ID, $request->request->getString('_token')) === false
            || in_array($step, self::STEPS, true) === false
        ) {
            return $this->redirectToRoute('hub', status: Response::HTTP_SEE_OTHER);
        }

        $preferences = $this->settingsProvider->forViewer($viewer);

        if ($step === 'finishes_from') {
            $previous = $preferences->finishesFrom;
            $next = $previous->stepDown($viewer->country !== null);
            $setting = ChangeFeedSetting::FINISHES_FROM;
            $value = $next->value;
            $undo = $previous->value;
            $toast = 'home_feed.toast.fewer.' . $next->value;
        } else {
            $kind = FeedCardKind::from($step);
            $setting = 'kind:' . $kind->value;
            $value = 'off';
            $undo = $preferences->isOn($kind) ? 'on' : 'off';
            $toast = 'home_feed.toast.fewer.' . $kind->value;
        }

        $this->messageBus->dispatch(new ChangeFeedSetting($viewer->playerId, $setting, $value));

        return $this->responder->respond($request, [
            'remove' => HomeFeedActionResponder::cardId($request),
            'toast' => $toast,
            'undo' => ['setting' => $setting, 'value' => $undo],
        ]);
    }
}
