<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\OnlineVenue;

use SpeedPuzzling\Web\Services\PreferredLocale;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\EventListener\AbstractSessionListener;
use Symfony\Component\Routing\Attribute\Route;

/**
 * An organisation's lasting venue address (docs/features/online-competitions/venue.md §3): `/play/{slug}` without a
 * language, so the organiser's language never becomes the visitor's - a 302 to the venue page in the signed-in player's
 * language, else the browser's, else English (PreferredLocale), like the join link. Reads nothing: an unknown address
 * gets the friendly page it lands on.
 */
final class OnlineVenueLinkController extends AbstractController
{
    // 3-20 letters, digits and dashes (OnlineVenue::isValidSlug() decides the exact shape)
    public const string SLUG_REQUIREMENT = '[A-Za-z0-9-]{3,20}';

    public function __construct(
        private readonly PreferredLocale $preferredLocale,
    ) {
    }

    #[Route(path: '/play/{slug}', name: 'online_venue_link', requirements: ['slug' => self::SLUG_REQUIREMENT], methods: ['GET'])]
    public function __invoke(Request $request, string $slug): RedirectResponse
    {
        $response = $this->redirectToRoute('online_venue_page', ['slug' => $slug, '_locale' => $this->preferredLocale->of($request)]);
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('X-Robots-Tag', 'noindex');
        $response->headers->set(AbstractSessionListener::NO_AUTO_CACHE_CONTROL_HEADER, 'true');

        return $response;
    }
}
