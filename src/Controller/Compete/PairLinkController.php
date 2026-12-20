<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Compete;

use SpeedPuzzling\Web\Services\PreferredLocale;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * `/pair` - the short address a second device types (docs/features/online-competitions/venue.md §4): to the pairing
 * page in the visitor's language (PreferredLocale). The QR code's `#code` stays on: a browser keeps the fragment
 * through a redirect.
 */
final class PairLinkController extends AbstractController
{
    public function __construct(
        private readonly PreferredLocale $preferredLocale,
    ) {
    }

    #[Route(path: '/pair', name: 'online_pair_link', methods: ['GET'])]
    public function __invoke(Request $request): Response
    {
        $response = $this->redirectToRoute('online_pair_page', ['_locale' => $this->preferredLocale->of($request)]);
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('X-Robots-Tag', 'noindex');

        return $response;
    }
}
