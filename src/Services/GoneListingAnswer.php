<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Symfony\UX\Turbo\TurboBundle;
use Twig\Environment;

/**
 * A window about an offer was opened or sent, but the offer was sold, swapped or removed meanwhile (another tab, the other
 * phone). There is nothing left to do in it, so it closes, and the page under it is loaded again: the offer goes from it and
 * the page says why.
 */
readonly final class GoneListingAnswer
{
    public function __construct(
        private Environment $twig,
        private RequestStack $requestStack,
        private TranslatorInterface $translator,
        private UrlGeneratorInterface $urlGenerator,
    ) {
    }

    public static function isWindow(Request $request): bool
    {
        return $request->headers->get('Turbo-Frame') === 'modal-frame';
    }

    /**
     * @param null|string $backTo where a form of a page leads, the seller's own list without it
     */
    public function respond(Request $request, string $playerId, null|string $backTo = null): Response
    {
        $session = $this->requestStack->getSession();
        assert($session instanceof FlashBagAwareSessionInterface);
        $session->getFlashBag()->add('warning', $this->translator->trans('sell_swap_list.listing_unavailable'));

        // A stream only for the window: a page's own form answered with one stays on the page (.claude/rules/frontend.md). A
        // link into the window does not ask for one, but Turbo takes it
        if (self::isWindow($request) && ($request->isMethod('GET') || TurboBundle::STREAM_FORMAT === $request->getPreferredFormat())) {
            return new Response(
                $this->twig->render('_refresh_in_place_stream.html.twig'),
                headers: ['Content-Type' => TurboBundle::STREAM_MEDIA_TYPE],
            );
        }

        return new RedirectResponse($backTo ?? $this->urlGenerator->generate('sell_swap_list_detail', ['playerId' => $playerId]));
    }
}
