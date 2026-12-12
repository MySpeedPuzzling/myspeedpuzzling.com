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
 * The site search as a page (docs/features/site-search.md): where the header's search link leads without JavaScript
 * (the web overlay opens instead with it), shareable with ?q=. The results are rendered here, so it works without
 * JavaScript too. Not indexed.
 */
final class SiteSearchController extends AbstractController
{
    public function __construct(
        readonly private SiteSearch $siteSearch,
        readonly private SiteSearchFavorites $favorites,
        readonly private SearchQueryRecorder $searchQueryRecorder,
    ) {
    }

    #[Route(
        path: '/{_locale}/search',
        name: 'site_search',
        requirements: ['_locale' => 'en|cs|de|es|fr|ja'],
        methods: ['GET'],
    )]
    public function __invoke(Request $request): Response
    {
        $query = SiteSearch::normalize((string) $request->query->get('q', ''));

        $results = $query !== '' ? $this->siteSearch->search($query, $request->getLocale(), SiteSearchResults::type($request->query->get('type'))) : null;

        if ($results !== null) {
            $this->searchQueryRecorder->siteSearch($results, (string) $request->query->get('type'));
        }

        $response = $this->render('site_search/page.html.twig', [
            'query' => $query,
            'results' => $results,
            'favorites' => $this->favorites->forViewer(),
        ]);
        $response->headers->set('X-Robots-Tag', 'noindex');

        return $response;
    }
}
