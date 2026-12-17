<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\OnlineVenue;

use SpeedPuzzling\Web\Query\GetVenueLatestResults;
use SpeedPuzzling\Web\Repository\OnlineVenueRepository;
use SpeedPuzzling\Web\Services\PreferredLocale;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Translation\LocaleSwitcher;

/**
 * One lasting link to an organisation's latest online results, for their website (docs/features/online-competitions/
 * venue.md §8): `/play/{slug}/results` → a 302 to the round results page of the latest round of the organisation's
 * public online events that shows official results (GetVenueLatestResults), in the visitor's language. Works whether
 * the venue is open or closed. None yet: a small page saying so (and linking the organisation while it is public); an
 * unknown address: the venue's 404. Not cached: the next published round changes where it leads.
 */
final class OnlineVenueResultsController extends AbstractController
{
    public function __construct(
        private readonly OnlineVenueRepository $venueRepository,
        private readonly GetVenueLatestResults $getVenueLatestResults,
        private readonly PreferredLocale $preferredLocale,
        private readonly LocaleSwitcher $localeSwitcher,
    ) {
    }

    #[Route(path: '/play/{slug}/results', name: 'online_venue_results', requirements: ['slug' => OnlineVenueLinkController::SLUG_REQUIREMENT], methods: ['GET'])]
    public function __invoke(Request $request, string $slug): Response
    {
        $locale = $this->preferredLocale->of($request);
        // The address has no language: the page speaks the visitor's (the switcher resets between requests)
        $request->setLocale($locale);
        $this->localeSwitcher->setLocale($locale);
        $venue = $this->venueRepository->findBySlug($slug);

        if ($venue === null) {
            return self::uncached($this->render('online_venue/not_found.html.twig', [], new Response(status: Response::HTTP_NOT_FOUND)));
        }

        $latest = $this->getVenueLatestResults->ofOrganization($venue->organization->id->toString());

        if ($latest === null) {
            return self::uncached($this->render('online_venue/no_results.html.twig', [
                'venue' => $venue,
                'organization_public' => $venue->organization->isPubliclyVisible(),
            ]));
        }

        $url = $latest['seriesSlug'] !== null
            ? $this->generateUrl('edition_round_results', ['seriesSlug' => $latest['seriesSlug'], 'editionSlug' => $latest['competitionSlug'], 'roundSlug' => $latest['roundSlug'], '_locale' => $locale])
            : $this->generateUrl('event_round_results', ['slug' => $latest['competitionSlug'], 'roundSlug' => $latest['roundSlug'], '_locale' => $locale]);

        return self::uncached($this->redirect($url));
    }

    private static function uncached(Response $response): Response
    {
        $response->headers->set('Cache-Control', 'no-cache, private');

        return $response;
    }
}
