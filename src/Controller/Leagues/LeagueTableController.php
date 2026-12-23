<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Leagues;

use SpeedPuzzling\Web\Controller\FirstTry\FirstTryConflictsController;
use SpeedPuzzling\Web\Services\Leagues\LeaguePublicRenderer;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The table part of a public league page as a fragment (leagues PUB; the pattern of PublicStandingTableController, the
 * localized prefix of `public_standing_table` - review #41): what the open page swaps in after a signal, or on its 60 s
 * poll. Main firewall: a signed-in viewer gets the page's own rules (blocklist, allow list).
 *
 * - 404 like the page: unknown, unpublished, or a home that is not public - read on every request (1 statement).
 * - Guests: rendered once per LeagueSnapshots key and locale (warm 1 statement). Signed in: rendered for the viewer.
 * - `Cache-Control: private, max-age=0, no-cache`, never indexed.
 */
final class LeagueTableController extends AbstractController
{
    public function __construct(
        private readonly LeaguePublicRenderer $leaguePublicRenderer,
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
    ) {
    }

    #[Route(
        path: '/{_locale}/league-table/{leagueId}',
        name: 'league_table',
        requirements: ['_locale' => 'en|cs|es|ja|fr|de', 'leagueId' => FirstTryConflictsController::ID_REQUIREMENT],
        methods: ['GET'],
    )]
    public function __invoke(Request $request, string $leagueId): Response
    {
        $head = $this->leaguePublicRenderer->publicHeadById($leagueId);
        $viewer = $this->getUser() !== null ? $this->retrieveLoggedUserProfile->getProfile() : null;

        $response = $this->render('league/table_fragment.html.twig', [
            'tables_html' => $this->leaguePublicRenderer->tablesHtml($head, $request->getLocale(), $viewer?->playerId, $request->query->getBoolean('all'), $this->leaguePublicRenderer->shown($head, $request)),
        ]);
        // Explicit max-age: AnonymousCacheHeadersSubscriber leaves a response with its own Cache-Control alone
        $response->setPrivate();
        $response->setMaxAge(0);
        $response->headers->addCacheControlDirective('no-cache');
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');

        return $response;
    }
}
