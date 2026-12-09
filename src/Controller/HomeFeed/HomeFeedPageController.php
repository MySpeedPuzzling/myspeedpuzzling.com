<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\HomeFeed;

use SpeedPuzzling\Web\Services\HomeFeed\HomeFeedFeature;
use SpeedPuzzling\Web\Services\HomeFeed\HomeFeedView;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\FeedChip;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\EventListener\AbstractSessionListener;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The next page of Home's feed (infinite scroll, "Show more", a chip switch): its cards as an HTML fragment, the next
 * cursor on the fragment's sentinel (docs/features/home-feed/phase-2-feed.md "Endpoints")
 */
final class HomeFeedPageController extends AbstractController
{
    public function __construct(
        readonly private HomeFeedFeature $homeFeedFeature,
        readonly private HomeFeedView $homeFeedView,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
    ) {
    }

    #[Route(path: '/{_locale}/hub/feed', name: 'hub_feed_page', methods: ['GET'])]
    public function __invoke(Request $request): Response
    {
        if ($this->homeFeedFeature->isVisible() === false) {
            throw $this->createNotFoundException();
        }

        $viewer = $this->retrieveLoggedUserProfile->getProfile();
        $page = $this->homeFeedView->nextPage($request, $viewer);

        $response = $this->render('home_feed/_page.html.twig', [
            'feed_page' => $page,
            'feed_chip' => FeedChip::fromQuery($request->query->get('chip')),
            'feed_seen' => $request->query->get('seen'),
            // A chip switch is page 1 again
            'feed_page_number' => $request->query->has('cursor') ? HomeFeedView::pageNumber($request) : 1,
        ]);
        $response->headers->set('X-Robots-Tag', 'noindex');
        $response->headers->set('Cache-Control', 'private, no-store');
        // Kept as set: the session listener would otherwise make it "private, must-revalidate"
        $response->headers->set(AbstractSessionListener::NO_AUTO_CACHE_CONTROL_HEADER, 'true');

        // A chip switch reads the list from its top: the pill then counts from this page's newest row
        if ($page->topCursor !== null) {
            $response->headers->set('X-Feed-Top', $page->topCursor->toString());
        }

        return $response;
    }
}
