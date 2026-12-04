<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Leagues;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Exceptions\LeagueNotFound;
use SpeedPuzzling\Web\Services\Leagues\LeaguePublicRenderer;
use SpeedPuzzling\Web\Services\Leagues\LeagueSnapshots;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * A public league as a page for an <iframe> on an organiser's website (leagues PUB, J8; the pattern of
 * StandingEmbedController): the league's table part as a guest sees it, on the `standing_embed` layout and entry, live on
 * the league's and its events' data-free signals.
 *
 * - Stateless firewall: no session, no viewer - the same for everybody (the blocklist does not apply - a documented
 *   exemption like the JSON; private players masked for everybody).
 * - 404 (a lean, still frameable page) for an unknown or unpublished league and one whose home is not public - read on
 *   every request, before anything cached.
 * - Rendered once per LeagueSnapshots key, locale and theme (warm 1 statement); ETag + `public, max-age=0,
 *   must-revalidate`.
 * - `Content-Security-Policy: frame-ancestors *` and no `X-Frame-Options`.
 */
final class LeagueEmbedController extends AbstractController
{
    public const string ROUTE = 'league_embed';
    private const array THEMES = ['light', 'dark'];

    public function __construct(
        private readonly LeaguePublicRenderer $leaguePublicRenderer,
        private readonly LeagueSnapshots $leagueSnapshots,
    ) {
    }

    #[Route(
        path: '/embed/league/{leagueId}/{_locale}',
        name: self::ROUTE,
        requirements: ['_locale' => 'en|cs|es|ja|fr|de', 'leagueId' => FirstTryConflictsController::ID_REQUIREMENT],
        defaults: ['_locale' => 'en'],
        methods: ['GET'],
    )]
    public function __invoke(Request $request, string $leagueId): Response
    {
        $theme = $request->query->get('theme');
        $theme = is_string($theme) && in_array($theme, self::THEMES, true) ? $theme : 'light';

        try {
            $head = $this->leaguePublicRenderer->publicHeadById($leagueId);
            $html = $this->leagueSnapshots->embedHtml($head, $request->getLocale(), $theme, fn (): string => $this->renderView('league/embed.html.twig', [
                'tables' => $this->leaguePublicRenderer->guestTables($head),
                'theme' => $theme,
                'live_topics' => LeaguePublicRenderer::liveTopics($head),
            ]));
        } catch (LeagueNotFound) {
            $response = $this->render('league/embed_not_found.html.twig', ['theme' => $theme], new Response(status: Response::HTTP_NOT_FOUND));
            self::headers($response);
            $response->setPrivate();
            $response->headers->addCacheControlDirective('no-store');

            return $response;
        }

        $response = new Response($html);
        self::headers($response);
        $response->setPublic();
        $response->setMaxAge(0);
        $response->headers->addCacheControlDirective('must-revalidate');
        $response->setEtag(sha1($html));
        $response->isNotModified($request);

        return $response;
    }

    private static function headers(Response $response): void
    {
        $response->headers->set('Content-Security-Policy', 'frame-ancestors *');
        $response->headers->remove('X-Frame-Options');
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');
    }
}
