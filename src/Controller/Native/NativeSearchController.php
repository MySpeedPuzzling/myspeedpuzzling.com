<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Native;

use SpeedPuzzling\Web\Attribute\OnlyInNativeApp;
use SpeedPuzzling\Web\Results\SiteSearch\SiteSearchResults;
use SpeedPuzzling\Web\Services\SearchQueryRecorder;
use SpeedPuzzling\Web\Services\SiteSearch;
use SpeedPuzzling\Web\Services\SiteSearchFavorites;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The web part of the apps' native search screen (docs/features/site-search.md, bridge component `search`): the top
 * bar's Search links here in shells advertising `search`, and the path configuration opens this URL in the shell's
 * own search screen (iOS `view_controller: search`, Android `hotwire://fragment/search`) - a native field and scan
 * button above, this page below. Its own URL, like the menu sheet's, so older builds never meet it (404 for them and the
 * web). `?q=` starts with a text (the field shows it).
 */
#[OnlyInNativeApp(bridgeComponent: 'search')]
final class NativeSearchController extends AbstractController
{
    public function __construct(
        readonly private SiteSearch $siteSearch,
        readonly private SiteSearchFavorites $favorites,
        readonly private SearchQueryRecorder $searchQueryRecorder,
    ) {
    }

    #[Route(
        path: '/native/{_locale}/search',
        name: 'native_search',
        requirements: ['_locale' => 'en|cs|de|es|fr|ja'],
        methods: ['GET'],
    )]
    public function __invoke(Request $request): Response
    {
        $query = SiteSearch::normalize((string) $request->query->get('q', ''));
        // `?type=` also without a text: the Community page opens the screen on Players (its "Search puzzlers" row)
        $type = SiteSearchResults::type($request->query->get('type'));

        $results = $query !== '' ? $this->siteSearch->search($query, $request->getLocale(), $type) : null;

        if ($results !== null) {
            $this->searchQueryRecorder->siteSearch($results, (string) $request->query->get('type'));
        }

        $response = $this->render('site_search/native.html.twig', [
            'query' => $query,
            'type' => $type,
            'results' => $results,
            'favorites' => $this->favorites->forViewer(),
        ]);
        $response->headers->set('X-Robots-Tag', 'noindex');

        return $response;
    }
}
