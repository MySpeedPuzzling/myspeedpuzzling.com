<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\HomeFeed;

use SpeedPuzzling\Web\Services\HomeFeed\FeedSettingsProvider;
use SpeedPuzzling\Web\Services\HomeFeed\HomeFeedFeature;
use SpeedPuzzling\Web\Services\HomeFeed\HomeFeedReader;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\FeedChip;
use SpeedPuzzling\Web\Value\FeedCursor;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\EventListener\AbstractSessionListener;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * "↑ N new": how many rows came after the top of the list the viewer has - polled every 60 s while somebody looks.
 * Live, never cached (D-cache); one statement, counting at most 100 rows of the last 24 hours.
 */
final class HomeFeedNewCountController extends AbstractController
{
    public function __construct(
        readonly private HomeFeedFeature $homeFeedFeature,
        readonly private HomeFeedReader $reader,
        readonly private FeedSettingsProvider $settingsProvider,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private TranslatorInterface $translator,
    ) {
    }

    #[Route(path: '/{_locale}/hub/feed/new-count', name: 'hub_feed_new_count', methods: ['GET'])]
    public function __invoke(Request $request): JsonResponse
    {
        if ($this->homeFeedFeature->isVisible() === false) {
            throw $this->createNotFoundException();
        }

        $after = FeedCursor::tryFromString($request->query->get('after'));
        $count = 0;

        if ($after !== null) {
            $viewer = $this->retrieveLoggedUserProfile->getProfile();
            $count = $this->reader->newerCount($viewer, FeedChip::fromQuery($request->query->get('chip')), $after, $this->settingsProvider->forViewer($viewer));
        }

        // The pill's words come with the number: the plural forms are the catalogue's (cs has three)
        $label = '';

        if ($count >= HomeFeedReader::NEW_COUNT_CAP) {
            // Counted up to the cap: "99+" in the catalogue's own plural form for 99
            $label = str_replace('99', '99+', $this->translator->trans('home_feed.new_pill', ['%count%' => 99]));
        } elseif ($count > 0) {
            $label = $this->translator->trans('home_feed.new_pill', ['%count%' => $count]);
        }

        $response = new JsonResponse(['count' => $count, 'label' => $label]);
        $response->headers->set('Cache-Control', 'private, no-store');
        // Kept as set: the session listener would otherwise make it "private, must-revalidate"
        $response->headers->set(AbstractSessionListener::NO_AUTO_CACHE_CONTROL_HEADER, 'true');
        $response->headers->set('X-Robots-Tag', 'noindex');

        return $response;
    }
}
