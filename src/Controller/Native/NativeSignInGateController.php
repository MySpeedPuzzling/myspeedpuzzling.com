<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Native;

use SpeedPuzzling\Web\Services\PlatformDetector;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\StoreBilling\StoreMembershipCatalogue;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The guest root of the apps' Add and Profile tabs (docs/features/mobile-apps/README.md): why this tab needs an
 * account, "Sign in" and "Create an account". A tab root must be an ordinary page - a redirect to /login made the
 * tab's first screen a modal over nothing ("Error loading page" once it was closed).
 *
 * Signing in from here returns to /refresh_historical_location (NativeHistoricalLocationController): the modal closes,
 * the tab reloads this page, and for a signed-in player it is one redirect straight to the real page (Hotwire Native
 * iOS 1.3.1 #274 reloads redirect chains).
 *
 * `?next=membership` (Profile tab only, from an App Store purchase intent - NativeMembershipOpenController): the gate
 * says why with its own text (only where the app sells - component + store switch, `sellsInApp()`, D5), and once signed in it
 * sends the player on to the membership page (keeping `plan`).
 *
 * `?for=stopwatch|scan` (Add tab only, from the home-screen quick actions - NativeShortcutController): the gate says
 * why with the quick action's own words, and once signed in the tab goes on to the stopwatch / the scanner page.
 */
final class NativeSignInGateController extends AbstractController
{
    public const string PROFILE = 'profile';

    public const array TABS = ['add', self::PROFILE];

    public const string NEXT_MEMBERSHIP = 'membership';

    public const string FOR_STOPWATCH = 'stopwatch';

    public const string FOR_SCAN = 'scan';

    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        readonly private PlatformDetector $platformDetector,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/native/cs/prihlaseni/{tab}',
            'en' => '/native/en/sign-in/{tab}',
            'es' => '/native/es/iniciar-sesion/{tab}',
            'ja' => '/native/ja/ログイン/{tab}',
            'fr' => '/native/fr/connexion/{tab}',
            'de' => '/native/de/anmelden/{tab}',
        ],
        name: 'native_sign_in_gate',
        requirements: ['tab' => 'add|profile'],
        methods: ['GET'],
    )]
    public function __invoke(string $tab, Request $request): Response
    {
        $profile = $this->retrieveLoggedUserProfile->getProfile();
        $toMembership = $tab === 'profile' && $request->query->get('next') === self::NEXT_MEMBERSHIP;
        $for = $request->query->get('for');
        $quickAction = $tab === 'add' && in_array($for, [self::FOR_STOPWATCH, self::FOR_SCAN], true) ? $for : null;

        if ($profile !== null && $toMembership) {
            return $this->redirectToRoute('membership', array_filter([
                'plan' => StoreMembershipCatalogue::planOrNull($request->query->get('plan')),
            ]));
        }

        if ($profile !== null && $quickAction !== null) {
            return $this->redirectToRoute($quickAction === self::FOR_STOPWATCH ? 'stopwatch' : 'multiscan');
        }

        if ($profile !== null) {
            return match (true) {
                $tab === 'add' => $this->redirectToRoute('puzzle_add'),
                // The Profile tab's root (NativeTabController): the "You" page in shells with the native top bar
                NativeTabController::startsOnTheYouPage($request) => $this->redirectToRoute('native_you'),
                default => $this->redirectToRoute('player_profile', ['playerId' => $profile->playerId]),
            };
        }

        $response = $this->render('native/sign_in_gate.html.twig', [
            'tab' => $tab,
            'reason' => match (true) {
                $toMembership && $this->platformDetector->sellsInApp() => self::NEXT_MEMBERSHIP,
                $quickAction !== null => $quickAction,
                default => $tab,
            },
        ]);
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-store');
        $response->headers->set('X-Robots-Tag', 'noindex');

        return $response;
    }
}
