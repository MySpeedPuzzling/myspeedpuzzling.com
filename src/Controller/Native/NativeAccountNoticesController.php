<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Native;

use SpeedPuzzling\Web\Attribute\OnlyInNativeApp;
use SpeedPuzzling\Web\Value\ReturnUrl;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The account's notices (_account_notices.html.twig - the e-mail banners) alone, inside their region
 * `#msp-account-notices`: native_page_refresh.js asks for them when a page that is not refreshed in place as a whole is
 * shown again (a tab switch, the app back in front, Back to a kept copy) - docs/features/mobile-apps/native-chrome.md
 * "Fresh when shown again". Without it the banner of an address verified meanwhile stayed on every tab until a
 * pull-to-refresh (Jan's F17). The page itself is never fetched again for this: no GET of a page that marks something
 * read, no flash message used up. A guest gets the empty region. Read only. Apps only (a web browser gets 404).
 *
 * `return`: the page the notices are shown on - the banner's "Send the link again" comes back to it (validated here).
 */
#[OnlyInNativeApp]
final class NativeAccountNoticesController extends AbstractController
{
    #[Route(
        path: '/native/{_locale}/account-notices',
        name: 'native_account_notices',
        requirements: ['_locale' => 'en|cs|de|es|fr|ja'],
        methods: ['GET'],
    )]
    public function __invoke(Request $request): Response
    {
        $returnUrl = ReturnUrl::tryFrom($request->query->getString('return'));

        $response = $this->render('native/account_notices.html.twig', [
            'notices_return_url' => $returnUrl !== null ? (string) $returnUrl : $this->generateUrl('native_tab', ['tab' => 'home']),
        ]);
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('X-Robots-Tag', 'noindex');

        return $response;
    }
}
