<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Native;

use SpeedPuzzling\Web\EventSubscriber\AppMetricSubscriber;
use SpeedPuzzling\Web\Services\CatalogueNumbersProvider;
use SpeedPuzzling\Web\Services\CommunityShowcase;
use SpeedPuzzling\Web\Services\HomepageStatistics;
use SpeedPuzzling\Web\Services\PlatformDetector;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\AccountDeletedNoticeCookie;
use SpeedPuzzling\Web\Value\AppMetric;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The apps' Home tab for a guest (docs/features/mobile-apps/README.md phase 1, design: guest-home.md): what
 * MySpeedPuzzling is, sign in, create an account, or browse without one (App Store 5.1.1: guests can use the app) - under
 * a drifting wall of puzzle covers, with today's community below (CommunityShowcase). A signed-in player goes to their
 * hub. Not for search engines (noindex, robots.txt disallows /native/).
 *
 * `native_signed_out` is the same page where signing out lands in the apps (NativeSignOutSubscriber): the path
 * configuration shows it with `replace_root`, so the tab starts over from it instead of keeping the signed-in pages
 * under a back button.
 *
 * Right after the app's own account was deleted (ConfirmAccountDeletionController), the Android shell (with `auth-state`)
 * lands here within 2 s of the goodbye page (`TabStartOver.plan`, `landAtHome`), so the page says "Your account has been
 * deleted": AccountDeletedNoticeCookie, shown while it lasts (a short grace after the first show) - apps only, the web
 * never reads nor touches it. A signed-in player's redirect clears it (also NativeTabController).
 */
final class NativeWelcomeController extends AbstractController
{
    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private HomepageStatistics $homepageStatistics,
        readonly private CommunityShowcase $communityShowcase,
        readonly private CatalogueNumbersProvider $catalogueNumbersProvider,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/native/cs/vitejte',
            'en' => '/native/en/welcome',
            'es' => '/native/es/bienvenida',
            'ja' => '/native/ja/ようこそ',
            'fr' => '/native/fr/bienvenue',
            'de' => '/native/de/willkommen',
        ],
        name: 'native_welcome',
        methods: ['GET'],
    )]
    #[Route(
        path: [
            'cs' => '/native/cs/odhlaseno',
            'en' => '/native/en/signed-out',
            'es' => '/native/es/sesion-cerrada',
            'ja' => '/native/ja/ログアウト',
            'fr' => '/native/fr/deconnecte',
            'de' => '/native/de/abgemeldet',
        ],
        name: 'native_signed_out',
        methods: ['GET'],
    )]
    public function __invoke(Request $request): Response
    {
        $accountDeletedNotice = AccountDeletedNoticeCookie::isPresent($request)
            && PlatformDetector::fromRequest($request)->isNativeApp();

        if ($this->retrieveLoggedUserProfile->getProfile() !== null) {
            $response = $this->redirectToRoute('hub');

            // Signed in again meanwhile: a later sign-out landing here must not claim a deletion
            if ($accountDeletedNotice) {
                AccountDeletedNoticeCookie::clear($request, $response);
            }

            return $response;
        }

        // Guests of the apps, as a plain number a day - not the page a sign-out lands on
        if ($request->attributes->get('_route') === 'native_welcome' && PlatformDetector::fromRequest($request)->isNativeApp()) {
            AppMetricSubscriber::note($request, AppMetric::GuestOpen);
        }

        $response = $this->render('native/welcome.html.twig', [
            'puzzlers' => $this->homepageStatistics->all()['players'],
            'wall_rows' => $this->communityShowcase->wall(),
            'catalogue_puzzles' => $this->catalogueNumbersProvider->numbers()->puzzles,
            'community' => $this->communityShowcase->today(),
            'account_deleted_notice' => $accountDeletedNotice,
        ]);
        $response->headers->set('X-Robots-Tag', 'noindex');

        if ($accountDeletedNotice) {
            // Not cleared: a repeated request of the same landing still shows it, for a few seconds (no state change on GET)
            AccountDeletedNoticeCookie::markShown($request, $response);
            $response->setPrivate();
            $response->headers->addCacheControlDirective('no-store');
        }

        return $response;
    }
}
