<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\SiteSearch;

use SpeedPuzzling\Web\Results\SiteSearch\SiteSearchResults;
use SpeedPuzzling\Web\Services\SearchQueryRecorder;
use SpeedPuzzling\Web\Services\SiteSearch;
use SpeedPuzzling\Web\Services\SiteSearchFavorites;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The site search's answer while typing (docs/features/site-search.md), an HTML fragment for site_search_controller.js:
 * the filter chips (every type's real total) and the groups for `q` - all of them, or with `type` (a group name; anything
 * else is the mixed view) only that one, up to SiteSearch::TYPE_LIMIT rows -, or - with nothing typed - the empty
 * state's favourite puzzlers (the web overlay asks for them on its first open, so no page pays for them). Depends on the viewer (blocklist, private profiles, favourites): never
 * stored by anybody.
 */
final class SiteSearchResultsController extends AbstractController
{
    public function __construct(
        readonly private SiteSearch $siteSearch,
        readonly private SiteSearchFavorites $favorites,
        readonly private SearchQueryRecorder $searchQueryRecorder,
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

        if ($query === '') {
            $response = $this->render('site_search/_suggestions.html.twig', ['favorites' => $this->favorites->forViewer()]);
        } else {
            $results = $this->siteSearch->search($query, $request->getLocale(), SiteSearchResults::type($request->query->get('type')));
            // The text typed (docs/features/search-query-log.md) - also the apps' native search screen, whose field asks here
            $this->searchQueryRecorder->siteSearch($results, (string) $request->query->get('type'));
            $response = $this->render('site_search/_answer.html.twig', ['results' => $results]);
        }

        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('X-Robots-Tag', 'noindex');

        return $response;
    }
}
