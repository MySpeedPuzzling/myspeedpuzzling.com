<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\HomeFeed;

use SpeedPuzzling\Web\Query\GetFeedHiddenPlayers;
use SpeedPuzzling\Web\Services\HomeFeed\FeedSettingsProvider;
use SpeedPuzzling\Web\Services\HomeFeed\HomeFeedFeature;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\FeedCardKind;
use SpeedPuzzling\Web\Value\FeedPieceBucket;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\EventListener\AbstractSessionListener;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Customize feed (docs/features/home-feed/phase-2-feed.md "Chips and settings"): a native modal in the apps (path
 * configuration, the large detent), the site modal on the web (`modal-frame`), a plain page without JavaScript. Every
 * switch saves on change (HomeFeedSettingsChangeController), so closing never loses anything.
 */
final class HomeFeedSettingsController extends AbstractController
{
    public function __construct(
        readonly private HomeFeedFeature $homeFeedFeature,
        readonly private FeedSettingsProvider $settingsProvider,
        readonly private GetFeedHiddenPlayers $getFeedHiddenPlayers,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
    ) {
    }

    #[Route(path: '/{_locale}/hub/feed/settings', name: 'hub_feed_settings', methods: ['GET'])]
    public function __invoke(Request $request): Response
    {
        $viewer = $this->retrieveLoggedUserProfile->getProfile();

        // While dark: a 404 for everybody but an admin, never a sign-in redirect that would hint the page exists
        if ($this->homeFeedFeature->isVisible() === false) {
            throw $this->createNotFoundException();
        }

        if ($viewer === null) {
            return $this->redirectToRoute('login');
        }

        $preferences = $this->settingsProvider->forViewer($viewer);
        $inModal = $request->headers->get('Turbo-Frame') === 'modal-frame';

        $response = $this->render($inModal ? 'home_feed/settings_modal.html.twig' : 'home_feed/settings.html.twig', [
            'preferences' => $preferences,
            'hidden_players' => $this->getFeedHiddenPlayers->of($viewer->playerId, $preferences->hiddenPlayerIds),
            'has_country' => $viewer->country !== null,
            'kind_states' => array_combine(
                array_map(static fn (FeedCardKind $kind): string => $kind->value, FeedCardKind::cases()),
                array_map($preferences->isOn(...), FeedCardKind::cases()),
            ),
            'piece_values' => array_map(static fn (FeedPieceBucket $bucket): string => $bucket->value, $preferences->pieceBuckets ?? []),
        ]);
        $response->headers->set('Cache-Control', 'private, no-store');
        // Kept as set: the session listener would otherwise make it "private, must-revalidate"
        $response->headers->set(AbstractSessionListener::NO_AUTO_CACHE_CONTROL_HEADER, 'true');

        return $response;
    }
}
