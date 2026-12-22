<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\OnlineVenue;

use SpeedPuzzling\Web\Repository\OnlineCheckInRequestRepository;
use SpeedPuzzling\Web\Repository\OnlineVenueRepository;
use SpeedPuzzling\Web\Services\OnlineVenue\OnlineVenueCookie;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\EventListener\AbstractSessionListener;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The waiting page's question "answered yet?" (docs/features/online-competitions/venue.md §3) - asked on the venue's
 * Mercure signal and every few seconds behind it. Answers `{"status": "pending"}`, `{"status": "answered"}` or
 * `{"status": "none"}` for the check-in this browser's secret cookie names (only one of this venue) - never a name,
 * never why: the page reloads and learns the rest. One statement.
 */
final class OnlineVenueStatusController extends AbstractController
{
    public function __construct(
        private readonly OnlineVenueRepository $venueRepository,
        private readonly OnlineCheckInRequestRepository $requestRepository,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/hrat/{slug}/stav',
            'en' => '/en/play/{slug}/status',
            'es' => '/es/play/{slug}/status',
            'ja' => '/ja/play/{slug}/status',
            'fr' => '/fr/play/{slug}/status',
            'de' => '/de/play/{slug}/status',
        ],
        name: 'online_venue_status',
        requirements: ['slug' => OnlineVenueLinkController::SLUG_REQUIREMENT],
        methods: ['GET'],
    )]
    public function __invoke(Request $request, string $slug): JsonResponse
    {
        $waitToken = OnlineVenueCookie::readWait($request);
        $checkIn = $waitToken !== null ? $this->requestRepository->findByWaitToken($waitToken) : null;
        $venue = $checkIn !== null ? $this->venueRepository->findBySlug($slug) : null;

        $status = match (true) {
            $checkIn === null, $venue === null, $checkIn->venue->id->equals($venue->id) === false => 'none',
            // A guest's request at a door that takes accounts only since: no host can say yes any more - the page
            // loads again and says so (OnlineVenueController withdraws it there)
            $checkIn->isPending() && $checkIn->player === null && $venue->doorOf($checkIn->competition)->takesGuests() === false => 'answered',
            $checkIn->isPending() => 'pending',
            default => 'answered',
        };

        $response = new JsonResponse(['status' => $status]);
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('X-Robots-Tag', 'noindex');
        $response->headers->set(AbstractSessionListener::NO_AUTO_CACHE_CONTROL_HEADER, 'true');

        return $response;
    }
}
