<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Services\HomeFeed;

use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Twig\Environment;

/**
 * The answers of the feed card actions: a Turbo Stream (the card out or replaced, a toast) when the card's script asked
 * for one, else a 303 back to Home - a full-page POST never answers 200 (CLAUDE.md, Turbo gotchas)
 */
readonly final class HomeFeedActionResponder
{
    public function __construct(
        private Environment $twig,
        private UrlGeneratorInterface $urlGenerator,
    ) {
    }

    /**
     * The card the action was taken on, by its DOM id (a feed_event id or a group key - never a player id)
     */
    public static function cardId(Request $request): null|string
    {
        $card = $request->request->getString('card');

        return preg_match('/^feed-[a-z0-9-]{1,120}$/', $card) === 1 ? $card : null;
    }

    /**
     * @param array<string, mixed> $parameters remove (card id), replace (card id) + replace_template, toast (message key),
     *                                         toast_parameters, undo (a hub_feed_settings_change or hub_feed_show_player form)
     */
    public function respond(Request $request, array $parameters): Response
    {
        if (str_contains((string) $request->headers->get('Accept'), 'text/vnd.turbo-stream.html') === false) {
            return new RedirectResponse($this->urlGenerator->generate('hub'), Response::HTTP_SEE_OTHER);
        }

        $response = new Response($this->twig->render('home_feed/_action.stream.html.twig', $parameters));
        $response->headers->set('Content-Type', 'text/vnd.turbo-stream.html; charset=UTF-8');
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }
}
