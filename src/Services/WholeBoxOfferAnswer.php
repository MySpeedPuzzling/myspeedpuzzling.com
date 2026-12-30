<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services;

use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\UX\Turbo\TurboBundle;
use Twig\Environment;

/**
 * An offer of a whole box was changed from one of its puzzles - a page with a puzzle, a collection. The page can show the
 * box's other puzzles too, so it is loaded again in place, as after the whole box is lent. The seller's list and the
 * marketplace show an offer as one card, and a chat draws its own buttons: they answer as for one puzzle. Also the answer when
 * the offer to remove is gone.
 */
readonly final class WholeBoxOfferAnswer
{
    public function __construct(
        private Environment $twig,
        private RequestStack $requestStack,
    ) {
    }

    public static function isFor(null|string $boxName, string $context): bool
    {
        return $boxName !== null && in_array($context, ['list', 'marketplace', 'conversation'], true) === false;
    }

    public function respond(string $message, string $type = 'success'): Response
    {
        $session = $this->requestStack->getSession();
        assert($session instanceof FlashBagAwareSessionInterface);
        $session->getFlashBag()->add($type, $message);

        return new Response(
            $this->twig->render('_refresh_in_place_stream.html.twig'),
            headers: ['Content-Type' => TurboBundle::STREAM_MEDIA_TYPE],
        );
    }
}
