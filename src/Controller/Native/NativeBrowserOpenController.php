<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Native;

use SpeedPuzzling\Web\Value\ReturnUrl;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * `/native/browser/open?to=<path>` (path property `open_externally`): sends the system browser to a page of this site,
 * signed in there or not - the live entry page's "Open in the browser for offline use" (E-native-feel S8,
 * docs/features/mobile-apps/native-chrome.md): the referee signs in in the browser once. Only a `ReturnUrl` of this site.
 */
final class NativeBrowserOpenController extends AbstractController
{
    #[Route(path: '/native/browser/open', name: 'native_browser_open', methods: ['GET'])]
    public function __invoke(Request $request): RedirectResponse
    {
        $to = ReturnUrl::tryFrom($request->query->getString('to'));

        $response = new RedirectResponse($to !== null ? (string) $to : $this->generateUrl('homepage'));
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-store');
        $response->headers->set('X-Robots-Tag', 'noindex');

        return $response;
    }
}
