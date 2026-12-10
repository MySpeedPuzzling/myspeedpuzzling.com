<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\OnlineJoin;

use SpeedPuzzling\Web\Services\PreferredLocale;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\EventListener\AbstractSessionListener;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The join link an organiser shares (docs/features/online-competitions/join-link.md §3.4): `/join/{token}` without a
 * language, so the organiser's language never becomes the joiner's - a 302 to the join page (`online_join_page`) in the
 * signed-in player's language, else the browser's, else English (PreferredLocale), like `compete_link`. Reads nothing
 * of the link: an unknown or dead one gets the friendly page it lands on. Never stored, passed on or indexed; the
 * route name starts with `online_join` - OnlineTokenRedactor keeps the token out of the logs.
 */
final class OnlineJoinLinkController extends AbstractController
{
    public function __construct(
        private readonly PreferredLocale $preferredLocale,
    ) {
    }

    #[Route(path: '/join/{token}', name: 'online_join_link', methods: ['GET'])]
    public function __invoke(Request $request, string $token): RedirectResponse
    {
        $response = $this->redirectToRoute('online_join_page', ['token' => $token, '_locale' => $this->preferredLocale->of($request)]);
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('Referrer-Policy', 'same-origin');
        $response->headers->set('X-Robots-Tag', 'noindex');
        $response->headers->set(AbstractSessionListener::NO_AUTO_CACHE_CONTROL_HEADER, 'true');

        return $response;
    }
}
