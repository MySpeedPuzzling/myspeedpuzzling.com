<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Leagues;

use SpeedPuzzling\Web\Exceptions\LeagueNotFound;
use SpeedPuzzling\Web\Results\League\LeagueHome;
use SpeedPuzzling\Web\Security\LeagueEditVoter;
use SpeedPuzzling\Web\Services\Leagues\LeaguePublicRenderer;
use SpeedPuzzling\Web\Services\Leagues\PuzzlePlan\LeagueTeamPuzzles;
use SpeedPuzzling\Web\Services\Organizations\ViewerOrganizing;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The public page of a league (leagues PUB, J8, docs/features/leagues/README.md "Public"): 404 unless the league is
 * published and its home publicly visible. Guests: the head (1 statement, every request) + the table part from
 * LeagueSnapshots; signed in: the table part for the viewer, and above it "Your puzzle" when the organisers opened the plan
 * to the teams (LeagueTeamPuzzles) - the page is then `private, no-store`.
 *
 * Preview: an unpublished league is shown to whoever may edit it (LEAGUE_EDIT - admins and the home's editors) as the
 * public will see it (LeagueReader::publicView with `preview`), with the preview banner + Publish, `noindex` and
 * `private, no-store`, without the live wiring (the fragment, JSON, embed and live signal stay 404 / silent for it).
 * A ranking over time (docs/features/leagues/ranking.md) has the same page with a table of its own.
 * Everybody else - and anybody for a published league whose home is not public - gets the 404.
 */
final class LeagueDetailController extends AbstractController
{
    public function __construct(
        private readonly LeaguePublicRenderer $leaguePublicRenderer,
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
        private readonly ViewerOrganizing $viewerOrganizing,
        private readonly LeagueTeamPuzzles $leagueTeamPuzzles,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/ligy/{slug}',
            'en' => '/en/leagues/{slug}',
            'es' => '/es/ligas/{slug}',
            'ja' => '/ja/リーグ/{slug}',
            'fr' => '/fr/ligues/{slug}',
            'de' => '/de/ligen/{slug}',
        ],
        name: 'league_detail',
        methods: ['GET'],
    )]
    public function __invoke(Request $request, string $slug): Response
    {
        $head = $this->leaguePublicRenderer->headBySlug($slug);
        $viewer = $this->getUser() !== null ? $this->retrieveLoggedUserProfile->getProfile() : null;
        $preview = $head->isPublic() === false;

        // The voter is asked only for a league that is not public - the guest path stays at the head's 1 statement
        if ($preview && ($head->published || $viewer === null || $this->isGranted(LeagueEditVoter::LEAGUE_MANAGE, $head->id) === false)) {
            throw new LeagueNotFound();
        }

        // "Your puzzle" of the plan (puzzle-plan.md "Who sees the plan"): this player's alone, so outside the table part too
        $yourPuzzles = $preview === false && $viewer !== null && $head->ranking === null ? $this->leagueTeamPuzzles->ofPlayer($head, $viewer->playerId) : [];

        $all = $head->ranking !== null && $request->query->getBoolean('all');

        // A league shown in parts (side-tables.md): `?table=` / `?round=`; the division to open: `?division=`
        $shown = $this->leaguePublicRenderer->shown($head, $request, withDivision: true);

        $response = $this->render($head->ranking !== null ? 'league/ranking/detail.html.twig' : 'league/detail.html.twig', [
            'head' => $head,
            'home_url' => $head->home->kind === LeagueHome::SERIES
                ? $this->generateUrl('competition_series_detail', ['slug' => $head->home->slug])
                : $this->generateUrl('organization_detail', ['slug' => $head->home->slug]),
            'tables_html' => $preview
                ? $this->leaguePublicRenderer->previewTablesHtml($head, $viewer->playerId, $all, $shown)
                : $this->leaguePublicRenderer->tablesHtml($head, $request->getLocale(), $viewer?->playerId, $all, $shown),
            'shown' => $shown,
            'all' => $all,
            'live_topics' => LeaguePublicRenderer::liveTopics($head),
            'preview' => $preview,
            // "Manage" for whoever may edit the league. Outside the table part, which guests and other players share
            // (LeagueSnapshots); the voter is asked only for a player who manages a league at all, or an admin
            'can_manage' => $preview === false
                && $viewer !== null
                && ($viewer->isAdmin || $this->viewerOrganizing->leagues())
                && $this->isGranted(LeagueEditVoter::LEAGUE_MANAGE, $head->id),
            'your_puzzles' => $yourPuzzles,
            // The page marks the viewer's row by this id - never the table part, which guests share
            'viewer_player_id' => $viewer?->playerId,
        ]);

        if ($preview || $yourPuzzles !== []) {
            $response->headers->set('Cache-Control', 'private, no-store');
        }

        return $response;
    }
}
