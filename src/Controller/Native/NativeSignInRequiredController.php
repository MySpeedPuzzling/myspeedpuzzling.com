<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Native;

use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use SpeedPuzzling\Web\Value\ReturnUrl;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Where a guest in the apps lands on a page that needs an account (LoginEntryPoint, docs/features/mobile-apps/
 * native-chrome.md "Sign in to continue"): an ordinary page with why, "Sign in" and "Create an account" - never a
 * redirect into the sign-in sheet. Hotwire Android opened a page reached by a redirect into a modal context as an empty
 * sheet (tester report 2026-12-09: the scanner, Add event, Edit on Puzzles needing improvement, Compare). Tapping
 * "Sign in" here opens the sheet the way every sign-in link does.
 *
 * Signing in from here returns to /refresh_historical_location (NativeHistoricalLocationController): the sheet closes,
 * this page reloads, and for a signed-in player it is one redirect to the page the guest was headed for (`?return=`,
 * validated by ReturnUrl at this point of use) - the Home tab when it is missing or not ours.
 */
final class NativeSignInRequiredController extends AbstractController
{
    public function __construct(
        readonly private RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/native/cs/prihlaseni-nutne',
            'en' => '/native/en/sign-in-required',
            'es' => '/native/es/inicio-de-sesion-necesario',
            'ja' => '/native/ja/ログインが必要',
            'fr' => '/native/fr/connexion-necessaire',
            'de' => '/native/de/anmeldung-erforderlich',
        ],
        name: 'native_sign_in_required',
        methods: ['GET'],
    )]
    public function __invoke(Request $request): Response
    {
        $returnUrl = ReturnUrl::tryFrom($request->query->getString('return'));

        if ($this->retrieveLoggedUserProfile->getProfile() !== null) {
            return $returnUrl !== null
                ? $this->redirect($returnUrl->path)
                : $this->redirectToRoute('native_tab', ['tab' => 'home']);
        }

        $response = $this->render('native/sign_in_required.html.twig');
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-store');
        $response->headers->set('X-Robots-Tag', 'noindex');

        return $response;
    }
}
