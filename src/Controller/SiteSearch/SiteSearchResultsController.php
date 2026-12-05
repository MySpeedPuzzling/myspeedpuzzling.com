<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\SiteSearch;

use SpeedPuzzling\Web\Services\SiteSearch;
use SpeedPuzzling\Web\Services\SiteSearchFavorites;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The site search's answer while typing (docs/features/site-search.md), an HTML fragment for site_search_controller.js:
 * the groups for `q`, or - with nothing typed - the empty state's favourite puzzlers (the web overlay asks for them on
 * its first open, so no page pays for them). Depends on the viewer (blocklist, private profiles, favourites): never
 * stored by anybody.
 */
final class SiteSearchResultsController extends AbstractController
{
    public function __construct(
        readonly private SiteSearch $siteSearch,
        readonly private SiteSearchFavorites $favorites,
    ) {
    }

    #[Route(
        path: '/{_locale}/search/results',
        name: 'site_search_results',
        requirements: ['_locale' => 'en|cs|de|es|fr|ja'],
        methods: ['GET'],
    )]
    public function __invoke(Request $request): Response
    {
        $query = SiteSearch::normalize((string) $request->query->get('q', ''));

        $response = $query === ''
            ? $this->render('site_search/_suggestions.html.twig', ['favorites' => $this->favorites->forViewer()])
            : $this->render('site_search/_results.html.twig', ['results' => $this->siteSearch->search($query, $request->getLocale())]);

        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('X-Robots-Tag', 'noindex');

        return $response;
    }
}
