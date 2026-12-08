<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use SpeedPuzzling\Web\Query\GetCommunityScopeStats;
use SpeedPuzzling\Web\Services\ViewerCountry;
use SpeedPuzzling\Web\Value\CommunityScope;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The apps' scope sheet of the Community page (docs/features/home-feed/phase-1-community.md "Per platform"): World and
 * the viewer's country first, then the countries with the most puzzlers, then every country A-Z. The path
 * configuration opens it as a native modal (NativePathConfiguration::SCOPE_SHEET_ROUTES: half height on iOS); a tap
 * closes it and opens the scope on the screen below. A plain list page - one statement - so it also works in a
 * browser; not for search engines.
 *
 * `?from=` is the scope of the screen below: from a pushed country screen another country replaces it, World pops back.
 */
final class PlayersScopeController extends AbstractController
{
    // The countries with the most puzzlers listed before the A-Z list
    public const int TOP_COUNTRIES = 10;

    public function __construct(
        readonly private GetCommunityScopeStats $getCommunityScopeStats,
        readonly private ViewerCountry $viewerCountry,
    ) {
    }

    #[Route(
        path: '/native/{_locale}/community/scope',
        name: 'players_scope',
        requirements: ['_locale' => 'en|cs|de|es|fr|ja'],
        methods: ['GET'],
    )]
    public function __invoke(Request $request): Response
    {
        $countries = $this->getCommunityScopeStats->countries();
        $locale = $request->getLocale();
        $alphabetical = $countries;
        $collator = \Collator::create($locale);
        usort(
            $alphabetical,
            static fn ($a, $b): int => $collator === null
                ? strcmp((string) $a->country()?->localizedName($locale), (string) $b->country()?->localizedName($locale))
                : (int) $collator->compare((string) $a->country()?->localizedName($locale), (string) $b->country()?->localizedName($locale)),
        );

        $response = $this->render('players/scope.html.twig', [
            'from' => CommunityScope::fromQuery($request->query->get('from')),
            'home_country' => $this->viewerCountry->fromProfile(),
            'top_countries' => array_slice($countries, 0, self::TOP_COUNTRIES),
            'all_countries' => $alphabetical,
        ]);
        $response->headers->set('X-Robots-Tag', 'noindex');

        return $response;
    }
}
