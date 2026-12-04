<?php

declare(strict_types=1);

namespace SpeedPuzzling\Web\Controller\LeagueWizard;

use SpeedPuzzling\Web\Services\Leagues\LeagueWizardPages;
use SpeedPuzzling\Web\Value\League\LeagueWizardStep;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * The league wizard's "Bring your teams" (creation-wizard.md "A league", J18): upload the ticketing exports (the
 * league's roster import - it runs on its own pages, never inside a wizard write, so no event lock is ever held around
 * the league's), add teams by hand on the teams page, or later. Writes nothing.
 */
#[IsGranted('IS_AUTHENTICATED_REMEMBERED')]
final class LeagueWizardTeamsController extends AbstractController
{
    public function __construct(
        private readonly LeagueWizardPages $pages,
    ) {
    }

    #[Route(
        path: [
            'cs' => '/pruvodce-ligou/{leagueId}/tymy',
            'en' => '/en/league-wizard/{leagueId}/teams',
            'es' => '/es/league-wizard/{leagueId}/teams',
            'ja' => '/ja/league-wizard/{leagueId}/teams',
            'fr' => '/fr/league-wizard/{leagueId}/teams',
            'de' => '/de/league-wizard/{leagueId}/teams',
        ],
        name: 'league_wizard_teams',
        requirements: ['leagueId' => '[0-9a-fA-F-]{36}'],
        methods: ['GET'],
    )]
    public function __invoke(string $leagueId): Response
    {
        $state = $this->pages->state($leagueId);

        if ($state->hasNights() === false) {
            return $this->redirectToRoute(LeagueWizardStep::Places->route(), ['leagueId' => $state->leagueId]);
        }

        return LeagueWizardPages::private($this->render('league_wizard/teams.html.twig', [
            'state' => $state,
            'step' => LeagueWizardStep::Teams,
        ]));
    }
}
