<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\Leagues;

use SpeedPuzzling\Web\Results\League\LeagueHome;
use SpeedPuzzling\Web\Services\Leagues\LeaguePublicRenderer;
use SpeedPuzzling\Web\Services\RetrieveLoggedUserProfile;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The public page of a league (leagues PUB, J8, docs/features/leagues/README.md "Public"): 404 unless the league is
 * published and its home publicly visible - for its own team too (they have the organiser preview). Guests: the head
 * (1 statement, every request) + the table part from LeagueSnapshots; signed in: the table part for the viewer.
 */
final class LeagueDetailController extends AbstractController
{
    public function __construct(
        private readonly LeaguePublicRenderer $leaguePublicRenderer,
        private readonly RetrieveLoggedUserProfile $retrieveLoggedUserProfile,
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
        $head = $this->leaguePublicRenderer->publicHeadBySlug($slug);
        $viewer = $this->getUser() !== null ? $this->retrieveLoggedUserProfile->getProfile() : null;

        return $this->render('league/detail.html.twig', [
            'head' => $head,
            'home_url' => $head->home->kind === LeagueHome::SERIES
                ? $this->generateUrl('competition_series_detail', ['slug' => $head->home->slug])
                : $this->generateUrl('organization_detail', ['slug' => $head->home->slug]),
            'tables_html' => $this->leaguePublicRenderer->tablesHtml($head, $request->getLocale(), $viewer?->playerId),
            'live_topics' => LeaguePublicRenderer::liveTopics($head),
        ]);
    }
}
