<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller;

use SpeedPuzzling\Web\Services\CatalogueNumbersProvider;
use SpeedPuzzling\Web\Services\CatalogueStatsProvider;
use SpeedPuzzling\Web\Services\CommunityShowcase;
use SpeedPuzzling\Web\Services\HomepageStatistics;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

/**
 * The marketing homepage (docs/features/homepage.md): the drifting wall of puzzle covers and the one message for every
 * puzzler, today in the community right under it (CommunityShowcase - the same anonymous snapshot as the apps' guest
 * Home), what you can do here, the puzzle database, what speed puzzling is.
 */
final class HomepageController extends AbstractController
{
    public function __construct(
        readonly private HomepageStatistics $homepageStatistics,
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private CatalogueNumbersProvider $catalogueNumbersProvider,
        readonly private CatalogueStatsProvider $catalogueStatsProvider,
        readonly private CommunityShowcase $communityShowcase,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/cs',
            'en' => '/',
            'es' => '/es',
            'ja' => '/ja',
            'fr' => '/fr',
            'de' => '/de',
        ],
        name: 'homepage',
    )]
    public function __invoke(Request $request, #[CurrentUser] null|UserInterface $user): Response
    {
        // Logged-in visitors hitting the domain root continue straight to their
        // hub (in their profile language); every other visitor gets the
        // marketing homepage - the domain root must be a real 200 page for
        // Google's site-name system and anchors the hreflang x-default cluster.
        if ($request->getPathInfo() === '/' && $user !== null) {
            $playerProfile = $this->retrieveLoggedUserProfile->getProfile();
            $locale = $request->getPreferredLanguage(['en', 'cs', 'es', 'ja', 'fr', 'de']) ?? 'en';

            if ($playerProfile !== null) {
                $locale = $playerProfile->locale ?? $locale;
            }

            return $this->redirectToRoute('hub', ['_locale' => $locale]);
        }

        return $this->render('homepage.html.twig', [
            'homepage_statistics' => $this->homepageStatistics->all(),
            'catalogue' => $this->catalogueNumbersProvider->numbers(),
            'wall_rows' => $this->communityShowcase->wall(CommunityShowcase::WALL_ROWS_WEB),
            // One snapshot for everybody, also for a signed-in visitor on /cs, /de, ...: it names only public players
            // nobody blocked, so no viewer's own rules are needed (a signed-in viewer's view never enters a shared cache)
            'community' => $this->communityShowcase->today(),
            'popular_brands' => $this->catalogueStatsProvider->mostPopularBrands(),
        ]);
    }
}
