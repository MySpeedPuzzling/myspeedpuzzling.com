<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Native;

use SpeedPuzzling\Web\Attribute\OnlyInNativeApp;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Services\StoreBilling\StoreMembershipCatalogue;
use SpeedPuzzling\Web\Services\UserLocaleListener;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Where an App Store-initiated purchase lands (StoreKit 2 `PurchaseIntent`: a promoted subscription bought on the App
 * Store page - docs/features/mobile-apps/store-billing-bridge.md "Outside the page"). The app never buys the intent's
 * product itself, because a purchase must carry the signed-in player's account token: it opens this locale-free URL in
 * the Profile tab (iOS PurchaseIntentRouter), and this redirects once to
 *  - the membership page in the player's language - the paywall with `?plan=` chosen, or the status page when the
 *    paywall is not offered (store switch off, a member, a pending purchase - MembershipController decides);
 *  - for a guest, the Profile tab's sign-in gate with `next=membership`: after signing in the gate reloads and sends
 *    the player on to the membership page.
 *
 * The path is compiled into the app: never rename it. Not gated on the store switch on purpose - while it is off the
 * player still gets the membership page.
 */
#[OnlyInNativeApp]
final class NativeMembershipOpenController extends AbstractController
{
    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
    ) {
    }

    #[Route(
        path: '/native/membership/open',
        name: 'native_membership_open',
        defaults: [UserLocaleListener::KEEPS_PLAYER_LOCALE => true],
        methods: ['GET'],
    )]
    public function __invoke(Request $request): RedirectResponse
    {
        $profile = $this->retrieveLoggedUserProfile->getProfile();
        $locale = NativeTabController::localeFor($profile, $request);
        $plan = StoreMembershipCatalogue::planOrNull($request->query->get('plan'));

        $url = $profile !== null
            ? $this->generateUrl('membership', array_filter(['_locale' => $locale, 'plan' => $plan]))
            : $this->generateUrl('native_sign_in_gate', array_filter([
                '_locale' => $locale,
                'tab' => 'profile',
                'next' => NativeSignInGateController::NEXT_MEMBERSHIP,
                'plan' => $plan,
            ]));

        // One redirect straight to the final page (Hotwire Native iOS 1.3.1 #274 reloads redirect chains)
        $response = new RedirectResponse($url);
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-store');
        $response->headers->set('X-Robots-Tag', 'noindex');

        return $response;
    }
}
