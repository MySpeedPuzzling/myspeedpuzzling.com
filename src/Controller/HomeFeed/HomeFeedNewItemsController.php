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
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\EventListener\AbstractSessionListener;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The cards the "↑ N new" pill promised, put on top of the list when tapped - the same reading as the count (D-cache),
 * the new top cursor in the `X-Feed-Top` header
 */
final class HomeFeedNewItemsController extends AbstractController
{
    public function __construct(
        readonly private HomeFeedFeature $homeFeedFeature,
        readonly private HomeFeedReader $reader,
        readonly private FeedSettingsProvider $settingsProvider,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
    ) {
    }

    #[Route(path: '/{_locale}/hub/feed/new', name: 'hub_feed_new_items', methods: ['GET'])]
    public function __invoke(Request $request): Response
    {
        if ($this->homeFeedFeature->isVisible() === false) {
            throw $this->createNotFoundException();
        }

        $after = FeedCursor::tryFromString($request->query->get('after'));

        if ($after === null) {
            return new Response('', Response::HTTP_NO_CONTENT);
        }

        $viewer = $this->retrieveLoggedUserProfile->getProfile();
        $chip = FeedChip::fromQuery($request->query->get('chip'));
        $page = $this->reader->newerPage($viewer, $chip, $after, $this->settingsProvider->forViewer($viewer));

        $response = $this->render('home_feed/_cards.html.twig', ['cards' => $page->cards, 'feed_chip' => $chip]);
        $response->headers->set('Cache-Control', 'private, no-store');
        // Kept as set: the session listener would otherwise make it "private, must-revalidate"
        $response->headers->set(AbstractSessionListener::NO_AUTO_CACHE_CONTROL_HEADER, 'true');
        $response->headers->set('X-Robots-Tag', 'noindex');

        if ($page->topCursor !== null) {
            $response->headers->set('X-Feed-Top', $page->topCursor->toString());
        }

        // Cards on screen a merged card replaces (a followed player's session that grew): the controller removes them
        if ($page->replaces !== []) {
            $response->headers->set('X-Feed-Replaces', implode(' ', $page->replaces));
        }

        return $response;
    }
}
